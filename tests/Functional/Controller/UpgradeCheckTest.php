<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\CoreRelease;
use App\Entity\Typo3\ReleaseType;
use App\Entity\Typo3\TerExtensionVersion;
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
            $this->entityManager->persist(new CoreRelease(
                version: $version, releaseDate: new \DateTimeImmutable('2025-11-25'), type: ReleaseType::Regular, latestVersion: $version,
                isActive: true, insecure: false, maintainedUntil: new \DateTimeImmutable('2029-06-30'),
            ));
        }
        $this->entityManager->persist(new SitePackage($site, 'check_custom', 'Custom', '1.0.0', true));
        $this->entityManager->persist(new SitePackage($site, 'check_news', 'News', '11.0.0', true));
        foreach (['11.0.0' => '12', '12.0.0' => '12, 13'] as $version => $majors) {
            $this->entityManager->persist(new TerExtensionVersion(
                extensionKey: 'check_news', version: $version, title: 'News', insecure: false, description: null,
                uploadComment: null, state: 'stable', typo3Versions: $majors, uploadDate: null,
            ));
        }
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId());
        $crawler = $this->client->click($crawler->selectLink('Upgrade check')->link());

        self::assertResponseIsSuccessful();
        $texts = static fn (string $selector): array => $crawler->filter($selector)->each(static fn (Crawler $cell): string => $cell->text());
        self::assertSame(['Package', 'Installed', 'TYPO3 13', 'TYPO3 14'], $texts('#upgradeCheck th'));
        self::assertSame([
            'check_custom', '1.0.0', 'Check manually', 'Check manually',
            'check_news', '11.0.0', 'Update before core 12.0.0', 'Show-stopper',
        ], $texts('#upgradeCheck td'));
        self::assertSame([
            'TYPO3 13 1 of 2 packages ready 1 to check manually Start calculation',
            'TYPO3 14 0 of 2 packages ready 1 show-stopper 1 to check manually Start calculation',
        ], $texts('#upgradeCheckSummary .card'));
        self::assertSelectorExists('#upgradeCheckSummary a[href="/projects/'.$site->getId().'/calculations/new?target=14"]');
    }

    public function testIsOnlyOfferedForTypo3(): void
    {
        $site = $this->site(CmsType::WordPress);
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
        $site->recordReport('12.4.0', '8.3.14', '10.11.19-MariaDB');
        $this->entityManager->persist($site);

        return $site;
    }
}
