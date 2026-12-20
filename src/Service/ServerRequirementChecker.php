<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ServerRequirement;
use App\Entity\Site;
use App\Utility\VersionUtility;

/**
 * Whether a site's PHP and database fit newer core versions, by the requirements synced with the core releases.
 */
class ServerRequirementChecker
{
    private const array DATABASES = ['mariadb' => 'MariaDB', 'mysql' => 'MySQL', 'postgresql' => 'PostgreSQL'];

    /**
     * @param array<int|string, ?array<string, array{min: string, max: ?string}>> $byTarget requirements by core major or version
     *
     * @return list<array{label: string, installed: string, requirements: array<int|string, ?ServerRequirement>}> null: unknown for the target
     */
    public function check(Site $site, array $byTarget): array
    {
        $rows = [];
        if (null !== $php = $site->getCurrentPhpVersion()) {
            $rows[] = $this->row('PHP', 'php', $php, $byTarget);
        }
        if (null !== $site->getCurrentDbVersion()) {
            [$product, $version] = VersionUtility::normalizeDbVersion($site->getCurrentDbPlatform(), $site->getCurrentDbVersion());
            $rows[] = $this->row(self::DATABASES[$product] ?? $product, $product, $version, $byTarget);
        }

        return $rows;
    }

    /**
     * @param array<int|string, ?array<string, array{min: string, max: ?string}>> $byTarget
     *
     * @return array{label: string, installed: string, requirements: array<int|string, ?ServerRequirement>}
     */
    private function row(string $label, string $product, string $installed, array $byTarget): array
    {
        $requirements = [];
        foreach ($byTarget as $target => $ranges) {
            $range = $ranges[$product] ?? null;
            // only PHP's upper limit is kept up to date: MariaDB ends at 10.x even for TYPO3 14
            $requirements[$target] = null === $range ? null : new ServerRequirement($installed, $range['min'], 'php' === $product ? $range['max'] : null);
        }

        return ['label' => $label, 'installed' => $installed, 'requirements' => $requirements];
    }
}
