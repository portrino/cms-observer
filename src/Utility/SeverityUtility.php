<?php

declare(strict_types=1);

namespace App\Utility;

/**
 * The CVSS 3 severity ratings that every advisory source uses, in whatever case.
 */
final class SeverityUtility
{
    private const array RANK = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];

    private function __construct()
    {
    }

    /** A higher rank is worse, 0 for an unknown or missing severity */
    public static function rank(?string $severity): int
    {
        return self::RANK[strtolower($severity ?? '')] ?? 0;
    }
}
