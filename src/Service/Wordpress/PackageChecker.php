<?php

declare(strict_types=1);

namespace App\Service\Wordpress;

use App\Dto\Wordpress\PackageCheck;
use App\Dto\Wordpress\PackageCheckStatus;
use App\Entity\PackageType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Repository\SitePackageRepository;
use App\Repository\Wordpress\PluginInfoRepository;
use App\Repository\Wordpress\ThemeInfoRepository;
use App\Utility\VersionUtility;

/**
 * Whether the plugins and themes of a site are ready for a WordPress version, by the newest
 * version of each on wordpress.org.
 */
final readonly class PackageChecker
{
    public function __construct(
        private SitePackageRepository $packageRepository,
        private PluginInfoRepository $pluginInfoRepository,
        private ThemeInfoRepository $themeInfoRepository,
    ) {
    }

    /**
     * @return list<PackageCheck>
     */
    public function check(Site $site, string $coreVersion): array
    {
        return array_map(
            fn (SitePackage $package): PackageCheck => $this->checkPackage($package, $coreVersion),
            $this->packageRepository->findBy(['site' => $site], ['title' => 'ASC', 'id' => 'ASC']),
        );
    }

    private function checkPackage(SitePackage $package, string $coreVersion): PackageCheck
    {
        $isTheme = PackageType::WordpressTheme === $package->getPackageType();
        $plugin = $isTheme ? null : $this->pluginInfoRepository->findOneBySlug($package->getName());
        $latest = $isTheme ? $this->themeInfoRepository->findOneBySlug($package->getName())?->getLatestVersion() : $plugin?->getLatestVersion();
        $testedUpTo = $plugin?->getTestedUpToWpVersion();

        $status = match (true) {
            null === $latest => PackageCheckStatus::Manual,
            // by minor: tested with 7.2 covers 7.2.1
            null !== $testedUpTo && version_compare(VersionUtility::minor($testedUpTo), VersionUtility::minor($coreVersion), '<') => PackageCheckStatus::Untested,
            version_compare($latest, $package->getVersion(), '>') => PackageCheckStatus::Update,
            null === $testedUpTo => PackageCheckStatus::Manual,
            default => PackageCheckStatus::Compatible,
        };

        return new PackageCheck($package->getTitle(), $package->getVersion(), $status, $latest, $testedUpTo);
    }
}
