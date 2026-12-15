<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service\Typo3;

use App\Entity\Typo3\CoreAdvisory;
use App\Entity\Typo3\CoreRelease;
use App\Entity\Typo3\ReleaseType;
use App\Repository\Typo3\CoreAdvisoryRepository;
use App\Repository\Typo3\CoreReleaseRepository;
use App\Service\PackagistApiClient;
use App\Service\SourceEntries;
use App\Service\Typo3\CoreAdvisorySynchronizer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class CoreAdvisorySynchronizerTest extends KernelTestCase
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $advisories = [];

    /** @var list<string> */
    private array $requestedPackages = [];

    public function testMergesAnAdvisoryListedUnderSeveralPackagesAndDropsWithdrawnOnes(): void
    {
        $synchronizer = $this->synchronizer();
        $this->advisories = [
            'typo3/cms-core' => [
                self::advisory('PKSA-1', 'TYPO3-CORE-SA-2026-027: Missing Authentication in Installer', 'https://news.typo3.com/security/advisory/typo3-core-sa-2026-027', '>=14.0.0,<14.3.12', 'CVE-2026-119623', 'high'),
                self::advisory('PKSA-2', 'Information Disclosure in Form Framework', 'https://github.com/advisories/GHSA-form', '>=13.0.0,<13.4.40', null, 'medium'),
            ],
            'typo3/cms-install' => [
                // the GitHub copy of the same bulletin, rated higher, with a range of another major, without the bulletin id
                self::advisory('PKSA-3', 'TYPO3 Installer misses authentication', 'https://github.com/advisories/GHSA-install', '>=12.0.0,<12.4.52', 'CVE-2026-119623', 'critical'),
            ],
            'typo3/cms' => [
                // the FriendsOfPHP copy: only the bulletin id in its link, no CVE
                self::advisory('PKSA-4', 'Missing Authentication in Installer', 'https://typo3.org/security/advisory/typo3-core-sa-2026-027', '>=11.0.0,<11.5.49', null, 'high'),
            ],
        ];

        self::assertSame(2, $synchronizer->sync());
        self::assertContains('typo3/cms', $this->requestedPackages);
        self::assertContains('typo3/cms-install', $this->requestedPackages);
        self::assertNotContains('typo3/fluid', $this->requestedPackages, 'not part of the core');

        $merged = static::getContainer()->get(CoreAdvisoryRepository::class)->findOneBy(['advisoryKey' => 'TYPO3-CORE-SA-2026-027']);
        self::assertInstanceOf(CoreAdvisory::class, $merged);
        self::assertSame('TYPO3-CORE-SA-2026-027: Missing Authentication in Installer', $merged->getTitle());
        self::assertSame('https://news.typo3.com/security/advisory/typo3-core-sa-2026-027', $merged->getLink());
        self::assertSame('critical', $merged->getSeverity());
        self::assertSame('CVE-2026-119623', $merged->getCve());
        self::assertSame('>=14.0.0,<14.3.12|>=12.0.0,<12.4.52|>=11.0.0,<11.5.49', $merged->getAffectedVersions());
        self::assertSame(['typo3/cms', 'typo3/cms-core', 'typo3/cms-install'], $merged->getPackageNames());

        $this->advisories = ['typo3/cms-core' => [self::advisory('PKSA-1', 'TYPO3-CORE-SA-2026-027: Missing Authentication in Installer', 'https://news.typo3.com/security/advisory/typo3-core-sa-2026-027', '>=14.0.0,<14.3.12', 'CVE-2026-119623', 'high')]];
        $synchronizer->sync();

        $keys = array_map(static fn (CoreAdvisory $advisory): string => $advisory->getAdvisoryKey(), static::getContainer()->get(CoreAdvisoryRepository::class)->findAll());
        self::assertSame(['TYPO3-CORE-SA-2026-027'], $keys);
    }

    public function testAnAdvisoryListedUnderItsBulletinLaterKeepsWhenItWasFirstStored(): void
    {
        $synchronizer = $this->synchronizer();
        $this->advisories = ['typo3/cms-install' => [self::advisory('PKSA-3', 'TYPO3 Installer misses authentication', 'https://github.com/advisories/GHSA-install', '>=12.0.0,<12.4.52', 'CVE-2026-119623', 'critical')]];
        $synchronizer->sync();
        $repository = static::getContainer()->get(CoreAdvisoryRepository::class);
        $first = $repository->findOneBy(['advisoryKey' => 'CVE-2026-119623']);
        self::assertInstanceOf(CoreAdvisory::class, $first);
        $createdAt = $first->getCreatedAt();

        // a copy naming the bulletin next to the CVE turns up
        $this->advisories['typo3/cms-core'] = [self::advisory('PKSA-1', 'TYPO3-CORE-SA-2026-027: Missing Authentication in Installer', 'https://news.typo3.com/security/advisory/typo3-core-sa-2026-027', '>=14.0.0,<14.3.12', 'CVE-2026-119623', 'high')];
        $synchronizer->sync();

        self::assertSame([$first], $repository->findAll(), 'the same advisory, not a new one');
        self::assertSame('TYPO3-CORE-SA-2026-027', $first->getAdvisoryKey());
        self::assertEquals($createdAt, $first->getCreatedAt(), 'so its sites are not mailed again');
    }

    public function testAReleaseAnAdvisoryAffectsIsInsecure(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        // a sprint release: no security release of get.typo3.org flags it, as those only flag their own line
        $entityManager->persist($sprint = new CoreRelease('98.2.0', new \DateTimeImmutable('2026-06-01'), ReleaseType::Regular, '98.2.0', true, false, new \DateTimeImmutable('2099-01-01')));
        $entityManager->persist($fixed = new CoreRelease('98.4.2', new \DateTimeImmutable('2026-11-17'), ReleaseType::Security, '98.4.2', true, false, new \DateTimeImmutable('2099-01-01')));
        $entityManager->flush();
        $synchronizer = $this->synchronizer();

        $this->advisories = ['typo3/cms-core' => [self::advisory('PKSA-5', 'TYPO3-CORE-SA-2098-001: Open Redirection', 'https://news.typo3.com/security/advisory/typo3-core-sa-2098-001', '>=98.0.0,<98.4.2', 'CVE-2098-1', 'medium')]];
        $synchronizer->sync();

        self::assertTrue($sprint->isInsecure());
        self::assertFalse($fixed->isInsecure());

        // withdrawn: get.typo3.org alone decides again; the core always has some other advisory
        $this->advisories = ['typo3/cms-core' => [self::advisory('PKSA-old', 'An old one', 'https://github.com/advisories/GHSA-old', '<4.0.0', null, 'low')]];
        $synchronizer->sync();
        self::assertFalse($sprint->isInsecure());
    }

    public function testABrokenAnswerKeepsTheKnownAdvisories(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($release = new CoreRelease('98.2.0', new \DateTimeImmutable('2026-06-01'), ReleaseType::Regular, '98.2.0', true, false, new \DateTimeImmutable('2099-01-01')));
        $entityManager->flush();
        $synchronizer = $this->synchronizer();
        $known = self::advisory('PKSA-1', 'Known', 'https://github.com/advisories/GHSA-1', '>=98.0.0,<98.4.2', 'CVE-2099-1', 'high');
        $this->advisories = ['typo3/cms-core' => [$known]];
        $synchronizer->sync();

        // one unreadable entry: the others are synced, but a missing one may be just that one
        $broken = ['affectedVersions' => null] + $known;
        $this->advisories = ['typo3/cms-core' => [$broken, self::advisory('PKSA-2', 'New', 'https://github.com/advisories/GHSA-2', '<4.0.0', 'CVE-2099-2', 'low')]];
        $synchronizer->sync();
        self::assertCount(2, static::getContainer()->get(CoreAdvisoryRepository::class)->findAll());
        self::assertTrue($release->isInsecure());

        // all unreadable, or none at all
        foreach ([['typo3/cms-core' => [$broken]], []] as $answer) {
            $this->advisories = $answer;
            try {
                $synchronizer->sync();
                self::fail('The sync must stop.');
            } catch (\UnexpectedValueException) {
                self::assertCount(2, static::getContainer()->get(CoreAdvisoryRepository::class)->findAll());
                self::assertTrue($release->isInsecure());
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function advisory(string $id, string $title, string $link, string $affected, ?string $cve, string $severity): array
    {
        return ['advisoryId' => $id, 'title' => $title, 'link' => $link, 'affectedVersions' => $affected, 'cve' => $cve, 'severity' => $severity];
    }

    private function synchronizer(): CoreAdvisorySynchronizer
    {
        $container = static::getContainer();
        $http = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            if (str_contains($url, '/packages/list.json')) {
                return new JsonMockResponse(['packageNames' => ['typo3/cms', 'typo3/cms-core', 'typo3/cms-install', 'typo3/fluid']]);
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->requestedPackages = is_array($query['packages'] ?? null) ? array_values($query['packages']) : [];

            return new JsonMockResponse(['advisories' => $this->advisories]);
        });

        return new CoreAdvisorySynchronizer(new PackagistApiClient($http, new SourceEntries(new NullLogger()), 'https://observer.test', ''), $container->get(CoreAdvisoryRepository::class), $container->get(CoreReleaseRepository::class), $container->get(EntityManagerInterface::class));
    }
}
