<?php

declare(strict_types=1);

namespace App\Service;

use Composer\Semver\VersionParser;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Versions and security advisories of Composer packages from Packagist
 * (https://packagist.org/apidoc). Packagist asks API users for a User-Agent with
 * a contact address, at most a few parallel requests and no jobs at the full hour.
 * The packagist.client (config/packages/framework.yaml) caches the responses and
 * revalidates them with If-None-Match / If-Modified-Since, so an unchanged p2 file
 * costs a 304 only.
 */
class PackagistApiClient
{
    // keeps the GET URL of one advisory request short
    private const int ADVISORY_PACKAGES_PER_REQUEST = 50;

    public function __construct(
        private readonly HttpClientInterface $packagistClient,
        private readonly SourceEntries $sourceEntries,
        #[Autowire(env: 'DEFAULT_URI')]
        private readonly string $observerUrl,
        #[Autowire(env: 'PACKAGIST_CONTACT_EMAIL')]
        private readonly string $contactEmail,
    ) {
    }

    /**
     * Stable versions of a package, newest first, with the packages they require.
     *
     * @return list<array{version: string, releaseDate: ?\DateTimeImmutable, require: array<string, string>, sourceUrl: ?string, sourceReference: ?string}>|null null if Packagist doesn't know the package
     */
    public function versions(string $packageName): ?array
    {
        $response = $this->packagistClient->request('GET', 'https://repo.packagist.org/p2/'.$packageName.'.json', ['headers' => $this->headers()]);
        if (404 === $response->getStatusCode()) {
            return null;
        }

        return array_values(array_filter(array_map(self::stableVersion(...), self::expand($response->toArray()['packages'][$packageName] ?? []))));
    }

    /**
     * @param array<string, mixed> $data one expanded version of a p2 file
     *
     * @return array{version: string, releaseDate: ?\DateTimeImmutable, require: array<string, string>, sourceUrl: ?string, sourceReference: ?string}|null null for a pre-release or dev version
     */
    private static function stableVersion(array $data): ?array
    {
        $version = is_string($data['version'] ?? null) ? $data['version'] : '';
        if ('stable' !== VersionParser::parseStability($version)) {
            return null;
        }
        $require = is_array($data['require'] ?? null) ? $data['require'] : [];

        return [
            'version' => $version,
            'releaseDate' => is_string($data['time'] ?? null) ? new \DateTimeImmutable($data['time']) : null,
            'require' => array_filter($require, static fn (mixed $constraint, mixed $package): bool => is_string($package) && is_string($constraint), ARRAY_FILTER_USE_BOTH),
            // the repository and commit of the version, e.g. to compare two versions on GitHub
            'sourceUrl' => is_string($data['source']['url'] ?? null) ? $data['source']['url'] : null,
            'sourceReference' => is_string($data['source']['reference'] ?? null) ? $data['source']['reference'] : null,
        ];
    }

    /**
     * @return list<string> the names of every package of a vendor
     */
    public function packageNames(string $vendor): array
    {
        $response = $this->packagistClient->request('GET', 'https://packagist.org/packages/list.json', [
            'headers' => $this->headers(),
            'query' => ['vendor' => $vendor],
        ]);

        return array_values(array_filter($response->toArray()['packageNames'] ?? [], is_string(...)));
    }

    /**
     * Security advisories of the given packages; packages without any are missing.
     *
     * @param list<string>           $packageNames
     * @param non-empty-list<string> $requiredFields an advisory without one of them is skipped
     *
     * @return array{advisories: array<string, list<array<string, mixed>>>, complete: bool} keyed by package name; incomplete when one was skipped, so a missing one may not be withdrawn
     *
     * @throws \UnexpectedValueException if there are none: the packages asked for include a core, which always has some
     */
    public function advisories(array $packageNames, array $requiredFields = ['advisoryId', 'affectedVersions']): array
    {
        $entries = $this->advisoryEntries($packageNames);
        $readable = $this->sourceEntries->readable('the Packagist advisories', $entries, static fn (array $entry): bool => is_array($entry['advisory'])
            && array_all($requiredFields, static fn (string $field): bool => is_string($entry['advisory'][$field] ?? null) && '' !== trim($entry['advisory'][$field])));
        $advisories = [];
        foreach ($readable as ['package' => $packageName, 'advisory' => $advisory]) {
            $advisories[$packageName][] = $advisory;
        }

        return ['advisories' => $advisories, 'complete' => count($readable) === count($entries)];
    }

    /**
     * @param list<string> $packageNames
     *
     * @return list<array{package: string, advisory: mixed}>
     */
    private function advisoryEntries(array $packageNames): array
    {
        $entries = [];
        foreach (array_chunk(array_values(array_unique($packageNames)), self::ADVISORY_PACKAGES_PER_REQUEST) as $chunk) {
            foreach ($this->requestAdvisories($chunk) as $packageName => $list) {
                foreach ((array) $list as $advisory) {
                    $entries[] = ['package' => (string) $packageName, 'advisory' => $advisory];
                }
            }
        }

        return $entries;
    }

    /**
     * @param list<string> $packageNames
     *
     * @return array<mixed>
     */
    private function requestAdvisories(array $packageNames): array
    {
        $advisories = $this->packagistClient->request('GET', 'https://packagist.org/api/security-advisories/', [
            'headers' => $this->headers(),
            'query' => ['packages' => $packageNames],
        ])->toArray()['advisories'] ?? null;

        // not even an empty list: the advisories of these packages are unknown, not withdrawn
        return is_array($advisories) ? $advisories : throw new \UnexpectedValueException('No advisories in a response of Packagist, did its format change? The known data is kept.');
    }

    /**
     * Packagist's p2 files are "composer/2.0" minified: each version only lists what changed
     * against the one before, "__unset" removes a key (Composer's MetadataMinifier::expand()).
     *
     * @param array<int, array<string, mixed>> $versions
     *
     * @return list<array<string, mixed>>
     */
    private static function expand(array $versions): array
    {
        $expanded = [];
        $current = [];
        foreach ($versions as $changes) {
            foreach ($changes as $key => $value) {
                if ('__unset' === $value) {
                    unset($current[$key]);
                } else {
                    $current[$key] = $value;
                }
            }
            $expanded[] = $current;
        }

        return $expanded;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $contact = '' !== trim($this->contactEmail) ? '; mailto:'.trim($this->contactEmail) : '';

        return ['User-Agent' => sprintf('CMS Observer (+%s%s)', $this->observerUrl, $contact)];
    }
}
