<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service\Typo3;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\ExtensionAdvisory;
use App\Entity\Typo3\TerExtensionMeta;
use App\Repository\SitePackageRepository;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Repository\Typo3\TerExtensionMetaRepository;
use App\Repository\Typo3\TerExtensionVersionRepository;
use App\Service\Typo3\ExtensionVersionSynchronizer;
use App\Service\Typo3\TerExtensionApiClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;

class ExtensionVersionSynchronizerTest extends KernelTestCase
{
    public function testAnAdvisoryStoredAfterTheLastSyncBringsAFreshKeyBack(): void
    {
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $site = new Site('TER', CmsType::Typo3, 'https://ter.test', 'hash-ter-sync');
        $entityManager->persist($site);
        foreach (['advised_ext', 'quiet_ext'] as $key) {
            $entityManager->persist(new SitePackage($site, $key, $key, '1.0.0', true));
            $entityManager->persist(new TerExtensionMeta($key, null, null, null));
        }
        $entityManager->flush();
        // synced an hour ago, so neither is due by the six hours
        $entityManager->getConnection()->executeStatement("UPDATE typo3_ter_extension_meta SET fetched_at = fetched_at - INTERVAL 1 HOUR WHERE extension_key IN ('advised_ext', 'quiet_ext')");
        $entityManager->persist(new ExtensionAdvisory('TYPO3-EXT-SA-2099-001', 'advised_ext', 'XSS in advised_ext', 'https://typo3.org/security/advisory/typo3-ext-sa-2099-001', new \DateTimeImmutable(), '<1.0.1', 'high', null));
        $entityManager->flush();
        $entityManager->clear();

        $processedKeys = [];
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willReturnCallback(static function (string $key) use (&$processedKeys): array {
            $processedKeys[] = $key;

            return [];
        });

        $synchronizer = new ExtensionVersionSynchronizer(
            $apiClient,
            $container->get(SitePackageRepository::class),
            $container->get(TerExtensionVersionRepository::class),
            $container->get(TerExtensionMetaRepository::class),
            $container->get(ExtensionAdvisoryRepository::class),
            $entityManager,
            new NativeClock(),
        );
        $synchronizer->sync();
        self::assertSame(['advised_ext'], $processedKeys);

        // its sync is newer than the advisory now
        self::assertSame(0, $synchronizer->sync()['synced']);
    }
}
