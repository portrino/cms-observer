<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Typo3;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\TerExtensionMeta;
use App\Repository\SitePackageRepository;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Repository\Typo3\TerExtensionMetaRepository;
use App\Repository\Typo3\TerExtensionVersionRepository;
use App\Service\Typo3\ExtensionVersionSynchronizer;
use App\Service\Typo3\TerExtensionApiClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ExtensionVersionSynchronizerTest extends TestCase
{
    private const string NOW = '2026-12-14 12:00:00';

    /** @var list<string> */
    private array $processedKeys = [];

    // Regression: sync() used to array_slice() the first 20 keys every run,
    // so anything beyond that cutoff could never be reached.
    public function testNeverSyncedKeysArePrioritizedOverAlreadyKnownOnes(): void
    {
        $alreadySyncedKeys = array_map(static fn (int $i): string => sprintf('known_%02d', $i), range(1, 20));
        $neverSyncedKeys = array_map(static fn (int $i): string => sprintf('new_%02d', $i), range(1, 5));

        $synced = $this->synchronizer([...$alreadySyncedKeys, ...$neverSyncedKeys], self::fetched($alreadySyncedKeys, '-7 hours'))->sync();

        self::assertSame(20, $synced['synced']);
        foreach ($neverSyncedKeys as $key) {
            self::assertContains($key, $this->processedKeys, sprintf('Never-synced key "%s" should have been processed this run.', $key));
        }
    }

    // Regression: keys unknown to the TER left no trace, so 20 of them came first every run
    // and no other extension was ever synced again.
    public function testKeysUnknownToTheTerAreRememberedAsLookedUp(): void
    {
        $gone = new TerExtensionMeta('gone_ext', 'https://packagist.org/packages/vendor/gone', null, null);
        $fetchedAt = $gone->getFetchedAt();
        $metaRepository = self::createStub(TerExtensionMetaRepository::class);
        $metaRepository->method('findFetchedAtByExtensionKey')->willReturn(['gone_ext' => new \DateTimeImmutable('2026-01-01')]);
        $metaRepository->method('findOneByExtensionKey')->willReturnCallback(static fn (string $key): ?TerExtensionMeta => 'gone_ext' === $key ? $gone : null);
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getExtensionMeta')->willReturn(null);
        $persisted = [];
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        new ExtensionVersionSynchronizer($apiClient, self::packages(['local_ext', 'gone_ext']), self::createStub(TerExtensionVersionRepository::class), $metaRepository, self::advisories([]), $entityManager, new MockClock('2099-01-01'))->sync();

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

        new ExtensionVersionSynchronizer($this->apiClient(), $sitePackageRepository, self::createStub(TerExtensionVersionRepository::class), self::metas([]), self::advisories([]), self::createStub(EntityManagerInterface::class), new MockClock(self::NOW))->sync();

        self::assertSame(['news'], $this->processedKeys);
    }

    // Regression: known keys were refreshed in package order, so the same 20
    // came first every run and the rest never got new TER releases.
    public function testKnownKeysAreRefreshedLeastRecentlyFetchedFirst(): void
    {
        $keys = array_map(static fn (int $i): string => sprintf('known_%02d', $i), range(1, 25));
        $leastRecentlyFetchedFirst = [...array_slice($keys, 20), ...array_slice($keys, 0, 20)];

        $this->synchronizer($keys, self::fetched($leastRecentlyFetchedFirst, '-7 hours'))->sync();

        self::assertSame(array_slice($leastRecentlyFetchedFirst, 0, 20), $this->processedKeys);
    }

    // Regression: every run refreshed keys fetched minutes ago, up to 160 requests an hour against
    // a TER limit of about 100.
    public function testAKeyIsSyncedAgainOnlyAfterSixHours(): void
    {
        $fetchedAt = self::fetched(['fresh'], '-5 hours') + self::fetched(['stale'], '-7 hours');

        $this->synchronizer(['fresh', 'stale'], $fetchedAt)->sync();

        self::assertSame(['stale'], $this->processedKeys);
    }

    public function testAKeyWithANewAdvisoryComesFirstAlsoWhenFresh(): void
    {
        $fetchedAt = self::fetched(['stale'], '-7 hours') + self::fetched(['fresh', 'old_advisory'], '-1 hour');
        $advisories = ['fresh' => new \DateTimeImmutable(self::NOW.' -10 minutes'), 'old_advisory' => new \DateTimeImmutable(self::NOW.' -2 hours')];

        $this->synchronizer(['stale', 'fresh', 'old_advisory'], $fetchedAt, $advisories)->sync();

        self::assertSame(['fresh', 'stale'], $this->processedKeys);
    }

    public function testTheLinksAreFetchedOnlyEverySevenDays(): void
    {
        $meta = new TerExtensionMeta('news', 'https://packagist.org/packages/georgringer/news', null, null);
        $metaRepository = self::metas(['news' => new \DateTimeImmutable('-7 hours')]);
        $metaRepository->method('findOneByExtensionKey')->willReturn($meta);
        $apiClient = $this->apiClient();
        $apiClient->method('getExtensionMeta')->willThrowException(new \LogicException('links are fresh'));
        $fetchedAt = $meta->getFetchedAt();

        self::assertSame(1, new ExtensionVersionSynchronizer($apiClient, self::packages(['news']), self::createStub(TerExtensionVersionRepository::class), $metaRepository, self::advisories([]), self::createStub(EntityManagerInterface::class), new MockClock('+1 day'))->sync()['synced']);
        self::assertGreaterThanOrEqual($fetchedAt, $meta->getFetchedAt());
    }

    public function testARunTheTerDeclinesKeepsWhatItGot(): void
    {
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willReturnCallback(function (string $key): array {
            if ('second' === $key) {
                throw self::tooManyRequests();
            }
            $this->processedKeys[] = $key;

            return [];
        });
        $flushed = false;
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willReturnCallback(static function () use (&$flushed): void {
            $flushed = true;
        });

        $synced = new ExtensionVersionSynchronizer($apiClient, self::packages(['first', 'second', 'third']), self::createStub(TerExtensionVersionRepository::class), self::metas([]), self::advisories([]), $entityManager, new MockClock(self::NOW))->sync();

        self::assertSame(['synced' => 1, 'unreadable' => []], $synced);
        self::assertSame(['first'], $this->processedKeys);
        self::assertTrue($flushed);
    }

    public function testAnExtensionWithUnreadableVersionsDoesNotHoldBackTheOthers(): void
    {
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willReturnCallback(static fn (string $key): array => 'odd' === $key ? throw new \UnexpectedValueException() : []);

        $result = new ExtensionVersionSynchronizer($apiClient, self::packages(['odd', 'news']), self::createStub(TerExtensionVersionRepository::class), self::metas([]), self::advisories([]), self::createStub(EntityManagerInterface::class), new MockClock(self::NOW))->sync();

        self::assertSame(['synced' => 1, 'unreadable' => ['odd']], $result);
    }

    public function testARunTheTerDeclinesRightAwayFails(): void
    {
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willThrowException(self::tooManyRequests());

        $this->expectException(ClientException::class);

        new ExtensionVersionSynchronizer($apiClient, self::packages(['first']), self::createStub(TerExtensionVersionRepository::class), self::metas([]), self::advisories([]), self::createStub(EntityManagerInterface::class), new MockClock(self::NOW))->sync();
    }

    /**
     * @param list<string>                      $keys
     * @param array<string, \DateTimeImmutable> $fetchedAt
     * @param array<string, \DateTimeImmutable> $advisories
     */
    private function synchronizer(array $keys, array $fetchedAt, array $advisories = []): ExtensionVersionSynchronizer
    {
        return new ExtensionVersionSynchronizer($this->apiClient(), self::packages($keys), self::createStub(TerExtensionVersionRepository::class), self::metas($fetchedAt), self::advisories($advisories), self::createStub(EntityManagerInterface::class), new MockClock(self::NOW));
    }

    private function apiClient(): TerExtensionApiClient&\PHPUnit\Framework\MockObject\Stub
    {
        $apiClient = self::createStub(TerExtensionApiClient::class);
        $apiClient->method('getVersionHistory')->willReturnCallback(function (string $key): array {
            $this->processedKeys[] = $key;

            return [];
        });

        return $apiClient;
    }

    /**
     * @param list<string> $keys
     */
    private static function packages(array $keys): SitePackageRepository
    {
        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');
        $repository = self::createStub(SitePackageRepository::class);
        $repository->method('findByPackageType')->willReturn(array_map(static fn (string $key): SitePackage => new SitePackage($site, $key, $key, '1.0.0', true), $keys));

        return $repository;
    }

    /**
     * @param array<string, \DateTimeImmutable> $fetchedAt
     */
    private static function metas(array $fetchedAt): TerExtensionMetaRepository&\PHPUnit\Framework\MockObject\Stub
    {
        $repository = self::createStub(TerExtensionMetaRepository::class);
        $repository->method('findFetchedAtByExtensionKey')->willReturn($fetchedAt);

        return $repository;
    }

    /**
     * @param array<string, \DateTimeImmutable> $latest
     */
    private static function advisories(array $latest): ExtensionAdvisoryRepository
    {
        $repository = self::createStub(ExtensionAdvisoryRepository::class);
        $repository->method('findLatestByExtensionKey')->willReturn($latest);

        return $repository;
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, \DateTimeImmutable>
     */
    private static function fetched(array $keys, string $ago): array
    {
        return array_fill_keys($keys, new \DateTimeImmutable(self::NOW.' '.$ago));
    }

    private static function tooManyRequests(): ClientException
    {
        $response = new MockHttpClient(new MockResponse('', ['http_code' => 429]))->request('GET', 'https://extensions.typo3.org/api/v1/extension/second/versions');

        return new ClientException($response);
    }
}
