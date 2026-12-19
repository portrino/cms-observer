<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\CmsType;
use App\Entity\Craft\Advisory as CraftAdvisory;
use App\Entity\Craft\CoreRelease as CraftCoreRelease;
use App\Entity\Craft\PluginVersion as CraftPluginVersion;
use App\Entity\EndOfLifeRelease;
use App\Entity\Organization;
use App\Entity\PackageType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\SiteReport;
use App\Entity\Typo3\CoreAdvisory as Typo3CoreAdvisory;
use App\Entity\Typo3\CoreRelease as Typo3CoreRelease;
use App\Entity\Typo3\PackagistVersion;
use App\Entity\Typo3\ReleaseType;
use App\Entity\Typo3\TerExtensionVersion;
use App\Entity\Wordpress\PluginVersion;
use App\Service\Craft\SitePackageEvaluator as CraftSitePackageEvaluator;
use App\Service\Typo3\SitePackageTerEvaluator;
use App\Service\Wordpress\SitePackageEvaluator;
use App\Tests\Functional\CreatesUserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class DashboardSiteShowTest extends WebTestCase
{
    use CreatesUserTrait;

    public function testShowsContextClientVersionDomainsAndRejectedReports(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-context@example.test', 'Site Context', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Context Site', CmsType::Typo3, 'https://context.test', 'hash-context');
        $site->recordReport('13.4.0', '8.3.0', '10.11.0');
        $site->recordRejectedReport(['staging.context.test']);
        $entityManager->persist($site);
        $entityManager->persist(new SiteReport($site, '13.4.0', '8.3.0', '10.11.0', [
            'clientVersion' => '1.1.0',
            'applicationContext' => 'Production/Live',
            'domains' => ['context.test', 'www.context.test'],
        ]));
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-warning', 'Rejected report from staging.context.test');
        self::assertSelectorExists('a[href="/projects/'.$site->getId().'/calculations"]');
        $systemInformation = $client->getCrawler()->filter('table')->first()->text();
        self::assertStringContainsString('Production/Live', $systemInformation);
        self::assertStringContainsString('1.1.0', $systemInformation);
        self::assertStringContainsString('Domains (2)', $systemInformation);
        self::assertSelectorExists('a[href="https://www.context.test"]');
        self::assertSelectorNotExists('details');
    }

    public function testCollapsesLongDomainLists(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-multisite@example.test', 'Site Multisite', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Multisite', CmsType::Typo3, 'https://main.test', 'hash-multisite');
        $site->recordReport('13.4.0', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist(new SiteReport($site, '13.4.0', '8.3.0', '10.11.0', [
            'domains' => ['g.test', 'f.test', 'e.test', 'd.test', 'main.test', 'C.test', 'b.test', 'a.test'],
        ]));
        $entityManager->flush();

        $crawler = $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        $domains = static fn (string $selector): array => $crawler->filter($selector)->each(static fn (Crawler $link): string => trim($link->text()));
        self::assertSame(['main.test', 'a.test', 'b.test'], $domains('td > ul a'));
        self::assertSame(['c.test', 'd.test', 'e.test', 'f.test', 'g.test'], $domains('details ul a'));
        self::assertSelectorTextSame('details summary', '5 more domains');
    }

    public function testCraftProjectLinksItsPluginsAndHasNoCalculations(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-craft@example.test', 'Site Craft', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Craft Site', CmsType::Craft, 'https://craft.test', 'hash-craft');
        $site->recordReport('5.12.4', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist($package = new SitePackage($site, 'seomatic', 'SEOmatic', '5.1.24', true, 'nystudio107/craft-seomatic'));
        $entityManager->persist(new CraftPluginVersion('nystudio107/craft-seomatic', '5.2.0', null, '^5.0.0'));
        $entityManager->persist(new CraftPluginVersion('nystudio107/craft-seomatic', '6.0.0', null, '^6.0.0'));
        $entityManager->persist(new CraftAdvisory('PKSA-seo-page', 'nystudio107/craft-seomatic', 'Stored XSS in SEOmatic', 'https://github.com/advisories/GHSA-test', '<5.2.0', null, 'high'));
        $entityManager->persist(new CraftAdvisory('PKSA-seo-ssrf', 'nystudio107/craft-seomatic', 'SSRF in SEOmatic', 'https://github.com/advisories/GHSA-ssrf', '<5.2.0', null, 'medium'));
        $entityManager->flush();
        static::getContainer()->get(CraftSitePackageEvaluator::class)->evaluate($package);
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('img[alt="Craft CMS"]');
        self::assertSelectorExists('a[href="https://packagist.org/packages/nystudio107/craft-seomatic"]');
        self::assertSelectorNotExists('a[href="/projects/'.$site->getId().'/calculations"]');
        // every advisory that was mailed, not only the most severe one of the badge
        self::assertSame(['Stored XSS in SEOmatic', 'SSRF in SEOmatic'], $client->getCrawler()->filter('.accordion-body .alert-danger li a')->each(static fn (Crawler $link): string => $link->text()));
        $details = $client->getCrawler()->filter('.accordion-body table')->text();
        self::assertStringContainsString('5.2.0', $details);
        // shown for planning the upgrade, muted: it needs a newer Craft CMS
        self::assertSelectorExists('.accordion-body tr.row-newer-core .version-number:contains("6.0.0")');
        self::assertSelectorExists('.accordion-body tr.row-latest .version-number:contains("5.2.0")');
        self::assertSelectorNotExists('.accordion-body .alert-info', 'a newer version installs on the site\'s Craft CMS');

        // no upgrade calculations for Craft yet: not drafted with another CMS's resolver
        $client->request('GET', '/projects/'.$site->getId().'/calculations');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=6');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheCoreSectionNamesTheAdvisoriesOfTheCraftVersion(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-craft-core@example.test', 'Site Craft Core', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Craft Core Site', CmsType::Craft, 'https://craft-core.test', 'hash-craft-core');
        $site->recordReport('5.12.5', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist(new CraftAdvisory('PKSA-core-sqli', 'craftcms/cms', 'SQL injection via GraphQL arguments', 'https://github.com/craftcms/cms/security/advisories/GHSA-core-sqli', '>=5.0.0,<5.12.6', null, 'critical'));
        $entityManager->persist(new CraftAdvisory('PKSA-core-old', 'craftcms/cms', 'Fixed long ago', 'https://github.com/craftcms/cms/security/advisories/GHSA-core-old', '>=5.0.0,<5.10.0', null, 'high'));
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#coreAccordionBody .alert-danger a[href="https://github.com/craftcms/cms/security/advisories/GHSA-core-sqli"]');
        self::assertSelectorTextContains('#coreAccordionBody .alert-danger', 'SQL injection via GraphQL arguments');
        self::assertSelectorTextContains('#coreAccordionBody .alert-danger', 'known vulnerability, severity critical.');
        self::assertSelectorTextNotContains('#coreAccordionBody', 'Fixed long ago');
    }

    public function testTheCoreSectionNamesTheAdvisoriesOfTheTypo3Version(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-typo3-core@example.test', 'Site TYPO3 Core', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('TYPO3 Core Site', CmsType::Typo3, 'https://typo3-core.test', 'hash-typo3-core');
        $site->recordReport('14.3.11', '8.3.0', '10.11.0');
        $site->setCoreStatus(true, true, '14.3.12');
        $entityManager->persist($site);
        // the same version rated secure by get.typo3.org: no reason that contradicts the badge
        $secure = new Site('TYPO3 Core Secure Site', CmsType::Typo3, 'https://typo3-core-secure.test', 'hash-typo3-core-secure');
        $secure->recordReport('14.3.11', '8.3.0', '10.11.0');
        $secure->setCoreStatus(false, true, '14.3.12');
        $entityManager->persist($secure);
        $entityManager->persist(new Typo3CoreAdvisory('CVE-2026-119623', 'TYPO3-CORE-SA-2026-027: Missing Authentication in Installer', 'https://news.typo3.com/security/advisory/typo3-core-sa-2026-027', '>=14.0.0,<14.3.12', 'CVE-2026-119623', 'critical', ['typo3/cms', 'typo3/cms-install']));
        $entityManager->persist(new Typo3CoreAdvisory('CVE-2026-1', 'TYPO3-CORE-SA-2026-001: Fixed long ago', 'https://news.typo3.com/security/advisory/typo3-core-sa-2026-001', '>=14.0.0,<14.1.0', 'CVE-2026-1', 'high', ['typo3/cms-core']));
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#coreAccordionBody .alert-danger a[href="https://news.typo3.com/security/advisory/typo3-core-sa-2026-027"]');
        self::assertSelectorTextContains('#coreAccordionBody .alert-danger', 'known vulnerability, severity critical (CVE-2026-119623). Concerns typo3/cms-install.');
        self::assertSelectorTextNotContains('#coreAccordionBody', 'Fixed long ago');

        $client->request('GET', '/projects/'.$secure->getId());
        self::assertSelectorNotExists('#coreAccordionBody .alert-danger');
    }

    public function testTheCoreSectionNamesTheSupportEnd(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-core-eol@example.test', 'Site Core EOL', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $typo3 = new Site('TYPO3 EOL Site', CmsType::Typo3, 'https://typo3-eol.test', 'hash-typo3-eol');
        $typo3->recordReport('9.5.99', '8.3.0', '10.11.0');
        $craft = new Site('Craft EOL Site', CmsType::Craft, 'https://craft-eol.test', 'hash-craft-eol');
        $craft->recordReport('3.99.1', '8.3.0', '10.11.0');
        $active = new Site('TYPO3 Active Site', CmsType::Typo3, 'https://typo3-active.test', 'hash-typo3-active');
        $active->recordReport('99.4.1', '8.3.0', '10.11.0');
        foreach ([$typo3, $craft, $active] as $site) {
            $entityManager->persist($site);
        }
        $entityManager->persist(new Typo3CoreRelease('9.5.99', new \DateTimeImmutable('2023-01-01'), ReleaseType::Regular, '9.5.99', false, true, new \DateTimeImmutable('2023-09-30')));
        // insecure by a later security release, not by its support end
        $entityManager->persist(new Typo3CoreRelease('99.4.1', new \DateTimeImmutable('2026-01-01'), ReleaseType::Regular, '99.4.2', true, true, new \DateTimeImmutable('2099-04-30')));
        $entityManager->persist(new CraftCoreRelease('3.99.1', '3.99.1', true, null));
        if (null === $entityManager->getRepository(EndOfLifeRelease::class)->findOneBy(['product' => 'craft-cms', 'cycle' => '3'])) {
            $entityManager->persist(new EndOfLifeRelease('craft-cms', '3', true, '3.9.15', 'https://endoflife.date/craft-cms'));
        }
        $entityManager->flush();

        $client->request('GET', '/projects/'.$typo3->getId());
        self::assertSelectorTextContains('#coreAccordionBody .alert-danger', 'TYPO3 9: end of life since Sep 30, 2023, no more public security releases.');

        $client->request('GET', '/projects/'.$craft->getId());
        self::assertSelectorExists('#coreAccordionBody .alert-danger a[href="https://endoflife.date/craft-cms"]');
        self::assertSelectorTextContains('#coreAccordionBody .alert-danger', 'end of life reached, no more public security releases.');

        $client->request('GET', '/projects/'.$active->getId());
        self::assertSelectorNotExists('#coreAccordionBody .alert-danger');
    }

    public function testHidesARejectedReportOnceItIsOld(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-old-reject@example.test', 'Old Reject', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Old Reject Site', CmsType::Typo3, 'https://old-reject.test', 'hash-old-reject');
        $site->recordReport('13.4.0', '8.3.0', '10.11.0');
        $site->recordRejectedReport(['staging.old-reject.test']);
        $entityManager->persist($site);
        $entityManager->flush();
        $entityManager->getConnection()->executeStatement(
            sprintf('UPDATE %s SET last_rejected_report_at = ? WHERE id = ?', $entityManager->getClassMetadata(Site::class)->getTableName()),
            [new \DateTimeImmutable('-3 days')->format('Y-m-d H:i:s'), $site->getId()],
        );
        $entityManager->clear(); // the page must read the aged date, not the cached entity

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.alert-warning');
    }

    public function testLinksTheOrganization(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-org@example.test', 'Site Org', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $organization = new Organization('Example Org');
        $site = new Site('Org Site', CmsType::Typo3, 'https://org-site.test', 'hash-org', organization: $organization);
        $entityManager->persist($organization);
        $entityManager->persist($site);
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/organizations/'.$organization->getId().'"]:contains("Example Org")');
    }

    public function testSaysWhenTheLastReportHadNoDomains(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-nodomains@example.test', 'Site No Domains', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('No Domains Site', CmsType::Typo3, 'https://nodomains.test', 'hash-nodomains');
        $site->recordReport('13.4.0', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist(new SiteReport($site, '13.4.0', '8.3.0', '10.11.0', ['clientVersion' => '1.0.0']));
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'not reported, so not checked against the site URL');
        self::assertSelectorNotExists('.alert-warning');
    }

    public function testWordpressPluginVersionsNeedingANewerWordpressAreMuted(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-show@example.test', 'Site Show', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('WP Compat Site', CmsType::WordPress, 'https://wp-compat.test', 'hash-compat');
        $site->recordReport('6.5.2', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist($package = new SitePackage($site, 'compat-plugin', 'Compat Plugin', '1.0.0', true));
        $entityManager->persist(new PluginVersion('compat-plugin', '1.1.0', null, '6.4'));
        $entityManager->persist(new PluginVersion('compat-plugin', '1.2.0', null, null));
        $entityManager->persist(new PluginVersion('compat-plugin', '2.0.0', null, '6.6'));
        $entityManager->flush();
        static::getContainer()->get(SitePackageEvaluator::class)->evaluate($package);
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.version-number:contains("1.1.0")');
        // unknown "requires": shown, it may well run
        self::assertSelectorExists('.version-number:contains("1.2.0")');
        self::assertSelectorExists('tr.row-newer-core .version-number:contains("2.0.0")');
        self::assertSelectorExists('tr.row-latest .version-number:contains("1.2.0")', 'the latest one that installs');
        self::assertSelectorTextContains('#packagesAccordion .accordion-button', 'Outdated (1.2.0 available)');
        self::assertSelectorTextContains('#packagesAccordion .accordion-button', 'WordPress 6.6 compatible version (2.0.0)');
    }

    /**
     * A theme sharing its slug with a plugin: marked as theme, linked to the themes directory,
     * and the plugin's versions aren't offered as its updates.
     */
    public function testAThemeIsShownApartFromAPluginOfTheSameSlug(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-show-theme@example.test', 'Site Show Theme', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('WP Theme Site', CmsType::WordPress, 'https://wp-theme.test', 'hash-theme');
        $site->recordReport('6.5.2', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist(new SitePackage($site, 'shared-slug', 'Shared Theme', '1.0.0', true, null, PackageType::WordpressTheme));
        $entityManager->persist(new PluginVersion('shared-slug', '9.0.0', null, null));
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#packagesAccordion .accordion-button', 'Theme');
        self::assertSelectorExists('a[href="https://wordpress.org/themes/shared-slug/"]');
        self::assertSelectorNotExists('.version-number:contains("9.0.0")');
    }

    /**
     * The newest extension version for the site's TYPO3 is installed, newer ones need TYPO3 14:
     * not "Outdated" on the project page nor the packages page. Only the project page hints at the
     * TYPO3 14 version: the packages page lists projects on different cores, so the hint lacks its context.
     */
    public function testAnUpdateForANewerCoreIsNotOutdated(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-newer-core@example.test', 'Site Newer Core', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Newer Core Site', CmsType::Typo3, 'https://newer-core.test', 'hash-newer-core');
        $site->recordReport('13.4.20', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist($package = new SitePackage($site, 'newer_core_ext', 'Newer Core Ext', '12.4.0', true));
        foreach ([['12.4.0', '12,13'], ['13.0.0', '14'], ['13.1.0', '14']] as [$version, $majors]) {
            $entityManager->persist(new TerExtensionVersion(
                extensionKey: 'newer_core_ext',
                version: $version,
                title: 'Newer Core Ext',
                insecure: false,
                description: null,
                uploadComment: null,
                state: 'stable',
                typo3Versions: $majors,
                uploadDate: null,
            ));
        }
        $entityManager->flush();
        static::getContainer()->get(SitePackageTerEvaluator::class)->evaluateAll([$package]);
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'TYPO3 14 compatible version (13.1.0)');
        self::assertSelectorTextNotContains('body', 'Outdated');

        $client->request('GET', '/packages?q=newer_core_ext');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Up to date');
        self::assertSelectorTextNotContains('body', 'compatible version');

        // the project list counts the same: no compatible update
        $client->request('GET', '/?q=Newer+Core+Site');
        self::assertSelectorExists('#projects-results .badge-count.text-bg-success');
    }

    public function testTheDetailsListPackagistVersionsTheTerLacks(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-packagist@example.test', 'Site Packagist', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Packagist Site', CmsType::Typo3, 'https://packagist-site.test', 'hash-packagist-site');
        $site->recordReport('13.4.20', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist($package = new SitePackage($site, 'packagist_ext', 'Packagist Ext', '2.0.0', true, 'vendor/packagist-ext'));
        $entityManager->persist(new TerExtensionVersion('packagist_ext', '2.0.0', 'Packagist Ext', false, null, null, 'stable', '13', null));
        $entityManager->persist(new PackagistVersion('vendor/packagist-ext', '2.1.0', null, [13]));
        $entityManager->persist(new PackagistVersion('vendor/packagist-ext', '3.0.0', null, [14]));
        $entityManager->flush();
        static::getContainer()->get(SitePackageTerEvaluator::class)->evaluateAll([$package]);
        $entityManager->flush();

        $crawler = $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        $details = $crawler->filter('#packagesAccordion .accordion-collapse')->text();
        self::assertStringContainsString('2.1.0', $details, 'only on Packagist, for the site\'s TYPO3');
        self::assertSelectorExists('#packagesAccordion tr.row-newer-core .version-number:contains("3.0.0")', 'needs TYPO3 14, muted');
        self::assertSelectorTextContains('#packagesAccordion .accordion-collapse tbody .badge', 'Packagist');
        self::assertSelectorExists('.package-links a[href="https://packagist.org/packages/vendor/packagist-ext"]');
        self::assertSelectorExists('#packagesAccordion [title="Outdated (2.1.0 available)"]');
    }

    /**
     * b13/http2 3.0.0 on TYPO3 13: the newer versions all need TYPO3 14.
     */
    public function testNewerVersionsForANewerCoreOnlyAreListedBelowAHint(): void
    {
        $client = static::createClient([], ['HTTPS' => 'on']);
        $client->loginUser($this->createUser('site-core-hint@example.test', 'Site Core Hint', 'password'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('Core Hint Site', CmsType::Typo3, 'https://core-hint.test', 'hash-core-hint');
        $site->recordReport('13.4.20', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist($package = new SitePackage($site, 'http2', 'HTTP/2', '3.0.0', true, 'b13/http2'));
        $entityManager->persist(new PackagistVersion('b13/http2', '3.0.0', null, [12, 13]));
        $entityManager->persist(new PackagistVersion('b13/http2', '4.1.0', null, [14]));
        $entityManager->flush();
        static::getContainer()->get(SitePackageTerEvaluator::class)->evaluateAll([$package]);
        $entityManager->flush();

        $client->request('GET', '/projects/'.$site->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#packagesAccordion .alert-info', 'No newer version known for TYPO3 13.4.20, only for newer cores.');
        self::assertSelectorExists('#packagesAccordion tr.row-newer-core .version-number:contains("4.1.0")');
        self::assertSelectorNotExists('#packagesAccordion tr.row-latest', 'nothing installs on TYPO3 13');
        self::assertSelectorTextNotContains('#packagesAccordion .accordion-body', 'No newer versions known');
    }
}
