<?php

declare(strict_types=1);

namespace App\Utility\Craft;

use App\Entity\Craft\Advisory;
use App\Utility\ComposerUtility;

/**
 * Which of a package's advisories affect an installed version.
 */
final class AdvisoryUtility
{
    private function __construct()
    {
    }

    /**
     * @param list<Advisory> $advisories of one package
     */
    public static function mostSevere(array $advisories, string $version): ?Advisory
    {
        return self::affecting($advisories, $version)[0] ?? null;
    }

    /**
     * @param list<Advisory> $advisories of one package
     *
     * @return list<Advisory> most severe first
     */
    public static function affecting(array $advisories, string $version): array
    {
        $matches = array_values(array_filter($advisories, static fn (Advisory $advisory): bool => self::affects($advisory, $version)));
        usort($matches, static fn (Advisory $a, Advisory $b): int => $b->getSeverityRank() <=> $a->getSeverityRank());

        return $matches;
    }

    private static function affects(Advisory $advisory, string $version): bool
    {
        // unknown is not insecure
        return ComposerUtility::satisfies($version, $advisory->getAffectedVersions()) ?? false;
    }
}
