<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Typo3;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\TerExtensionMeta;
use App\Repository\SitePackageRepository;
use App\Repository\Typo3\TerExtensionMetaRepository;
use App\Repository\Typo3\TerExtensionVersionRepository;
use App\Service\Typo3\ExtensionVersionSynchronizer;
use App\Service\Typo3\TerExtensionApiClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class ExtensionVersionSynchronizerTest extends TestCase
{
    // Regression: sync() used to array_slice() the first 20 keys every run,
    // so anything beyond that cutoff could never be reached.
    public function testNeverSyncedKeysArePrioritizedOverAlreadyKnownOnes(): void
    {
        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');

        $alreadySyncedKeys = array_map(static fn (int $i): string => sprintf('known_%02d', $i), range(1, 20));
        $neverSyncedKeys = array_map(static fn (int $i): string => sprintf('new_%02d', $i), range(1, 5));

        $packages = array_map(
            static fn (string $key): SitePackage => new SitePackage($site, $key, $key, '1.0.0', true),
            [...$alreadySyncedKeys, ...$neverSyncedKeys],
        );

        $sitePackageRepository = self::createStub(SitePackageRepository::class);
        $sitePackageRepository->method('findByPackageType')->willReturn($packages);

        $metaRepository = self::createStub(TerExtensionMetaRepository::class);
        $metaRepository->method('findAllExtensionKeys')->willReturn($alreadySyncedKeys);
        $metaRepository->method('findOneByExtensionKey')->willReturn(null);

        $versionRepository = self::createStub(TerExtensionVersionRepository::class);
        $versionRepository->method('findOneByExtensionKeyAndVersion')->willReturn(null);

        $processedKeys = [];
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willReturnCallback(static function (string $key) use (&$processedKeys): array {
            $processedKeys[] = $key;

            return [];
        });
        $apiClient->method('getExtensionMeta')->willReturn(null);

        $synchronizer = new ExtensionVersionSynchronizer(
            $apiClient,
            $sitePackageRepository,
            $versionRepository,
            $metaRepository,
            self::createStub(EntityManagerInterface::class),
        );

        $synced = $synchronizer->sync();

        self::assertSame(20, $synced);
        foreach ($neverSyncedKeys as $key) {
            self::assertContains($key, $processedKeys, sprintf('Never-synced key "%s" should have been processed this run.', $key));
        }
    }

    // Regression: keys unknown to the TER left no trace, so 20 of them came first every run
    // and no other extension was ever synced again.
    public function testKeysUnknownToTheTerAreRememberedAsLookedUp(): void
    {
        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');
        $sitePackageRepository = self::createStub(SitePackageRepository::class);
        $sitePackageRepository->method('findByPackageType')->willReturn([
            new SitePackage($site, 'local_ext', 'Local', '1.0.0', true),
            new SitePackage($site, 'gone_ext', 'Gone', '1.0.0', true),
        ]);
        $gone = new TerExtensionMeta('gone_ext', 'https://packagist.org/packages/vendor/gone', null, null);
        $fetchedAt = $gone->getFetchedAt();
        $metaRepository = self::createStub(TerExtensionMetaRepository::class);
        $metaRepository->method('findAllExtensionKeys')->willReturn(['gone_ext']);
        $metaRepository->method('findOneByExtensionKey')->willReturnCallback(static fn (string $key): ?TerExtensionMeta => 'gone_ext' === $key ? $gone : null);
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getExtensionMeta')->willReturn(null);
        $persisted = [];
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        new ExtensionVersionSynchronizer($apiClient, $sitePackageRepository, self::createStub(TerExtensionVersionRepository::class), $metaRepository, $entityManager)->sync();

        self::assertCount(1, $persisted);
        self::assertInstanceOf(TerExtensionMeta::class, $persisted[0]);
        self::assertSame('local_ext', $persisted[0]->getExtensionKey());
        self::assertGreaterThan($fetchedAt, $gone->getFetchedAt(), 'queues up behind the others again');
        self::assertSame('https://packagist.org/packages/vendor/gone', $gone->getPackagistUrl());
    }

    public function testBranchesAreNotLookedUp(): void
    {
        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');
        $sitePackageRepository = self::createStub(SitePackageRepository::class);
        $sitePackageRepository->method('findByPackageType')->willReturn([
            new SitePackage($site, 'local_ext', 'Local', 'dev-main', true),
            new SitePackage($site, 'local_alias', 'Local', '1.0.x-dev', true),
            new SitePackage($site, 'news', 'News', 'dev-main', true),
            new SitePackage($site, 'news', 'News', '12.3.1', true), // a release on another site
        ]);

        $processedKeys = [];
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willReturnCallback(static function (string $key) use (&$processedKeys): array {
            $processedKeys[] = $key;

            return [];
        });

        new ExtensionVersionSynchronizer(
            $apiClient,
            $sitePackageRepository,
            self::createStub(TerExtensionVersionRepository::class),
            self::createStub(TerExtensionMetaRepository::class),
            self::createStub(EntityManagerInterface::class),
        )->sync();

        self::assertSame(['news'], $processedKeys);
    }

    // Regression: known keys were refreshed in package order, so the same 20
    // came first every run and the rest never got new TER releases.
    public function testKnownKeysAreRefreshedLeastRecentlyFetchedFirst(): void
    {
        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');
        $keys = array_map(static fn (int $i): string => sprintf('known_%02d', $i), range(1, 25));
        $leastRecentlyFetchedFirst = [...array_slice($keys, 20), ...array_slice($keys, 0, 20)];

        $sitePackageRepository = self::createStub(SitePackageRepository::class);
        $sitePackageRepository->method('findByPackageType')->willReturn(array_map(
            static fn (string $key): SitePackage => new SitePackage($site, $key, $key, '1.0.0', true),
            $keys,
        ));
        $metaRepository = self::createStub(TerExtensionMetaRepository::class);
        $metaRepository->method('findAllExtensionKeys')->willReturn($leastRecentlyFetchedFirst);

        $processedKeys = [];
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willReturnCallback(static function (string $key) use (&$processedKeys): array {
            $processedKeys[] = $key;

            return [];
        });

        new ExtensionVersionSynchronizer(
            $apiClient,
            $sitePackageRepository,
            self::createStub(TerExtensionVersionRepository::class),
            $metaRepository,
            self::createStub(EntityManagerInterface::class),
        )->sync();

        self::assertSame(array_slice($leastRecentlyFetchedFirst, 0, 20), $processedKeys);
    }
}
