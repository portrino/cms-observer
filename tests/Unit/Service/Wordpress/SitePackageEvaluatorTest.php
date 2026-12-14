<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Wordpress;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Wordpress\PluginInfo;
use App\Entity\Wordpress\PluginVulnerability;
use App\Repository\Wordpress\PluginInfoRepository;
use App\Repository\Wordpress\PluginVersionRepository;
use App\Repository\Wordpress\PluginVulnerabilityRepository;
use App\Repository\Wordpress\ThemeInfoRepository;
use App\Service\SecurityNotifier;
use App\Service\Wordpress\PackageUpdateResolver;
use App\Service\Wordpress\SitePackageEvaluator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

class SitePackageEvaluatorTest extends TestCase
{
    /**
     * @param list<PluginVulnerability>|null $vulnerabilities null: the Wordfence feed was never synced
     */
    private function createEvaluator(
        PluginInfoRepository $pluginInfoRepository,
        ?array $vulnerabilities = null,
        ?SecurityNotifier $notifier = null,
    ): SitePackageEvaluator {
        $vulnerabilityRepository = self::createStub(PluginVulnerabilityRepository::class);
        $vulnerabilityRepository->method('hasAny')->willReturn(null !== $vulnerabilities);
        $vulnerabilityRepository->method('findBySlug')->willReturn($vulnerabilities ?? []);

        // without a synced version history the resolver falls back to the plugin info
        $resolver = new PackageUpdateResolver(self::createStub(PluginVersionRepository::class), $pluginInfoRepository, self::createStub(ThemeInfoRepository::class));

        return new SitePackageEvaluator($resolver, $vulnerabilityRepository, $notifier ?? self::createStub(SecurityNotifier::class));
    }

    private function createVulnerability(string $toVersion, float $cvssScore, bool $informational = false): PluginVulnerability
    {
        $vulnerability = new PluginVulnerability('id-'.$toVersion.'-'.$cvssScore, 'example-plugin');
        $vulnerability->update(
            title: 'Example vulnerability up to '.$toVersion,
            affectedVersions: [['from_version' => '*', 'from_inclusive' => true, 'to_version' => $toVersion, 'to_inclusive' => true]],
            patchedVersions: [],
            informational: $informational,
            url: 'https://www.wordfence.com/threat-intel/vulnerabilities/example',
            copyrightNotices: [],
            cvssScore: $cvssScore,
            cvssRating: $cvssScore >= 7.0 ? 'High' : 'Medium',
            cve: null,
            publishedAt: null,
            sourceUpdatedAt: null,
        );

        return $vulnerability;
    }

    public function testAnInsecurePluginIsMailedAgainForANewVulnerabilityOnly(): void
    {
        $old = $this->createVulnerability('2.0.0', 9.8);
        $vulnerabilities = [$old];
        $vulnerabilityRepository = self::createStub(PluginVulnerabilityRepository::class);
        $vulnerabilityRepository->method('hasAny')->willReturn(true);
        $vulnerabilityRepository->method('findBySlug')->willReturnCallback(static function () use (&$vulnerabilities): array {
            return $vulnerabilities;
        });
        $mailed = [];
        $notifier = self::createStub(SecurityNotifier::class);
        $notifier->method('addFinding')->willReturnCallback(static function (Site $site, TranslatableMessage $subject, TranslatableMessage $detail) use (&$mailed): void {
            $mailed[] = $detail->getParameters()['id'];
        });
        $resolver = new PackageUpdateResolver(self::createStub(PluginVersionRepository::class), self::createStub(PluginInfoRepository::class), self::createStub(ThemeInfoRepository::class));
        $evaluator = new SitePackageEvaluator($resolver, $vulnerabilityRepository, $notifier);
        $package = $this->createPackage('example-plugin', '1.0.0');

        $evaluator->evaluate($package);
        $evaluator->evaluate($package);
        $vulnerabilities[] = $this->createVulnerability('1.5.0', 4.3);
        $evaluator->evaluate($package);

        self::assertSame(['Example vulnerability up to 2.0.0', 'Example vulnerability up to 1.5.0'], $mailed, 'nothing new, no second mail; a new one whatever its severity');
        self::assertSame($old, $package->getMatchedWordpressVulnerability(), 'the most severe one');
    }

    private function createPackage(string $slug, string $version): SitePackage
    {
        $site = new Site('Example', CmsType::WordPress, 'https://example.test', 'token-hash');

        return new SitePackage($site, $slug, 'Example Plugin', $version, true);
    }

    /**
     * Regression test: WordPress.org's plugin info API can report a "latest"
     * version older than what's actually installed - installed 5.1.0 vs.
     * "latest" 5.0.9 must never be flagged outdated just because the strings
     * differ.
     */
    public function testInstalledVersionNewerThanLatestIsNotOutdated(): void
    {
        $package = $this->createPackage('example-plugin', '5.1.0');

        $info = new PluginInfo('example-plugin', '5.0.9', null, null, null, null);

        $pluginInfoRepository = self::createStub(PluginInfoRepository::class);
        $pluginInfoRepository->method('findOneBySlug')->willReturn($info);

        $evaluator = $this->createEvaluator($pluginInfoRepository);
        $evaluator->evaluateAll([$package]);

        self::assertFalse($package->isOutdated());
        self::assertNull($package->getLatestVersion());
    }

    public function testInstalledVersionOlderThanLatestIsOutdated(): void
    {
        $package = $this->createPackage('example-plugin', '5.0.0');

        $info = new PluginInfo('example-plugin', '5.0.9', null, null, null, null);

        $pluginInfoRepository = self::createStub(PluginInfoRepository::class);
        $pluginInfoRepository->method('findOneBySlug')->willReturn($info);

        $evaluator = $this->createEvaluator($pluginInfoRepository);
        $evaluator->evaluateAll([$package]);

        self::assertTrue($package->isOutdated());
        self::assertSame('5.0.9', $package->getLatestVersion());
    }

    public function testAffectedVersionIsInsecureWithTheMostSevereMatchAndNotifiesOnce(): void
    {
        $package = $this->createPackage('example-plugin', '1.0.0');
        $medium = $this->createVulnerability('1.5.0', 5.3);
        $high = $this->createVulnerability('2.0.0', 8.1);
        $fixedBefore = $this->createVulnerability('0.9.0', 9.8);

        $notifier = $this->createMock(SecurityNotifier::class);
        $notifier->expects(self::once())->method('addFinding');

        $evaluator = $this->createEvaluator(self::createStub(PluginInfoRepository::class), [$medium, $high, $fixedBefore], $notifier);
        $evaluator->evaluate($package);
        $evaluator->evaluate($package); // already insecure: no second mail

        self::assertTrue($package->isInsecure());
        self::assertSame($high, $package->getMatchedWordpressVulnerability());
    }

    public function testInformationalVulnerabilitiesAreIgnored(): void
    {
        $package = $this->createPackage('example-plugin', '1.0.0');

        $evaluator = $this->createEvaluator(self::createStub(PluginInfoRepository::class), [$this->createVulnerability('2.0.0', 5.3, informational: true)]);
        $evaluator->evaluate($package);

        self::assertFalse($package->isInsecure());
        self::assertNull($package->getMatchedWordpressVulnerability());
    }

    public function testNoAffectingVulnerabilityIsSecure(): void
    {
        $package = $this->createPackage('example-plugin', '2.1.0');

        $evaluator = $this->createEvaluator(self::createStub(PluginInfoRepository::class), [$this->createVulnerability('2.0.0', 8.1)]);
        $evaluator->evaluate($package);

        self::assertFalse($package->isInsecure());
    }

    public function testUnknownPluginResetsVersionStatus(): void
    {
        $package = $this->createPackage('unknown-plugin', '1.0.0');

        $pluginInfoRepository = self::createStub(PluginInfoRepository::class);
        $pluginInfoRepository->method('findOneBySlug')->willReturn(null);

        $evaluator = $this->createEvaluator($pluginInfoRepository);
        $evaluator->evaluateAll([$package]);

        self::assertNull($package->isOutdated());
        self::assertNull($package->isInsecure());
        self::assertNull($package->getLatestVersion());
    }
}
