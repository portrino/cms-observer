<?php

declare(strict_types=1);

namespace App\Service\Wordpress;

use App\Entity\PackageType;
use App\Entity\SitePackage;
use App\Entity\Wordpress\PluginVulnerability;
use App\Repository\Wordpress\PluginVulnerabilityRepository;
use App\Service\SecurityNotifier;
use App\Utility\AdvisoryUtility;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Resolves a WordPress plugin package's status. Callers are responsible for
 * only passing WordPress plugin packages (e.g. via
 * SitePackageRepository::findByPackageType(PackageType::WordpressPlugin)) -
 * see SitePackageTerEvaluator for TYPO3 extensions.
 *
 * Outdated comes from the synced wordpress.org versions (PackageUpdateResolver,
 * only versions installable on the site's WordPress), insecure from synced Wordfence vulnerabilities (Wordpress\PluginVulnerability),
 * since WordPress.org's plugin info API has no security field. Informational
 * vulnerabilities (no real-world impact) are ignored. Insecure stays null
 * (unknown) until the Wordfence feed was synced at least once.
 */
class SitePackageEvaluator
{
    private bool $vulnerabilityFeedSynced = false;

    public function __construct(
        private readonly PackageUpdateResolver $updateResolver,
        private readonly PluginVulnerabilityRepository $vulnerabilityRepository,
        private readonly SecurityNotifier $securityNotifier,
    ) {
    }

    public function evaluate(SitePackage $package): void
    {
        $wasInsecure = $package->isInsecure();

        $vulnerabilities = [];
        $insecure = null;
        if ($this->isVulnerabilityFeedSynced()) {
            $vulnerabilities = $this->advisories($package);
            $insecure = [] !== $vulnerabilities;
        }

        $isTheme = PackageType::WordpressTheme === $package->getPackageType();
        $package->setVersionStatus($insecure, null, null);
        $coreVersion = $package->getSite()->getCurrentCoreVersion();
        $package->applyUpdate($isTheme
            ? $this->updateResolver->forTheme($package->getName(), $package->getVersion(), $coreVersion)
            : $this->updateResolver->forPlugin($package->getName(), $package->getVersion(), $coreVersion));
        $package->setMatchedWordpressVulnerability($vulnerabilities[0] ?? null);

        $vulnerability = AdvisoryUtility::toReport($vulnerabilities, true === $wasInsecure, $package->getNewestAdvisoryAt())[0] ?? null;
        $package->setNewestAdvisoryAt(AdvisoryUtility::newestReportedAt($vulnerabilities, $package->getNewestAdvisoryAt()));

        if (null !== $vulnerability) {
            $this->securityNotifier->addFinding(
                $package->getSite(),
                new TranslatableMessage($isTheme ? 'event.subject.theme' : 'event.subject.plugin', ['name' => $package->getName(), 'version' => $package->getVersion()]),
                new TranslatableMessage('event.detail.vulnerability', [
                    'id' => $vulnerability->getCve() ?? $vulnerability->getTitle(),
                    'severity' => $vulnerability->getCvssRating() ?? 'unknown',
                    'url' => $vulnerability->getUrl(),
                ]),
            );
        }
    }

    /**
     * @param iterable<SitePackage> $packages
     */
    public function evaluateAll(iterable $packages): void
    {
        foreach ($packages as $package) {
            $this->evaluate($package);
        }
    }

    /**
     * The vulnerabilities that affect the package's version, most severe first; informational ones
     * have no real-world impact.
     *
     * @return list<PluginVulnerability>
     */
    public function advisories(SitePackage $package): array
    {
        $matches = array_filter(
            $this->vulnerabilityRepository->findBySlug($package->getName(), $package->getPackageType()),
            static fn (PluginVulnerability $v): bool => !$v->isInformational() && $v->affects($package->getVersion()),
        );
        usort($matches, static fn (PluginVulnerability $a, PluginVulnerability $b): int => ($b->getCvssScore() ?? 0.0) <=> ($a->getCvssScore() ?? 0.0));

        return $matches;
    }

    // once synced, the feed never goes away again, so only the "not yet" answer is re-checked
    private function isVulnerabilityFeedSynced(): bool
    {
        return $this->vulnerabilityFeedSynced = $this->vulnerabilityFeedSynced || $this->vulnerabilityRepository->hasAny();
    }
}
