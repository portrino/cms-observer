<?php

declare(strict_types=1);

namespace App\Service\Typo3;

use App\Dto\Typo3\ServerRequirement;
use App\Entity\Site;
use App\Repository\Typo3\CoreReleaseRepository;
use App\Utility\VersionUtility;

/**
 * Whether a site's PHP and database fit newer TYPO3 majors, by the requirements of get.typo3.org.
 */
class ServerRequirementChecker
{
    private const array DATABASES = ['mariadb' => 'MariaDB', 'mysql' => 'MySQL', 'postgresql' => 'PostgreSQL'];

    public function __construct(private readonly CoreReleaseRepository $coreReleaseRepository)
    {
    }

    /**
     * @param list<int> $majors
     *
     * @return list<array{label: string, installed: string, requirements: array<int, ?ServerRequirement>}> null: unknown for the major
     */
    public function check(Site $site, array $majors): array
    {
        $byMajor = [];
        foreach ($this->coreReleaseRepository->findAll() as $release) {
            $byMajor[$release->getMajor()] ??= $release->getRequirements();
        }

        $rows = [];
        if (null !== $php = $site->getCurrentPhpVersion()) {
            $rows[] = $this->row('PHP', 'php', $php, $majors, $byMajor);
        }
        if (null !== $site->getCurrentDbVersion()) {
            [$product, $version] = VersionUtility::normalizeDbVersion($site->getCurrentDbPlatform(), $site->getCurrentDbVersion());
            $rows[] = $this->row(self::DATABASES[$product] ?? $product, $product, $version, $majors, $byMajor);
        }

        return $rows;
    }

    /**
     * @param list<int>                                                    $majors
     * @param array<int, ?array<string, array{min: string, max: ?string}>> $byMajor
     *
     * @return array{label: string, installed: string, requirements: array<int, ?ServerRequirement>}
     */
    private function row(string $label, string $product, string $installed, array $majors, array $byMajor): array
    {
        $requirements = [];
        foreach ($majors as $major) {
            $range = $byMajor[$major][$product] ?? null;
            // only PHP's upper limit is kept up to date: MariaDB ends at 10.x even for TYPO3 14
            $requirements[$major] = null === $range ? null : new ServerRequirement($installed, $range['min'], 'php' === $product ? $range['max'] : null);
        }

        return ['label' => $label, 'installed' => $installed, 'requirements' => $requirements];
    }
}
