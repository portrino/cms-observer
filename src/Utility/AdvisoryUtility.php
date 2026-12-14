<?php

declare(strict_types=1);

namespace App\Utility;

use App\Entity\PackageAdvisoryInterface;

/**
 * Which advisories of a package or core version a site still has to be told about. A site hears of
 * every advisory once: all of them when its version becomes insecure, later each one stored after
 * the newest it was told about, whatever its severity.
 */
final class AdvisoryUtility
{
    private function __construct()
    {
    }

    /**
     * @template T of PackageAdvisoryInterface
     *
     * @param list<T> $affecting the advisories that affect the version now, most severe first
     *
     * @return list<T> most severe first
     */
    public static function toReport(array $affecting, bool $wasInsecure, ?\DateTimeImmutable $newestReportedAt): array
    {
        if (!$wasInsecure || null === $newestReportedAt) {
            return $affecting;
        }

        return array_values(array_filter($affecting, static fn (PackageAdvisoryInterface $advisory): bool => $advisory->getCreatedAt() > $newestReportedAt));
    }

    /**
     * The new watermark once $affecting was reported: taken from the advisories, not the clock, so
     * an advisory stored while the evaluation runs still counts as new next time.
     *
     * @param list<PackageAdvisoryInterface> $affecting
     */
    public static function newestReportedAt(array $affecting, ?\DateTimeImmutable $newestReportedAt): ?\DateTimeImmutable
    {
        foreach ($affecting as $advisory) {
            if (null === $newestReportedAt || $advisory->getCreatedAt() > $newestReportedAt) {
                $newestReportedAt = $advisory->getCreatedAt();
            }
        }

        return $newestReportedAt;
    }
}
