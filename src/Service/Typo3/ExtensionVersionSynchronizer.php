<?php

declare(strict_types=1);

namespace App\Service\Typo3;

use App\Entity\PackageType;
use App\Entity\Typo3\TerExtensionMeta;
use App\Entity\Typo3\TerExtensionVersion;
use App\Repository\SitePackageRepository;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Repository\Typo3\TerExtensionMetaRepository;
use App\Repository\Typo3\TerExtensionVersionRepository;
use App\Service\SiteCoreVersionEvaluator;
use App\Utility\ComposerUtility;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/**
 * Syncs full TER version history for every distinct extension key currently
 * reported by any TYPO3 site - one API request per key regardless of how many
 * versions it has (TerExtensionApiClient::getVersionHistory()), backing both
 * the insecure/outdated cross-reference (SitePackageTerEvaluator) and the
 * "newer versions" table on the site detail page. Also fetches that key's
 * Packagist/repository/manual links (getExtensionMeta()) - a second request,
 * only every LINKS_INTERVAL.
 *
 * The TER allows about 100 requests an hour, so a key is synced again only
 * after SYNC_INTERVAL, unless an extension advisory came in after its last
 * sync: then it comes first, to get the fixed release. A run the TER declines
 * (429) keeps what it got so far.
 *
 * Deliberately not run per-report like SiteCoreVersionEvaluator: this is a
 * live, rate-limited (100 requests/window) third-party call, not a local DB
 * read, so coupling it to ingestion would slow the endpoint down and risk
 * the rate limit under bursty traffic. Runs only via this periodic sync.
 */
class ExtensionVersionSynchronizer
{
    /** Upper bound on distinct extension keys synced per run, to stay well under TER's rate limit. */
    private const int MAX_KEYS_PER_RUN = 20;

    private const string SYNC_INTERVAL = '6 hours';

    private const string LINKS_INTERVAL = '7 days';

    public function __construct(
        private readonly TerExtensionApiClient $apiClient,
        private readonly SitePackageRepository $sitePackageRepository,
        private readonly TerExtensionVersionRepository $versionRepository,
        private readonly TerExtensionMetaRepository $metaRepository,
        private readonly ExtensionAdvisoryRepository $advisoryRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{synced: int, unreadable: list<string>} number of extension keys synced, keys whose versions can't be read
     */
    public function sync(): array
    {
        $synced = 0;
        $unreadable = [];
        foreach ($this->keysToSync() as $key) {
            try {
                $this->syncVersions($key);
                $this->syncMeta($key);
            } catch (\UnexpectedValueException) {
                // logged by SourceEntries; not marked as fetched, so the next run tries it again
                $unreadable[] = $key;
                continue;
            } catch (HttpExceptionInterface $exception) {
                if (429 !== $exception->getResponse()->getStatusCode() || 0 === $synced) {
                    throw $exception;
                }
                // the TER declines more requests for now: keep what this run got, the rest follows in the next run
                break;
            }
            ++$synced;
        }

        $this->entityManager->flush();

        return ['synced' => $synced, 'unreadable' => $unreadable];
    }

    /**
     * Keys with an advisory newer than their last sync first, then never-synced ones, then the
     * ones due again, least recently fetched first.
     *
     * @return list<string>
     */
    private function keysToSync(): array
    {
        $reported = $this->reportedKeys();
        $fetchedAt = array_intersect_key($this->metaRepository->findFetchedAtByExtensionKey(), $reported);
        $dueBefore = $this->clock->now()->modify('-'.self::SYNC_INTERVAL);

        $withNewAdvisory = array_filter(
            array_intersect_key($this->advisoryRepository->findLatestByExtensionKey(), $reported),
            static fn (\DateTimeImmutable $storedAt, string $key): bool => !isset($fetchedAt[$key]) || $storedAt > $fetchedAt[$key],
            ARRAY_FILTER_USE_BOTH,
        );
        $neverSynced = array_diff_key($reported, $fetchedAt);
        $due = array_filter($fetchedAt, static fn (\DateTimeImmutable $at): bool => $at < $dueBefore);

        $ordered = array_keys($withNewAdvisory + $neverSynced + $due);

        return array_slice(array_map(strval(...), $ordered), 0, self::MAX_KEYS_PER_RUN);
    }

    /**
     * @return array<string, true>
     */
    private function reportedKeys(): array
    {
        $keys = [];
        foreach ($this->sitePackageRepository->findByPackageType(PackageType::Typo3CmsExtension) as $package) {
            // a branch like "dev-main" is most likely a local or Git-only extension, unknown to the TER
            if (ComposerUtility::canRate($package->getVersion())) {
                $keys[$package->getName()] = true;
            }
        }

        return $keys;
    }

    private function syncVersions(string $key): void
    {
        // TER's history for a given key can contain more than one entry for the
        // same version number (seen live for "powermail" and 1.6.7) - track what
        // this batch has already persisted, since a not-yet-flushed entity isn't
        // visible to a fresh findOneByExtensionKeyAndVersion() DB lookup.
        $seenInBatch = [];

        foreach ($this->apiClient->getVersionHistory($key) as $data) {
            if (isset($seenInBatch[$data['version']])) {
                continue;
            }
            $seenInBatch[$data['version']] = true;

            $existing = $this->versionRepository->findOneByExtensionKeyAndVersion($key, $data['version']);

            if (null !== $existing) {
                $existing->update(
                    title: $data['title'],
                    insecure: $data['insecure'],
                    description: $data['description'],
                    uploadComment: $data['uploadComment'],
                    state: $data['state'],
                    typo3Versions: $data['typo3Versions'],
                    uploadDate: $data['uploadDate'],
                );
            } else {
                $this->entityManager->persist(new TerExtensionVersion(
                    extensionKey: $key,
                    version: $data['version'],
                    title: $data['title'],
                    insecure: $data['insecure'],
                    description: $data['description'],
                    uploadComment: $data['uploadComment'],
                    state: $data['state'],
                    typo3Versions: $data['typo3Versions'],
                    uploadDate: $data['uploadDate'],
                ));
            }
        }
    }

    private function syncMeta(string $key): void
    {
        $existingMeta = $this->metaRepository->findOneByExtensionKey($key);
        $linksFetchedAt = $existingMeta?->getLinksFetchedAt();
        if (null !== $existingMeta && null !== $linksFetchedAt && $linksFetchedAt >= $this->clock->now()->modify('-'.self::LINKS_INTERVAL)) {
            $existingMeta->markFetched();

            return;
        }
        // a key unknown to the TER is remembered too, or it would come first in every run
        $meta = $this->apiClient->getExtensionMeta($key) ?? [
            'packagistUrl' => $existingMeta?->getPackagistUrl(),
            'repositoryUrl' => $existingMeta?->getRepositoryUrl(),
            'manualUrl' => $existingMeta?->getManualUrl(),
        ];
        if (null !== $existingMeta) {
            $existingMeta->update($meta['packagistUrl'], $meta['repositoryUrl'], $meta['manualUrl']);

            return;
        }

        $this->entityManager->persist(new TerExtensionMeta(
            $key,
            $meta['packagistUrl'],
            $meta['repositoryUrl'],
            $meta['manualUrl'],
        ));
    }
}
