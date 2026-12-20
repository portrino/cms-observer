<?php

declare(strict_types=1);

namespace App\Service\Typo3;

use App\Entity\Typo3\CoreRelease;
use App\Entity\Typo3\ReleaseType;
use App\Repository\Typo3\CoreReleaseRepository;
use App\Service\SourceEntries;
use App\Utility\Typo3\ServerRequirementUtility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Syncs TYPO3 core release data from the official get.typo3.org v1 API. This
 * is a single global feed shared by every monitored TYPO3 site, so it's
 * synced once here rather than by each site's client extension.
 *
 * A release is "insecure" if its major/LTS line's official maintenance
 * window (get.typo3.org/api/v1/major/'s maintained_until) has passed, or if
 * a later patch in the same major.minor line was itself a security release
 * (ported from georgringer/t3monitoring's release-freshness logic).
 *
 * Releases published after maintained_until only come with ELTS, so a site
 * reporting one has ELTS: they count as maintained until elts_until. The
 * public releases of such a major stay insecure, nothing says the site has ELTS.
 */
class CoreReleaseSynchronizer
{
    private const string RELEASES_URL = 'https://get.typo3.org/api/v1/release/';
    private const string MAJORS_URL = 'https://get.typo3.org/api/v1/major/';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly EntityManagerInterface $entityManager,
        private readonly CoreReleaseRepository $repository,
        private readonly SourceEntries $sourceEntries,
    ) {
    }

    public function sync(): int
    {
        $majors = $this->fetchMajors();
        $releases = $this->parseReleases($this->fetchReleases(), $majors);

        foreach ($releases as $version => $data) {
            $release = $this->repository->findOneByVersion($version);
            if (null !== $release) {
                $release->update(
                    releaseDate: $data['releaseDate'],
                    type: $data['type'],
                    latestVersion: $data['latestVersion'],
                    isActive: $data['isActive'],
                    insecure: $data['insecure'],
                    maintainedUntil: $data['maintainedUntil'],
                    eltsUntil: $data['eltsUntil'],
                    ltsReleaseDate: $data['ltsReleaseDate'],
                );
            } else {
                $release = new CoreRelease(
                    version: $version,
                    releaseDate: $data['releaseDate'],
                    type: $data['type'],
                    latestVersion: $data['latestVersion'],
                    isActive: $data['isActive'],
                    insecure: $data['insecure'],
                    maintainedUntil: $data['maintainedUntil'],
                    eltsUntil: $data['eltsUntil'],
                    ltsReleaseDate: $data['ltsReleaseDate'],
                );
                $this->entityManager->persist($release);
            }
            // missing in the response: keep the known ones
            if ([] !== $data['requirements']) {
                $release->setRequirements($data['requirements']);
            }
        }

        $this->entityManager->flush();

        return count($releases);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchReleases(): array
    {
        $releases = $this->sourceEntries->readable(
            'get.typo3.org (releases)',
            $this->httpClient->request('GET', self::RELEASES_URL)->toArray(),
            static fn (mixed $release): bool => isset($release['version'], $release['date'], $release['type']),
        );
        // renamed, the earlier releases would no longer be insecure
        if (!in_array(ReleaseType::Security->value, array_column($releases, 'type'), true)) {
            throw new \UnexpectedValueException('No security release in the response of get.typo3.org, did its format change? The known data is kept.');
        }

        return $releases;
    }

    /**
     * Keyed by major-line version string, e.g. "13.0" (covers TYPO3 13's
     * whole development+LTS history) or "6.2" (pre-single-LTS-per-major era,
     * where each minor like 6.0/6.1/6.2 had its own independent line). The
     * key type is int|string, not just string, because PHP normalizes a
     * purely-numeric string key to int - number_format() can't statically
     * rule that out even though it never actually happens here (every line
     * has a decimal point).
     *
     * @return array<int|string, array{maintainedUntil: ?\DateTimeImmutable, eltsUntil: ?\DateTimeImmutable, ltsReleaseDate: ?\DateTimeImmutable, requirements: array<string, array{min: string, max: ?string}>}>
     */
    private function fetchMajors(): array
    {
        $data = $this->sourceEntries->readable(
            'get.typo3.org (majors)',
            $this->httpClient->request('GET', self::MAJORS_URL)->toArray(),
            static fn (mixed $major): bool => isset($major['version'], $major['maintained_until']),
        );
        $majors = [];

        foreach ($data as $major) {
            $key = number_format((float) $major['version'], 1, '.', '');
            $majors[$key] = [
                'maintainedUntil' => new \DateTimeImmutable((string) $major['maintained_until']),
                'eltsUntil' => isset($major['elts_until']) ? new \DateTimeImmutable((string) $major['elts_until']) : null,
                // the major's release_date is the one of its LTS version
                'ltsReleaseDate' => isset($major['release_date']) ? new \DateTimeImmutable((string) $major['release_date']) : null,
                'requirements' => ServerRequirementUtility::parse($major['requirements'] ?? []),
            ];
        }

        return $majors;
    }

    /**
     * @param array<int, array<string, mixed>>                                                                                                                                                                   $rawReleases
     * @param array<int|string, array{maintainedUntil: ?\DateTimeImmutable, eltsUntil: ?\DateTimeImmutable, ltsReleaseDate: ?\DateTimeImmutable, requirements: array<string, array{min: string, max: ?string}>}> $majors
     *
     * @return array<string, array{releaseDate: \DateTimeImmutable, type: ReleaseType, latestVersion: string, isActive: bool, maintainedUntil: ?\DateTimeImmutable, eltsUntil: ?\DateTimeImmutable, ltsReleaseDate: ?\DateTimeImmutable, requirements: array<string, array{min: string, max: ?string}>, insecure: bool}>
     */
    private function parseReleases(array $rawReleases, array $majors): array
    {
        $releases = [];
        $latestByLine = [];
        $now = new \DateTimeImmutable();

        foreach ($rawReleases as $item) {
            $version = (string) ($item['version'] ?? '');
            $parts = explode('.', $version);
            if (3 !== count($parts)) {
                continue;
            }
            [$major, $minor] = $parts;
            $line = "{$major}.{$minor}";

            $type = ReleaseType::tryFrom((string) ($item['type'] ?? '')) ?? ReleaseType::Regular;

            // TYPO3 8+ has one major-list entry per whole major number (e.g. "13.0"
            // covers the entire 13.x development+LTS history); TYPO3 <=7 had each
            // minor line (6.0/6.1/6.2, 4.0-4.7, ...) independently maintained.
            $majorData = $majors[$line] ?? $majors["{$major}.0"] ?? null;
            $maintainedUntil = $majorData['maintainedUntil'] ?? null;
            $isActive = null !== $maintainedUntil && $maintainedUntil >= $now && ReleaseType::Development !== $type;
            $releaseDate = new \DateTimeImmutable((string) $item['date']);
            $eltsUntil = $majorData['eltsUntil'] ?? null;

            $releases[$version] = [
                'releaseDate' => $releaseDate,
                'type' => $type,
                'isActive' => $isActive,
                'maintainedUntil' => $maintainedUntil,
                'eltsUntil' => $eltsUntil,
                'ltsReleaseDate' => $majorData['ltsReleaseDate'] ?? null,
                'requirements' => $majorData['requirements'] ?? [],
                // flagInsecureReleases() adds the releases a later security release fixed
                'insecure' => !$isActive && !self::isEltsRelease($releaseDate, $maintainedUntil, $eltsUntil, $now),
                'line' => $line,
            ];

            if (!isset($latestByLine[$line]) || version_compare($version, $latestByLine[$line], '>')) {
                $latestByLine[$line] = $version;
            }
        }

        foreach ($releases as &$data) {
            $data['latestVersion'] = $latestByLine[$data['line']];
            unset($data['line']);
        }
        unset($data);

        $this->flagInsecureReleases($releases);

        return $releases;
    }

    /** Published after the public maintenance, so only with ELTS, and ELTS still runs */
    private static function isEltsRelease(\DateTimeImmutable $releaseDate, ?\DateTimeImmutable $maintainedUntil, ?\DateTimeImmutable $eltsUntil, \DateTimeImmutable $now): bool
    {
        return null !== $maintainedUntil && $releaseDate > $maintainedUntil && null !== $eltsUntil && $eltsUntil >= $now;
    }

    /**
     * @param array<string, array{releaseDate: \DateTimeImmutable, type: ReleaseType, latestVersion: string, isActive: bool, maintainedUntil: ?\DateTimeImmutable, eltsUntil: ?\DateTimeImmutable, ltsReleaseDate: ?\DateTimeImmutable, requirements: array<string, array{min: string, max: ?string}>, insecure: bool}> $releases
     */
    private function flagInsecureReleases(array &$releases): void
    {
        // maintained ones only: a security release of an unsupported major says nothing new
        $securityReleases = array_filter($releases, static fn (array $release): bool => !$release['insecure'] && ReleaseType::Security === $release['type']);
        foreach (array_keys($securityReleases) as $version) {
            foreach (self::earlierPatchVersions($version) as $earlierVersion) {
                if (isset($releases[$earlierVersion])) {
                    $releases[$earlierVersion]['insecure'] = true;
                }
            }
        }
    }

    /**
     * @return list<string> e.g. 13.4.0 and 13.4.1 for 13.4.2
     */
    private static function earlierPatchVersions(string $version): array
    {
        $parts = explode('.', $version);
        if (3 !== count($parts)) {
            return [];
        }

        [$major, $minor, $patch] = $parts;
        $versions = [];
        for ($i = 0; $i < (int) $patch; ++$i) {
            $versions[] = sprintf('%s.%s.%d', $major, $minor, $i);
        }

        return $versions;
    }
}
