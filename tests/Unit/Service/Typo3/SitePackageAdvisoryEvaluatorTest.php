<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Typo3;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\ExtensionAdvisory;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Service\SecurityNotifier;
use App\Service\Typo3\SitePackageAdvisoryEvaluator;
use App\Utility\SeverityUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

class SitePackageAdvisoryEvaluatorTest extends TestCase
{
    // Regression: version_compare() sorts "dev-main" below every version, so "x and below" matched
    public function testABranchMatchesNoAdvisory(): void
    {
        $advisory = self::createStub(ExtensionAdvisory::class);
        $advisory->method('getAffectedVersionsRaw')->willReturn('10.9.2 and below');
        $repository = self::createStub(ExtensionAdvisoryRepository::class);
        $repository->method('findByExtensionKey')->willReturn([$advisory]);
        $notifier = $this->createMock(SecurityNotifier::class);
        $notifier->expects(self::once())->method('addFinding');

        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');
        $release = new SitePackage($site, 'powermail', 'Powermail', '10.9.2', true);
        $branch = new SitePackage($site, 'powermail', 'Powermail', 'dev-main', true);
        $branch->setMatchedTypo3Advisory($advisory); // from an earlier run

        new SitePackageAdvisoryEvaluator($repository, $notifier)->evaluateAll([$release, $branch]);

        self::assertSame($advisory, $release->getMatchedTypo3Advisory());
        self::assertNull($branch->getMatchedTypo3Advisory());
    }

    // the insecure flag of an extension comes from the TER: the previous match says what was mailed
    public function testAnAffectedExtensionIsMailedAgainForANewAdvisoryOnly(): void
    {
        $old = self::advisory('TYPO3-EXT-SA-2026-001', 'Critical', '2026-01-01');
        $new = self::advisory('TYPO3-EXT-SA-2026-002', 'Medium', '2026-03-01');
        $repository = self::createStub(ExtensionAdvisoryRepository::class);
        $repository->method('findByExtensionKey')->willReturn([$new, $old]);
        $notifier = $this->createMock(SecurityNotifier::class);
        $notifier->expects(self::once())->method('addFinding')->with(
            self::anything(),
            self::anything(),
            self::callback(static fn (TranslatableMessage $detail): bool => 'TYPO3-EXT-SA-2026-002' === $detail->getParameters()['id']),
        );

        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');
        $mailed = new SitePackage($site, 'powermail', 'Powermail', '10.9.2', true);
        $mailed->setMatchedTypo3Advisory($old);
        $mailed->setNewestAdvisoryAt($old->getCreatedAt());
        $upToDate = new SitePackage($site, 'news', 'News', '10.9.2', true);
        $upToDate->setMatchedTypo3Advisory($old);
        $upToDate->setNewestAdvisoryAt($new->getCreatedAt());

        new SitePackageAdvisoryEvaluator($repository, $notifier)->evaluateAll([$mailed, $upToDate]);

        self::assertSame($old, $mailed->getMatchedTypo3Advisory(), 'the most severe one');
        self::assertEquals($new->getCreatedAt(), $mailed->getNewestAdvisoryAt());
    }

    private static function advisory(string $id, string $severity, string $createdAt): ExtensionAdvisory
    {
        $advisory = self::createStub(ExtensionAdvisory::class);
        $advisory->method('getAffectedVersionsRaw')->willReturn('10.9.2 and below');
        $advisory->method('getAdvisoryId')->willReturn($id);
        $advisory->method('getSeverity')->willReturn($severity);
        $advisory->method('getSeverityRank')->willReturn(SeverityUtility::rank($severity));
        $advisory->method('getCreatedAt')->willReturn(new \DateTimeImmutable($createdAt));

        return $advisory;
    }
}
