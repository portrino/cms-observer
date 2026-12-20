<?php

declare(strict_types=1);

namespace App\Utility\Wordpress;

/**
 * The PHP and database versions the releases of WordPress.org's version check need.
 */
final class ServerRequirementUtility
{
    private function __construct()
    {
    }

    /**
     * @param array<int, array<string, mixed>> $offers
     *
     * @return array<string, array<string, array{min: string, max: null}>> keyed by version, then by "php" or the database platform
     */
    public static function parse(array $offers): array
    {
        $requirements = [];
        foreach ($offers as $offer) {
            if (!isset($offer['version'], $offer['php_version'], $offer['mysql_version'])) {
                continue;
            }
            // WordPress checks MariaDB against the same number
            $database = ['min' => (string) $offer['mysql_version'], 'max' => null];
            $requirements[(string) $offer['version']] = ['php' => ['min' => (string) $offer['php_version'], 'max' => null], 'mysql' => $database, 'mariadb' => $database];
        }

        return $requirements;
    }
}
