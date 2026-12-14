<?php

declare(strict_types=1);

namespace App\Tests\Unit\Utility\Craft;

use App\Entity\Craft\Advisory;
use App\Utility\Craft\AdvisoryUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AdvisoryUtilityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function versions(): iterable
    {
        yield 'affected in the 4.x range' => ['4.18.1', 'PKSA-high'];
        yield 'affected by both, the more severe wins' => ['5.10.2', 'PKSA-critical'];
        yield 'fixed' => ['5.10.6', null];
        yield 'a branch is unknown, not insecure' => ['dev-main', null];
    }

    #[DataProvider('versions')]
    public function testFindsTheMostSevereAdvisoryOfAVersion(string $version, ?string $expected): void
    {
        self::assertSame($expected, AdvisoryUtility::mostSevere(self::advisories(), $version)?->getAdvisoryId());
    }

    public function testListsEveryAdvisoryOfAVersionMostSevereFirst(): void
    {
        $ids = array_map(static fn (Advisory $advisory): string => $advisory->getAdvisoryId(), AdvisoryUtility::affecting(self::advisories(), '5.10.2'));

        self::assertSame(['PKSA-critical', 'PKSA-high'], $ids);
    }

    /**
     * @return list<Advisory>
     */
    private static function advisories(): array
    {
        return [
            new Advisory('PKSA-high', 'craftcms/cms', 'Stored XSS', 'https://example.test/1', '>=4.0.0-RC1,<4.18.2|>=5.0.0-RC1,<5.10.6', null, 'high'),
            new Advisory('PKSA-critical', 'craftcms/cms', 'RCE', 'https://example.test/2', '>=5.0.0-RC1,<5.10.5', 'CVE-2026-1', 'critical'),
        ];
    }
}
