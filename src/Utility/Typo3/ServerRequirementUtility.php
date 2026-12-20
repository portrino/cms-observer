<?php

declare(strict_types=1);

namespace App\Utility\Typo3;

/**
 * The "requirements" of a TYPO3 major as get.typo3.org lists them.
 */
final class ServerRequirementUtility
{
    private function __construct()
    {
    }

    /**
     * @param array<int, array<string, mixed>> $requirements
     *
     * @return array<string, array{min: string, max: ?string}> by "php" or the database platform the clients report
     */
    public static function parse(array $requirements): array
    {
        $parsed = [];
        foreach ($requirements as $requirement) {
            // old majors list databases without versions
            if (!in_array($requirement['category'] ?? null, ['php', 'database'], true) || !isset($requirement['name'], $requirement['min'])) {
                continue;
            }
            $name = 'postgres' === $requirement['name'] ? 'postgresql' : (string) $requirement['name'];
            $parsed[$name] = ['min' => (string) $requirement['min'], 'max' => isset($requirement['max']) ? (string) $requirement['max'] : null];
        }

        return $parsed;
    }
}
