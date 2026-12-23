<?php

declare(strict_types=1);

namespace App\Utility;

use App\Dto\ServerRequirement;
use App\Dto\UpgradeItem;
use App\Dto\Wordpress\PackageCheck;
use App\Entity\Site;
use App\Entity\SitePackage;

/**
 * What the MCP tools answer: plain arrays built field by field, never whole entities, so
 * nothing internal like a token hash gets out. Enum values instead of translated labels,
 * as a tool call has no language.
 */
final class McpUtility
{
    /**
     * The SDK pretty-prints arrays; compact JSON keeps the lists of a large instance under
     * the output limits of agents (Claude Code: 50,000 characters).
     */
    public static function json(mixed $result): string
    {
        return json_encode($result, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return array<string, mixed>
     */
    public static function project(Site $site): array
    {
        return [
            'id' => $site->getId(),
            'name' => $site->getName(),
            'cms' => $site->getType()->value,
            'url' => $site->getUrl(),
            'organization' => $site->getOrganization()?->getName(),
            'sla' => $site->isSlaActive(),
            'lastReportAt' => $site->getLastSeenAt()?->format(\DATE_ATOM),
            'stale' => $site->isStale(),
            'core' => self::runtime($site->getCurrentCoreVersion(), $site->getCoreLatestVersion(), $site->isCoreOutdated(), $site->isCoreInsecure()),
            'php' => self::runtime($site->getCurrentPhpVersion(), $site->getPhpLatestVersion(), $site->isPhpOutdated(), $site->isPhpInsecure()),
            'database' => [
                'platform' => $site->getCurrentDbPlatform(),
                ...self::runtime($site->getCurrentDbVersion(), $site->getDbLatestVersion(), $site->isDbOutdated(), $site->isDbInsecure()),
            ],
        ];
    }

    /**
     * A project in a list: versions and what is outdated or insecure, no latest versions,
     * so that a hundred projects fit in one answer.
     *
     * @return array<string, mixed>
     */
    public static function projectSummary(Site $site): array
    {
        $project = self::project($site);
        $runtimes = ['core' => $project['core'], 'php' => $project['php'], 'database' => $project['database']];

        return [
            ...array_intersect_key($project, array_flip(['id', 'name', 'cms', 'organization', 'sla', 'lastReportAt', 'stale'])),
            ...array_map(static fn (array $runtime): ?string => $runtime['version'], $runtimes),
            'outdated' => array_keys(array_filter($runtimes, static fn (array $runtime): bool => true === $runtime['outdated'])),
            'insecure' => array_keys(array_filter($runtimes, static fn (array $runtime): bool => true === $runtime['insecure'])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function package(SitePackage $package): array
    {
        $advisory = $package->getMatchedAdvisory();

        return [
            'name' => $package->getName(),
            'composerName' => $package->getComposerName(),
            'title' => $package->getTitle(),
            'type' => $package->getPackageType()->value,
            'version' => $package->getVersion(),
            'active' => $package->isActive(),
            'latestVersion' => $package->getLatestVersion(),
            'outdated' => $package->isOutdated(),
            'insecure' => $package->isInsecure(),
            'advisory' => null === $advisory ? null : [
                'title' => $advisory->getTitle(),
                'cve' => $advisory->getCve(),
                'severity' => $advisory->getSeverity(),
                'link' => $advisory->getLink(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function upgradeItem(UpgradeItem $item): array
    {
        return [
            'package' => $item->package ?? $item->label,
            'installedVersion' => $item->installedVersion,
            'minimumVersion' => $item->minVersion,
            'targetVersion' => $item->targetVersion,
            'status' => $item->status?->value,
            'notes' => $item->notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function packageCheck(PackageCheck $check): array
    {
        return [
            'package' => $check->label,
            'installedVersion' => $check->installedVersion,
            'latestVersion' => $check->latestVersion,
            'testedUpTo' => $check->testedUpTo,
            'status' => $check->status->value,
        ];
    }

    /**
     * @param list<array{label: string, installed: string, requirements: array<int|string, ?ServerRequirement>}> $server
     *
     * @return list<array<string, mixed>>
     */
    public static function server(array $server): array
    {
        return array_map(static fn (array $row): array => [
            'component' => $row['label'],
            'installedVersion' => $row['installed'],
            // by target, null when unknown
            'requirements' => array_map(static fn (?ServerRequirement $requirement): ?array => null === $requirement ? null : [
                'range' => $requirement->getRange(),
                'tooOld' => $requirement->isTooOld(),
                'tooNew' => $requirement->isTooNew(),
            ], $row['requirements']),
        ], $server);
    }

    /**
     * @return array{version: ?string, latestVersion: ?string, outdated: ?bool, insecure: ?bool}
     */
    private static function runtime(?string $version, ?string $latest, ?bool $outdated, ?bool $insecure): array
    {
        return ['version' => $version, 'latestVersion' => $latest, 'outdated' => $outdated, 'insecure' => $insecure];
    }
}
