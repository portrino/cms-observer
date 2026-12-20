<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\CmsType;
use App\Entity\PackageType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\CoreRelease;
use App\Entity\Typo3\ReleaseType;
use App\Entity\Typo3\TerExtensionVersion;
use App\Entity\UpgradeCalculation;
use App\Entity\Wordpress\CoreRelease as WordpressCoreRelease;
use App\Entity\Wordpress\PluginInfo;
use App\Entity\Wordpress\ThemeInfo;
use App\Tests\Functional\CreatesUserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class UpgradeCheckTest extends WebTestCase
{
    use CreatesUserTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTPS' => 'on']);
        $this->client->loginUser($this->createUser('upgrade-check@example.test', 'Upgrade Check', 'password'));
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testShowsThePackagesForEveryNewerMajorSideBySide(): void
    {
        $site = $this->site(CmsType::Typo3);
        foreach (['12.4.0', '13.4.0', '14.0.0'] as $version) {
            $this->entityManager->persist($release = new CoreRelease(
                version: $version, releaseDate: new \DateTimeImmutable('2025-11-25'), type: ReleaseType::Regular, latestVersion: $version,
                isActive: true, insecure: false, maintainedUntil: new \DateTimeImmutable('2029-06-30'),
            ));
            $release->setRequirements([
                // the installed 8.3.14 is too new for TYPO3 13 and too old for 14 here
                'php' => '14.0.0' === $version ? ['min' => '8.4.0', 'max' => null] : ['min' => '8.1.0', 'max' => '8.2.99'],
                // the installed 11.4 is newer than the outdated maximum
                'mariadb' => ['min' => '10.4.3', 'max' => '10.99.99'],
            ]);
        }
        $this->entityManager->persist(new SitePackage($site, 'check_custom', 'Custom', '1.0.0', true));
        $this->entityManager->persist(new SitePackage($site, 'check_news', 'News', '11.0.0', true));
        $this->entityManager->persist(new SitePackage($site, 'check_container', 'Container', '3.1.0', true));
        foreach ([
            ['check_news', '11.0.0', '12'], ['check_news', '12.0.0', '12, 13'], ['check_news', '12.1.0', '12, 13'],
            ['check_container', '2.0.0', '12'], ['check_container', '3.0.0', '12, 13'], ['check_container', '3.1.0', '12, 13'], ['check_container', '3.2.0', '12, 13'],
        ] as [$key, $version, $majors]) {
            $this->entityManager->persist(new TerExtensionVersion(
                extensionKey: $key, version: $version, title: $key, insecure: false, description: null,
                uploadComment: null, state: 'stable', typo3Versions: $majors, uploadDate: null,
            ));
        }
        // the one from an earlier core doesn't count, of the others the newest
        $this->entityManager->persist(new UpgradeCalculation($site, 11, 14));
        $this->entityManager->persist(new UpgradeCalculation($site, 12, 13));
        $this->entityManager->persist($latest = new UpgradeCalculation($site, 12, 13));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId());
        $crawler = $this->client->click($crawler->selectLink('Upgrade check')->link());

        self::assertResponseIsSuccessful();
        $texts = static fn (string $selector): array => $crawler->filter($selector)->each(static fn (Crawler $cell): string => $cell->text());
        self::assertSame(['Package', 'Installed', 'TYPO3 13', 'TYPO3 14'], $texts('#upgradeCheck th'));
        self::assertSame([
            'check_container', '3.1.0', 'Compatible ≥ 3.0.0', 'Show-stopper',
            'check_custom', '1.0.0', 'Check manually', 'Check manually',
            'check_news', '11.0.0', 'Update before core ≥ 12.0.0', 'Show-stopper',
        ], $texts('#upgradeCheck td'));
        self::assertSame([
            'TYPO3 12.4.0 → 13 2 of 3 packages ready PHP: Too new 1 to check manually Open calculation',
            'TYPO3 12.4.0 → 14 0 of 3 packages ready PHP: Update needed 2 show-stoppers 1 to check manually Start calculation',
        ], $texts('#upgradeCheckSummary li'));
        self::assertSame([
            'PHP', '8.3.14', 'Too new 8.1 – 8.2', 'Update needed ≥ 8.4',
            'MariaDB', '11.4.14', 'Compatible ≥ 10.4.3', 'Compatible ≥ 10.4.3',
        ], $texts('#upgradeCheckServer td'));
        self::assertSelectorExists('#upgradeCheckSummary a[href="/calculations/'.$latest->getId().'"]');
        self::assertSelectorExists('#upgradeCheckSummary a[href="/projects/'.$site->getId().'/calculations/new?target=14"]');
    }

    public function testComparesAWordpressProjectWithTheLatestVersion(): void
    {
        $site = $this->site(CmsType::WordPress);
        $this->entityManager->persist(new WordpressCoreRelease('12.4.0', '12.6.1', false, null));
        $this->entityManager->persist($latest = new WordpressCoreRelease('12.6.1', '12.6.1', false, null));
        $latest->setRequirements(['php' => ['min' => '8.4', 'max' => null], 'mariadb' => ['min' => '5.5.5', 'max' => null]]);
        foreach ([
            // installed, newest, tested up to
            ['check-a', 'Compatible', '2.0', '2.0', '12.6'],
            ['check-b', 'Outdated', '1.0', '2.0', '12.6.1'],
            ['check-c', 'Neglected', '1.0', '2.0', '12.5.9'],
            ['check-d', 'Premium', '1.0', null, null],
            ['check-e', 'Silent', '1.0', '1.0', null],
        ] as [$slug, $title, $installed, $newest, $tested]) {
            $this->entityManager->persist(new SitePackage($site, $slug, $title, $installed, true, null, PackageType::WordpressPlugin));
            if (null !== $newest) {
                $this->entityManager->persist(new PluginInfo($slug, $newest, null, $tested, null, null));
            }
        }
        foreach (['check-old' => '1.1', 'check-new' => '1.0'] as $slug => $newest) {
            $this->entityManager->persist(new SitePackage($site, $slug, 'Theme '.$slug, '1.0', true, null, PackageType::WordpressTheme));
            $this->entityManager->persist(new ThemeInfo($slug, $newest, null));
        }
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId());
        $crawler = $this->client->click($crawler->selectLink('Upgrade check')->link());

        self::assertResponseIsSuccessful();
        $texts = static fn (string $selector): array => $crawler->filter($selector)->each(static fn (Crawler $cell): string => $cell->text());
        self::assertSame(['Package', 'Installed', 'WordPress 12.6.1'], $texts('#upgradeCheck th'));
        self::assertSame([
            'Compatible', '2.0', 'Compatible',
            'Neglected', '1.0', 'Not tested up to 12.5.9',
            'Outdated', '1.0', 'Update recommended → 2.0',
            'Premium', '1.0', 'Check manually',
            'Silent', '1.0', 'Check manually',
            'Theme check-new', '1.0', 'Check manually',
            'Theme check-old', '1.0', 'Update recommended → 1.1',
        ], $texts('#upgradeCheck td'));
        self::assertSelectorTextContains('#upgradeCheckSummary', 'WordPress 12.4.0 → 12.6.1 3 of 7 packages ready PHP: Update needed 1 not tested 3 to check manually');
        self::assertSame(['PHP', '8.3.14', 'Update needed ≥ 8.4', 'MariaDB', '11.4.14', 'Compatible ≥ 5.5.5'], $texts('#upgradeCheckServer td'));
    }

    public function testIsNotOfferedForCraft(): void
    {
        $site = $this->site(CmsType::Craft);
        $this->entityManager->flush();

        $this->client->request('GET', '/projects/'.$site->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href$="/upgrade-check"]');

        $this->client->request('GET', '/projects/'.$site->getId().'/upgrade-check');
        self::assertResponseStatusCodeSame(404);
    }

    private function site(CmsType $type): Site
    {
        $site = new Site('Check Project', $type, 'https://check.test', 'hash-check');
        $site->recordReport('12.4.0', '8.3.14', '11.4.14-MariaDB');
        $this->entityManager->persist($site);

        return $site;
    }
}
