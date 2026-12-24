<?php

declare(strict_types=1);

namespace App\Service\Demo;

use App\Dto\PackageReport;
use App\Dto\SiteReportRequest;
use App\Entity\CmsType;
use App\Entity\Organization;
use App\Entity\PackageType;
use App\Entity\Site;
use App\Entity\UpgradeCalculation;
use App\Entity\UpgradeCalculationVersion;
use App\Repository\AgencySettingsRepository;
use App\Repository\SitePackageRepository;
use App\Repository\SiteRepository;
use App\Security\SiteTokenFactory;
use App\Service\SecurityNotifier;
use App\Service\SiteReportIngestor;
use App\Service\Typo3\SitePackageTerEvaluator;
use App\Service\UpgradeCalculationDrafter;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fills an Observer with the demo projects (DemoProjects), so it can be tried without sites
 * pushing reports: through the same report ingestion as the API, so they're rated like real ones.
 */
class DemoSeeder
{
    private const string AUTHOR = 'Demo';
    private const float HOURLY_RATE = 100.0;
    private const float MANAGEMENT_PERCENT = 10.0;

    public function __construct(
        private readonly SiteReportIngestor $ingestor,
        private readonly UpgradeCalculationDrafter $drafter,
        private readonly SiteRepository $siteRepository,
        private readonly AgencySettingsRepository $settingsRepository,
        private readonly SitePackageTerEvaluator $terEvaluator,
        private readonly SitePackageRepository $packageRepository,
        private readonly SecurityNotifier $securityNotifier,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Whether the Observer has projects already, the seed then only runs when forced */
    public function hasProjects(): bool
    {
        return $this->siteRepository->count() > 0;
    }

    /**
     * @return int the projects created, each with an older and a current report
     */
    public function seedProjects(): int
    {
        // rates for the upgrade calculations, unless the agency saved settings of its own
        $settings = $this->settingsRepository->get();
        if (null === $settings->getId()) {
            $settings->setUpgradeCalculationDefaults(self::HOURLY_RATE, self::MANAGEMENT_PERCENT);
            $this->entityManager->persist($settings);
        }

        $organizations = [];
        foreach (DemoProjects::ORGANIZATIONS as $name => $description) {
            $this->entityManager->persist($organizations[$name] = new Organization($name, $description));
        }

        foreach (DemoProjects::PROJECTS as $name => [$organization, $type, $sla, $core, $php, $db, $platform, $packages]) {
            $site = new Site($name, $type, 'https://'.self::hostOf($name), new SiteTokenFactory()->generate()[1], $sla, $organizations[$organization]);
            $this->entityManager->persist($site);
            $this->entityManager->flush();

            foreach ([0, 1] as $state) {
                $this->report($site, $core[$state], $php, $db, $platform, self::versionsOf($packages, 1 + $state), $packages);
            }
        }
        $this->rateTerVersions();

        return count(DemoProjects::PROJECTS);
    }

    /**
     * Projects shaped like a production Observer's, to check how pages perform with them: half
     * TYPO3, half WordPress, about 30 packages each and two large multisites. Each takes the
     * packages of a demo project of its CMS and adds generated ones.
     *
     * @return int the projects created
     */
    public function seedLoadProjects(int $count): int
    {
        $templates = [CmsType::Typo3->value => [], CmsType::WordPress->value => []];
        foreach (DemoProjects::PROJECTS as $project) {
            if (isset($templates[$project[1]->value])) {
                $templates[$project[1]->value][] = $project;
            }
        }

        for ($number = 1; $number <= $count; ++$number) {
            $type = 0 === $number % 2 || $number >= $count - 1 ? CmsType::WordPress : CmsType::Typo3;
            $candidates = $templates[$type->value];
            [, , $sla, $core, $php, $db, $platform, $packages] = $candidates[$number % count($candidates)];
            $packages += self::generatedPackages($type, self::packageCountOf($number, $count) - count($packages));

            $site = new Site(sprintf('Load test %02d', $number), $type, sprintf('https://load-test-%02d.example.test', $number), new SiteTokenFactory()->generate()[1], $sla);
            $this->entityManager->persist($site);
            $this->entityManager->flush();
            foreach ([0, 1] as $state) {
                $this->report($site, $core[$state], $php, $db, $platform, self::versionsOf($packages, 1 + $state), $packages);
            }
            // the ingestion keeps every package it loaded, which slows down each following project
            $this->entityManager->clear();
        }
        $this->rateTerVersions();

        return $count;
    }

    /** 24 to 36 packages, the last two projects 56 and 66 like large WordPress multisites */
    private static function packageCountOf(int $number, int $count): int
    {
        return match ($number) {
            $count => 66,
            $count - 1 => 56,
            default => 24 + ($number * 7) % 13,
        };
    }

    /**
     * Made-up packages, every third with an update between the two reports.
     *
     * @return array<string, array{string, string, string, ?string, string}>
     */
    private static function generatedPackages(CmsType $type, int $count): array
    {
        $packages = [];
        for ($number = 1; $number <= $count; ++$number) {
            $key = sprintf(CmsType::Typo3 === $type ? 'load_ext_%02d' : 'load-plugin-%02d', $number);
            $packages[$key] = [
                sprintf('Load test package %d', $number),
                sprintf('1.%d.0', $number),
                sprintf(0 === $number % 3 ? '1.%d.1' : '1.%d.0', $number),
                CmsType::Typo3 === $type ? 'load-test/'.str_replace('_', '-', $key) : null,
                CmsType::Typo3 === $type ? 'extension' : 'plugin',
            ];
        }

        return $packages;
    }

    /**
     * A saved upgrade calculation for the demo TYPO3 project, then a report with updated
     * packages: refreshing it shows the rows to check. Only with the release data synced.
     *
     * @return bool false when no newer major is known for the project yet
     */
    public function seedCalculation(): bool
    {
        $site = $this->siteRepository->findOneBy(['name' => DemoProjects::CALCULATION_PROJECT]) ?? throw new \LogicException('Seed the projects first.');
        $targets = $this->drafter->targetMajors($site);
        if ([] === $targets) {
            return false;
        }

        $calculation = new UpgradeCalculation($site, (int) $site->getCurrentCoreVersion(), $targets[0]);
        $settings = $this->settingsRepository->get();
        $this->entityManager->persist($calculation);
        $this->entityManager->persist(new UpgradeCalculationVersion(
            calculation: $calculation,
            author: self::AUTHOR,
            hourlyRate: $settings->getDefaultHourlyRate() ?? self::HOURLY_RATE,
            managementPercent: $settings->getDefaultManagementPercent() ?? self::MANAGEMENT_PERCENT,
            final: false,
            items: $this->drafter->draft($site, $targets[0]),
            note: 'Demo',
            remarks: null,
        ));
        $this->entityManager->flush();

        [, , , $core, $php, $db, $platform, $packages] = DemoProjects::PROJECTS[DemoProjects::CALCULATION_PROJECT];
        $this->report($site, $core[1], $php, $db, $platform, DemoProjects::CALCULATION_UPDATE + self::versionsOf($packages, 2), $packages);
        $this->rateTerVersions();

        return true;
    }

    /** reports don't rate TYPO3 extensions against their TER versions, only the sync does */
    private function rateTerVersions(): void
    {
        $this->terEvaluator->evaluateAll($this->packageRepository->findByPackageType(PackageType::Typo3CmsExtension));
        $this->entityManager->flush();
        $this->securityNotifier->flush();
    }

    /** "bergblick-tourismus-shop.example.test" for "Bergblick Tourismus – Shop" */
    private static function hostOf(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT', $name);

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(false === $ascii ? $name : $ascii)), '-').'.example.test';
    }

    /**
     * @param array<string, array{string, string, string, ?string, string}> $packages
     * @param int                                                           $state    1 before, 2 now
     *
     * @return array<string, string> by package key
     */
    private static function versionsOf(array $packages, int $state): array
    {
        $versions = [];
        foreach ($packages as $key => $package) {
            $versions[$key] = 1 === $state ? $package[1] : $package[2];
        }

        return $versions;
    }

    /**
     * @param array<string, string>                                         $versions by package key
     * @param array<string, array{string, string, string, ?string, string}> $packages
     */
    private function report(Site $site, string $core, string $php, string $db, string $platform, array $versions, array $packages): void
    {
        $reports = [];
        foreach ($packages as $key => [$title, , , $composerName, $type]) {
            $reports[] = new PackageReport($key, $title, $versions[$key], true, $composerName, $type);
        }

        $this->ingestor->ingest($site, new SiteReportRequest(
            coreVersion: $core,
            phpVersion: $php,
            dbVersion: $db,
            clientVersion: 'demo',
            applicationContext: 'Production',
            domains: [(string) parse_url($site->getUrl(), PHP_URL_HOST)],
            dbPlatform: $platform,
            packages: $reports,
        ));
    }
}
