<?php

declare(strict_types=1);

namespace App\Service\Wordpress;

use App\Entity\Wordpress\CoreRelease;
use App\Repository\Wordpress\CoreReleaseRepository;
use App\Service\SourceEntries;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Syncs WordPress core release data from api.wordpress.org's stable-check
 * feed - a single global feed shared by every monitored WordPress site, so
 * it's synced once here rather than by each site. Unlike TYPO3's release
 * feed, this one already gives us insecure/outdated/latest directly per
 * version, so there's no separate maintenance-window logic to replicate.
 * Release dates aren't in that feed either, so they're scraped separately
 * from core.svn.wordpress.org (Wordpress\ApiClient::getCoreTagDates()) - one
 * extra request per sync run, not per version. The PHP and database minimum
 * comes from the version check, one more request.
 */
class CoreReleaseSynchronizer
{
    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly CoreReleaseRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly SourceEntries $sourceEntries,
    ) {
    }

    public function sync(): int
    {
        $statuses = $this->sourceEntries->readable(
            'the wordpress.org core versions',
            $this->apiClient->getCoreReleaseStatuses(),
            static fn (string $status): bool => in_array($status, ['insecure', 'outdated', 'latest'], true),
        );

        $latestVersion = array_search('latest', $statuses, true);
        // the feed always has one latest and many insecure versions; renamed, they would count as secure
        if (false === $latestVersion || !in_array('insecure', $statuses, true)) {
            throw new \UnexpectedValueException('No latest or no insecure version in the response of wordpress.org, did its format change? The known data is kept.');
        }

        $releaseDates = $this->apiClient->getCoreTagDates();
        $requirements = $this->apiClient->getCoreRequirements();

        foreach ($statuses as $version => $status) {
            $insecure = 'insecure' === $status;
            $releaseDate = $releaseDates[$version] ?? null;

            $release = $this->repository->findOneByVersion($version);
            if (null !== $release) {
                $release->update($latestVersion, $insecure, $releaseDate);
            } else {
                $this->entityManager->persist($release = new CoreRelease($version, $latestVersion, $insecure, $releaseDate));
            }
            if (isset($requirements[$version])) {
                $release->setRequirements($requirements[$version]);
            }
        }

        $this->entityManager->flush();

        return count($statuses);
    }
}
