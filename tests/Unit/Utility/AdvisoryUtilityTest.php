<?php

declare(strict_types=1);

namespace App\Tests\Unit\Utility;

use App\Entity\PackageAdvisoryInterface;
use App\Utility\AdvisoryUtility;
use PHPUnit\Framework\TestCase;

class AdvisoryUtilityTest extends TestCase
{
    public function testAVersionThatBecameInsecureReportsEveryAdvisory(): void
    {
        $advisories = [self::advisory('2026-01-01'), self::advisory('2026-03-01')];

        self::assertSame($advisories, AdvisoryUtility::toReport($advisories, false, new \DateTimeImmutable('2026-06-01')));
    }

    public function testAnInsecureVersionReportsOnlyTheAdvisoriesStoredSinceTheLastReport(): void
    {
        $old = self::advisory('2026-01-01');
        $new = self::advisory('2026-03-01');

        self::assertSame([$new], AdvisoryUtility::toReport([$old, $new], true, new \DateTimeImmutable('2026-01-01')));
        self::assertSame([], AdvisoryUtility::toReport([$old, $new], true, new \DateTimeImmutable('2026-03-01')));
    }

    // e.g. a core that became insecure by its support end, when its first advisory turns up
    public function testAnInsecureVersionWithoutReportedAdvisoryReportsEveryAdvisory(): void
    {
        $advisories = [self::advisory('2026-01-01')];

        self::assertSame($advisories, AdvisoryUtility::toReport($advisories, true, null));
    }

    public function testTheWatermarkOnlyMovesForward(): void
    {
        $reportedAt = new \DateTimeImmutable('2026-02-01');

        self::assertEquals(new \DateTimeImmutable('2026-03-01'), AdvisoryUtility::newestReportedAt([self::advisory('2026-01-01'), self::advisory('2026-03-01')], $reportedAt));
        self::assertSame($reportedAt, AdvisoryUtility::newestReportedAt([self::advisory('2026-01-01')], $reportedAt), 'an update to a version with only older advisories');
        self::assertNull(AdvisoryUtility::newestReportedAt([], null));
    }

    private static function advisory(string $createdAt): PackageAdvisoryInterface
    {
        $advisory = self::createStub(PackageAdvisoryInterface::class);
        $advisory->method('getCreatedAt')->willReturn(new \DateTimeImmutable($createdAt));

        return $advisory;
    }
}
