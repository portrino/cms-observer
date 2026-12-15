<?php

declare(strict_types=1);

namespace App\Service\Typo3;

use App\Entity\Typo3\CoreAdvisory;
use App\Repository\Typo3\CoreAdvisoryRepository;
use App\Repository\Typo3\CoreReleaseRepository;
use App\Service\PackagistApiClient;
use App\Utility\ComposerUtility;
use App\Utility\SeverityUtility;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Syncs the Packagist security advisories of the TYPO3 core: of typo3/cms and every typo3/cms-*
 * package, as an advisory may concern any system extension. A release they affect is insecure,
 * in addition to what get.typo3.org says (CoreReleaseSynchronizer).
 */
class CoreAdvisorySynchronizer
{
    private const string VENDOR = 'typo3';

    public function __construct(
        private readonly PackagistApiClient $apiClient,
        private readonly CoreAdvisoryRepository $repository,
        private readonly CoreReleaseRepository $releaseRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return int number of advisories synced, after merging the duplicates
     */
    public function sync(): int
    {
        $packageNames = array_values(array_filter(
            $this->apiClient->packageNames(self::VENDOR),
            static fn (string $name): bool => 'typo3/cms' === $name || str_starts_with($name, 'typo3/cms-'),
        ));
        ['advisories' => $advisories, 'complete' => $complete] = $this->apiClient->advisories($packageNames, ['title', 'link', 'affectedVersions']);
        $merged = self::merge($advisories);
        $unlisted = $this->store($merged);
        $affectedVersions = array_column($merged, 'affectedVersions');
        if ($complete) {
            // withdrawn upstream
            foreach ($unlisted as $withdrawn) {
                $this->entityManager->remove($withdrawn);
            }
        } else {
            // maybe just the unreadable one: it stays and still counts
            $affectedVersions = [...$affectedVersions, ...array_map(static fn (CoreAdvisory $advisory): string => $advisory->getAffectedVersions(), array_values($unlisted))];
        }
        $this->rateReleases(array_unique($affectedVersions));
        $this->entityManager->flush();

        return count($merged);
    }

    /**
     * @param array<string, array{title: string, link: string, affectedVersions: string, cve: ?string, severity: ?string, packageNames: list<string>}> $merged by advisory key
     *
     * @return array<string, CoreAdvisory> the known advisories that aren't listed any more
     */
    private function store(array $merged): array
    {
        $known = [];
        foreach ($this->repository->findAll() as $advisory) {
            $known[$advisory->getAdvisoryKey()] = $advisory;
        }
        $unknown = [];
        foreach ($merged as $key => $data) {
            if (isset($known[$key])) {
                $known[$key]->update($data['title'], $data['link'], $data['affectedVersions'], $data['cve'], $data['severity'], $data['packageNames']);
                unset($known[$key]);
            } else {
                $unknown[$key] = $data;
            }
        }
        foreach ($unknown as $key => $data) {
            $advisory = self::takeRenamed($known, $data);
            if (null === $advisory) {
                $this->entityManager->persist(new CoreAdvisory($key, $data['title'], $data['link'], $data['affectedVersions'], $data['cve'], $data['severity'], $data['packageNames']));
                continue;
            }
            $advisory->rekey($key);
            $advisory->update($data['title'], $data['link'], $data['affectedVersions'], $data['cve'], $data['severity'], $data['packageNames']);
        }

        return $known;
    }

    /**
     * A known advisory Packagist now lists under another key, e.g. by its bulletin id once a copy
     * names it next to the CVE: kept with its createdAt, so no site is mailed about it again.
     *
     * @param array<string, CoreAdvisory>       $known the advisories not listed under their key any more
     * @param array{link: string, cve: ?string} $data
     */
    private static function takeRenamed(array &$known, array $data): ?CoreAdvisory
    {
        foreach ($known as $key => $advisory) {
            if ((null !== $data['cve'] && $data['cve'] === $advisory->getCve()) || $data['link'] === $advisory->getLink()) {
                unset($known[$key]);

                return $advisory;
            }
        }

        return null;
    }

    /**
     * @param array<string> $affectedVersions the ranges of every advisory
     */
    private function rateReleases(array $affectedVersions): void
    {
        foreach ($this->releaseRepository->findAll() as $release) {
            // unknown is not affected, e.g. a range Composer can't parse
            $affected = array_any($affectedVersions, static fn (string $range): bool => ComposerUtility::satisfies($release->getVersion(), $range) ?? false);
            $release->setAffectedByAdvisory($affected);
        }
    }

    /**
     * @param array<string, list<array<string, mixed>>> $advisoriesByPackage
     *
     * @return array<string, array{title: string, link: string, affectedVersions: string, cve: ?string, severity: ?string, packageNames: list<string>}> by advisory key
     */
    private static function merge(array $advisoriesByPackage): array
    {
        $copies = [];
        foreach ($advisoriesByPackage as $packageName => $advisories) {
            foreach (array_filter(array_map(self::normalize(...), $advisories)) as $advisory) {
                $copies[] = [$packageName, $advisory];
            }
        }
        // a copy may name only the CVE or only the bulletin id: one that names both joins them
        $bulletinByCve = [];
        foreach ($copies as [, $advisory]) {
            if (null !== $advisory['cve'] && null !== $advisory['bulletin']) {
                $bulletinByCve[$advisory['cve']] = $advisory['bulletin'];
            }
        }

        $merged = [];
        foreach ($copies as [$packageName, $advisory]) {
            $key = $advisory['bulletin'] ?? $bulletinByCve[$advisory['cve'] ?? ''] ?? $advisory['cve'] ?? $advisory['link'];
            $merged[$key] = self::combine($merged[$key] ?? null, $advisory, $packageName);
        }

        return array_map(static function (array $entry): array {
            $packageNames = array_keys($entry['packageNames']);
            sort($packageNames);

            return [...$entry, 'affectedVersions' => implode('|', array_keys($entry['affectedVersions'])), 'packageNames' => $packageNames];
        }, $merged);
    }

    /**
     * @param array<string, mixed> $data one advisory as Packagist lists it
     *
     * @return array{bulletin: ?string, title: string, link: string, affectedVersions: string, cve: ?string, severity: ?string}|null null without the fields to show or match it
     */
    private static function normalize(array $data): ?array
    {
        $title = self::text($data['title'] ?? null);
        $link = self::text($data['link'] ?? null);
        $affected = self::text($data['affectedVersions'] ?? null);
        if (null === $title || null === $link || null === $affected) {
            return null;
        }

        return [
            'bulletin' => self::securityAdvisoryId($title.' '.$link),
            'title' => $title,
            'link' => $link,
            'affectedVersions' => $affected,
            'cve' => self::text($data['cve'] ?? null),
            'severity' => self::text($data['severity'] ?? null),
        ];
    }

    /**
     * @param array{title: string, link: string, affectedVersions: array<string, true>, cve: ?string, severity: ?string, packageNames: array<string, true>}|null $entry    the copies merged so far
     * @param array{bulletin: ?string, title: string, link: string, affectedVersions: string, cve: ?string, severity: ?string}                                   $advisory
     *
     * @return array{title: string, link: string, affectedVersions: array<string, true>, cve: ?string, severity: ?string, packageNames: array<string, true>}
     */
    private static function combine(?array $entry, array $advisory, string $packageName): array
    {
        $entry ??= ['title' => $advisory['title'], 'link' => $advisory['link'], 'affectedVersions' => [], 'cve' => null, 'severity' => $advisory['severity'], 'packageNames' => []];
        $entry['cve'] ??= $advisory['cve'];
        // the TYPO3 bulletin reads better than a GitHub or FriendsOfPHP copy of it
        if (null !== self::securityAdvisoryId($advisory['title']) && null === self::securityAdvisoryId($entry['title'])) {
            $entry['title'] = $advisory['title'];
            $entry['link'] = $advisory['link'];
        }
        if (SeverityUtility::rank($advisory['severity']) > SeverityUtility::rank($entry['severity'])) {
            $entry['severity'] = $advisory['severity'];
        }
        $entry['affectedVersions'][$advisory['affectedVersions']] = true;
        $entry['packageNames'][$packageName] = true;

        return $entry;
    }

    private static function securityAdvisoryId(string $text): ?string
    {
        return 1 === preg_match('/TYPO3-CORE-SA-\d{4}-\d{3}/i', $text, $match) ? strtoupper($match[0]) : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && '' !== trim($value) ? trim($value) : null;
    }
}
