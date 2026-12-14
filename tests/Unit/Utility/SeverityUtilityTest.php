<?php

declare(strict_types=1);

namespace App\Tests\Unit\Utility;

use App\Utility\SeverityUtility;
use PHPUnit\Framework\TestCase;

class SeverityUtilityTest extends TestCase
{
    public function testRanksTheSeveritiesOfEverySource(): void
    {
        // Packagist spells them in lowercase, the TYPO3 security team and Wordfence capitalized
        self::assertSame(4, SeverityUtility::rank('critical'));
        self::assertSame(4, SeverityUtility::rank('Critical'));
        self::assertGreaterThan(SeverityUtility::rank('Medium'), SeverityUtility::rank('high'));
        self::assertSame(1, SeverityUtility::rank('low'));
        self::assertSame(0, SeverityUtility::rank(null));
        self::assertSame(0, SeverityUtility::rank('unknown'));
    }
}
