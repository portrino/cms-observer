<?php

declare(strict_types=1);

namespace App\Service\Typo3;

use App\Entity\Typo3\ExtensionAdvisory;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Utility\Typo3\ExtensionUtility;
use Doctrine\ORM\EntityManagerInterface;
use Dom\HTMLDocument;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Syncs official TYPO3 extension security advisories (TYPO3-EXT-SA-*) from
 * the TYPO3 Security Team's RSS feed. Unlike core releases, there is no JSON
 * API for this - the feed only lists title/link/date, so the actual affected
 * version range is scraped from each advisory's detail page.
 *
 * ponytail: HTML-scrapes the detail page for the "Component"/"Affected
 * Versions"/"Severity" list items since no structured API exists. This is
 * confirmed against several real advisories but will break if TYPO3 renames
 * these labels or drops the list - the log then names the advisories it can't
 * read, and from three on the sync fails; check fields() first. The RSS feed
 * itself is also just a rolling recent window (~30 items), not full history, so
 * old advisories predating first sync are never backfilled.
 */
class ExtensionAdvisorySynchronizer
{
    private const string FEED_URL = 'https://news.typo3.com/security/rss-security';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly EntityManagerInterface $entityManager,
        private readonly ExtensionAdvisoryRepository $repository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{synced: int, unreadable: list<string>} number of newly-synced advisories, ids of the ones in the feed that can't be matched
     */
    public function sync(): array
    {
        $synced = 0;
        $unreadable = [];

        foreach ($this->fetchExtensionAdvisoryItems() as $item) {
            $advisory = $this->repository->findOneByAdvisoryId($item['advisoryId']) ?? $this->fetchAdvisory($item);
            // a stored one too, or only the first run would report it
            if (null === $advisory || !ExtensionUtility::canReadAffectedVersions($advisory->getAffectedVersionsRaw())) {
                $unreadable[] = $item['advisoryId'];
            }
            if (null !== $advisory && null === $advisory->getId()) {
                $this->entityManager->persist($advisory);
                ++$synced;
            }
        }

        $this->entityManager->flush();
        if ([] !== $unreadable) {
            $this->logger->error('Cannot read the TYPO3 extension advisories {ids}', ['ids' => implode(', ', $unreadable)]);
        }

        return ['synced' => $synced, 'unreadable' => $unreadable];
    }

    /**
     * @return array<int, array{advisoryId: string, title: string, url: string, publishedAt: \DateTimeImmutable}>
     */
    private function fetchExtensionAdvisoryItems(): array
    {
        $xml = $this->httpClient->request('GET', self::FEED_URL)->getContent();
        $rss = simplexml_load_string($xml, options: LIBXML_NOERROR | LIBXML_NOWARNING);

        if (false === $rss || !isset($rss->channel->item)) {
            throw new \RuntimeException(sprintf('No advisories in the feed %s, did its format change?', self::FEED_URL));
        }

        $items = [];

        foreach ($rss->channel->item as $item) {
            $title = (string) $item->title;

            if (!str_starts_with($title, 'TYPO3-EXT-SA-')) {
                continue;
            }

            [$advisoryId] = explode(':', $title, 2);

            $items[] = [
                'advisoryId' => trim($advisoryId),
                'title' => $title,
                'url' => (string) $item->link,
                'publishedAt' => new \DateTimeImmutable((string) $item->pubDate),
            ];
        }

        return $items;
    }

    /**
     * @param array{advisoryId: string, title: string, url: string, publishedAt: \DateTimeImmutable} $item
     */
    private function fetchAdvisory(array $item): ?ExtensionAdvisory
    {
        try {
            $details = $this->fetchAdvisoryDetails($item['url']);
        } catch (HttpExceptionInterface $exception) {
            // one unreachable page must not hold back the other advisories
            $this->logger->error('Cannot fetch the TYPO3 extension advisory {url}: {message}', ['url' => $item['url'], 'message' => $exception->getMessage()]);
            $details = null;
        }

        return null === $details ? null : new ExtensionAdvisory(
            advisoryId: $item['advisoryId'],
            extensionKey: $details['extensionKey'],
            title: $item['title'],
            url: $item['url'],
            publishedAt: $item['publishedAt'],
            affectedVersionsRaw: $details['affectedVersionsRaw'],
            severity: $details['severity'],
            cveIds: $details['cveIds'],
        );
    }

    /**
     * @return array{extensionKey: string, severity: ?string, cveIds: ?string, affectedVersionsRaw: string}|null
     */
    private function fetchAdvisoryDetails(string $url): ?array
    {
        $html = $this->httpClient->request('GET', $url)->getContent();

        $fields = $this->fields($html);
        // e.g. '"News system" (news)'; one live advisory had a stray quote after the closing paren
        if (1 !== preg_match('/\(([a-z0-9_]+)\)[^(]*$/i', $fields['component'] ?? '', $matches) || !isset($fields['affected versions'])) {
            return null;
        }
        $extensionKey = $matches[1];

        $cveIds = null;
        if (preg_match_all('/CVE-\d{4}-\d+/', $html, $matches) > 0) {
            $cveIds = implode(', ', array_unique($matches[0]));
        }

        return [
            'extensionKey' => $extensionKey,
            'severity' => $fields['severity'] ?? null,
            'cveIds' => $cveIds,
            'affectedVersionsRaw' => $fields['affected versions'],
        ];
    }

    /**
     * The "Label: value" list items of an advisory page, by their text only: the inline
     * markup around label and value differs between advisories.
     *
     * @return array<string, string> value by lowercase label
     */
    private function fields(string $html): array
    {
        $fields = [];
        foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->querySelectorAll('li') as $item) {
            // /u also collapses non-breaking spaces, which ExtensionUtility::matchesAffectedVersions() can't read
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $item->textContent));
            if (1 === preg_match('/^([^:]+): ?(.+)$/', $text, $matches)) {
                $fields[strtolower($matches[1])] ??= $matches[2];
            }
        }

        return $fields;
    }
}
