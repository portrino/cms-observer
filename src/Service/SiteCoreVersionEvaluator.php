<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CmsType;
use App\Entity\CoreReleaseInterface;
use App\Entity\Craft\Advisory as CraftAdvisory;
use App\Entity\Site;
use App\Entity\Typo3\CoreAdvisory as Typo3CoreAdvisory;
use App\Entity\Typo3\CoreRelease as Typo3CoreRelease;
use App\Repository\AbstractCoreReleaseRepository;
use App\Repository\Craft\AdvisoryRepository as CraftAdvisoryRepository;
use App\Repository\Craft\CoreReleaseRepository as CraftCoreReleaseRepository;
use App\Repository\EndOfLifeReleaseRepository;
use App\Repository\Typo3\CoreAdvisoryRepository as Typo3CoreAdvisoryRepository;
use App\Repository\Typo3\CoreReleaseRepository as Typo3CoreReleaseRepository;
use App\Repository\Wordpress\CoreReleaseRepository as WordpressCoreReleaseRepository;
use App\Service\Craft\AdvisorySynchronizer as CraftAdvisorySynchronizer;
use App\Utility\AdvisoryUtility;
use App\Utility\ComposerUtility;
use App\Utility\Craft\AdvisoryUtility as CraftAdvisoryUtility;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Cross-references a site's reported core version against the synced
 * core-release data of its CMS to determine whether it's insecure and/or
 * outdated. Every CMS's release implements CoreReleaseInterface, so the
 * evaluation below is CMS-agnostic once the right repository has resolved
 * the release.
 */
class SiteCoreVersionEvaluator
{
    public function __construct(
        private readonly Typo3CoreReleaseRepository $typo3ReleaseRepository,
        private readonly WordpressCoreReleaseRepository $wordpressReleaseRepository,
        private readonly CraftCoreReleaseRepository $craftReleaseRepository,
        private readonly CraftAdvisoryRepository $craftAdvisoryRepository,
        private readonly Typo3CoreAdvisoryRepository $typo3AdvisoryRepository,
        private readonly EndOfLifeReleaseRepository $endOfLifeReleaseRepository,
        private readonly SecurityNotifier $securityNotifier,
    ) {
    }

    public function evaluate(Site $site): void
    {
        $version = $site->getCurrentCoreVersion();
        if (null === $version) {
            return;
        }

        $release = $this->releaseRepository($site->getType())->findOneByVersion($version);

        $wasInsecure = $site->isCoreInsecure();

        if (null === $release) {
            // Unknown version - e.g. release feed not synced yet, or a dev/pre-release build.
            $site->setCoreStatus(null, null, null);

            return;
        }

        $site->setCoreStatus(
            $release->isInsecure(),
            !$release->isLatest(),
            $release->isLatest() ? null : $release->getLatestVersion(),
        );

        if ($release->isInsecure()) {
            $this->reportInsecure($site, $release, true === $wasInsecure);
        } elseif (true === $wasInsecure) {
            $this->securityNotifier->recordResolved($site, new TranslatableMessage('event.subject.core', ['cms' => $site->getType()->label(), 'version' => $version]), new TranslatableMessage('event.detail.core_secure'));
        }
    }

    /**
     * Re-evaluates every given site. Called after syncing fresh release data,
     * since a newly-published security release can change an already-reported
     * version's status without that site pushing a new report.
     *
     * @param iterable<Site> $sites
     */
    public function evaluateAll(iterable $sites): void
    {
        foreach ($sites as $site) {
            $this->evaluate($site);
        }
    }

    /**
     * Major-version-aware core status for a sites table listing: whether a
     * newer release exists within the site's own major line, that release's
     * version, and the latest release of a newer major if one exists. Sites
     * with no reported core version yet get a null/unknown entry, matching
     * the tri-state convention used elsewhere.
     *
     * @param iterable<Site> $sites
     *
     * @return array<int, array{outdated: ?bool, latestInMajor: ?string, newerMajor: ?CoreReleaseInterface}>
     */
    public function majorStatusBySite(iterable $sites): array
    {
        $versionsByType = [];
        foreach ($sites as $site) {
            if (null !== $version = $site->getCurrentCoreVersion()) {
                $versionsByType[$site->getType()->value][$version] = $version;
            }
        }
        $newerByType = [];
        foreach ($versionsByType as $type => $versions) {
            $newerByType[$type] = $this->releaseRepository(CmsType::from($type))->findNewerForVersions(array_values($versions));
        }

        $status = [];
        foreach ($sites as $site) {
            $version = $site->getCurrentCoreVersion();
            $siteId = (int) $site->getId();

            if (null === $version) {
                $status[$siteId] = ['outdated' => null, 'latestInMajor' => null, 'newerMajor' => null];

                continue;
            }

            $newer = $newerByType[$site->getType()->value][$version] ?? $this->newerReleases($site);

            $status[$siteId] = [
                'outdated' => [] !== $newer['inMajor'],
                'latestInMajor' => ($newer['inMajor'][0] ?? null)?->getVersion(),
                'newerMajor' => $newer['newerMajor'],
            ];
        }

        return $status;
    }

    /**
     * Releases newer than the site's core version within its major line
     * (newest first), and the latest release of the next major, both from the
     * release data of the site's own CMS.
     *
     * @return array{inMajor: list<CoreReleaseInterface>, newerMajor: ?CoreReleaseInterface}
     */
    public function newerReleases(Site $site): array
    {
        $version = $site->getCurrentCoreVersion();
        $repository = $this->releaseRepository($site->getType());

        return [
            'inMajor' => $repository->findNewerThan($version),
            'newerMajor' => $repository->findLatestInNewerMajor($version),
        ];
    }

    /**
     * Every release of the majors above the site's core version, newest first: listed on the
     * project page for planning an upgrade.
     *
     * @return list<CoreReleaseInterface>
     */
    public function releasesInNewerMajors(Site $site): array
    {
        return $this->releaseRepository($site->getType())->findInNewerMajors($site->getCurrentCoreVersion());
    }

    /**
     * TYPO3 major => its support status, to color the compatibility badges of TER versions; empty
     * for the other CMS.
     *
     * @return array<int, 'supported'|'extended'|'unsupported'>
     */
    public function typo3SupportStatus(Site $site): array
    {
        $status = [];
        if (CmsType::Typo3 === $site->getType()) {
            foreach ($this->endOfLifeReleaseRepository->findBy(['product' => 'typo3']) as $release) {
                $status[(int) $release->getCycle()] = $release->getSupportStatus();
            }
        }

        return $status;
    }

    /**
     * The known vulnerabilities of the site's core version, most severe first: why it is insecure.
     *
     * @return list<CraftAdvisory|Typo3CoreAdvisory>
     */
    public function advisories(Site $site): array
    {
        $version = $site->getCurrentCoreVersion();
        if (null === $version) {
            return [];
        }

        return match ($site->getType()) {
            CmsType::Craft => CraftAdvisoryUtility::affecting($this->craftAdvisoryRepository->findByPackageName(CraftAdvisorySynchronizer::CORE_PACKAGE), $version),
            // only once the site is rated, so the reason never contradicts the badge
            CmsType::Typo3 => true === $site->isCoreInsecure() ? $this->typo3Advisories($version) : [],
            CmsType::WordPress => [],
        };
    }

    /**
     * @return list<Typo3CoreAdvisory> most severe first
     */
    private function typo3Advisories(string $version): array
    {
        // unknown is not affected, e.g. a version Composer can't parse
        $matches = array_values(array_filter($this->typo3AdvisoryRepository->findAll(), static fn (Typo3CoreAdvisory $advisory): bool => ComposerUtility::satisfies($version, $advisory->getAffectedVersions()) ?? false));
        usort($matches, static fn (Typo3CoreAdvisory $a, Typo3CoreAdvisory $b): int => $b->getSeverityRank() <=> $a->getSeverityRank());

        return $matches;
    }

    /**
     * The support end that makes the site's core version insecure, from the same data that rated
     * it: get.typo3.org's maintenance window for TYPO3 (public releases of an ELTS major included),
     * endoflife.date for Craft. WordPress only says a version is insecure, not why.
     *
     * @return array{major: int, since: ?\DateTimeImmutable, url: ?string}|null
     */
    public function endOfLife(Site $site): ?array
    {
        $version = $site->getCurrentCoreVersion();
        $release = null !== $version ? $this->releaseRepository($site->getType())->findOneByVersion($version) : null;

        return null !== $release ? $this->releaseEndOfLife($site, $release) : null;
    }

    /**
     * @return array{major: int, since: ?\DateTimeImmutable, url: ?string}|null
     */
    private function releaseEndOfLife(Site $site, CoreReleaseInterface $release): ?array
    {
        if (!$release->isInsecure()) {
            return null;
        }

        return match (true) {
            $release instanceof Typo3CoreRelease => $this->typo3EndOfLife($release),
            CmsType::Craft === $site->getType() => $this->craftEndOfLife($release),
            default => null,
        };
    }

    /**
     * Mails a core version that became insecure, and one already insecure once an advisory
     * turns up that the site wasn't told about yet.
     */
    private function reportInsecure(Site $site, CoreReleaseInterface $release, bool $wasInsecure): void
    {
        $advisories = $this->advisories($site);
        $newestReportedAt = $site->getNewestCoreAdvisoryAt();
        $site->setNewestCoreAdvisoryAt(AdvisoryUtility::newestReportedAt($advisories, $newestReportedAt));

        $report = AdvisoryUtility::toReport($advisories, $wasInsecure, $newestReportedAt);
        if ($wasInsecure && [] === $report) {
            return;
        }

        $this->securityNotifier->addFinding(
            $site,
            new TranslatableMessage('event.subject.core', ['cms' => $site->getType()->label(), 'version' => $site->getCurrentCoreVersion()]),
            $this->insecureDetail($site, $release, $report),
        );
    }

    /**
     * Why the core version is insecure, the same reason the project page shows: its most severe
     * advisory, else the support end of its major.
     *
     * @param list<CraftAdvisory|Typo3CoreAdvisory> $advisories the ones to report, most severe first
     */
    private function insecureDetail(Site $site, CoreReleaseInterface $release, array $advisories): TranslatableMessage
    {
        if ([] !== $advisories) {
            return new TranslatableMessage('event.detail.core_advisory', [
                'id' => $advisories[0]->getCve() ?? $advisories[0]->getTitle(),
                'severity' => $advisories[0]->getSeverity() ?? 'unknown',
                'url' => $advisories[0]->getLink(),
                'more' => count($advisories) - 1,
            ]);
        }

        $endOfLife = $this->releaseEndOfLife($site, $release);
        $parameters = ['cms' => $site->getType()->label(), 'major' => $endOfLife['major'] ?? 0];

        return match (true) {
            null === $endOfLife => new TranslatableMessage('event.detail.core_insecure'),
            null === $endOfLife['since'] => new TranslatableMessage('event.detail.core_end_of_life', $parameters),
            // a timestamp, as the history stores only scalar parameters
            default => new TranslatableMessage('event.detail.core_end_of_life_since', $parameters + ['since' => $endOfLife['since']->getTimestamp()]),
        };
    }

    /**
     * @return array{major: int, since: ?\DateTimeImmutable, url: ?string}|null
     */
    private function typo3EndOfLife(Typo3CoreRelease $release): ?array
    {
        $since = $release->getMaintainedUntil();
        if ($release->isActive() || null === $since) {
            return null;
        }

        return ['major' => $release->getMajor(), 'since' => $since, 'url' => $this->endOfLifeReleaseRepository->findOneByProductAndCycle('typo3', (string) $release->getMajor())?->getEolUrl()];
    }

    /**
     * @return array{major: int, since: ?\DateTimeImmutable, url: ?string}|null
     */
    private function craftEndOfLife(CoreReleaseInterface $release): ?array
    {
        $cycle = $this->endOfLifeReleaseRepository->findOneByProductAndCycle('craft-cms', (string) $release->getMajor());

        return true === $cycle?->isEol() ? ['major' => $release->getMajor(), 'since' => null, 'url' => $cycle->getEolUrl()] : null;
    }

    /**
     * @return AbstractCoreReleaseRepository<covariant CoreReleaseInterface>
     */
    private function releaseRepository(CmsType $type): AbstractCoreReleaseRepository
    {
        return match ($type) {
            CmsType::Typo3 => $this->typo3ReleaseRepository,
            CmsType::WordPress => $this->wordpressReleaseRepository,
            CmsType::Craft => $this->craftReleaseRepository,
        };
    }
}
