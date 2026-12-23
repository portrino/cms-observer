<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Dto\UpgradeItem;
use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\UpgradeItemStatus;
use App\Repository\SiteRepository;
use App\Service\UpgradeCalculationDrafter;
use App\Service\UpgradeCheck;
use App\Utility\McpUtility;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Whether projects are ready for a newer core version, like the upgrade check page.
 */
final readonly class UpgradeTools
{
    private const string STATUSES = 'Package statuses: "compatible" (nothing to do), "update-first" (update before the core upgrade), "update" (update with it), "blocker" (show-stopper: no version for the target yet), "replace", "remove", "manual" (check by hand).';

    public function __construct(
        private SiteRepository $siteRepository,
        private UpgradeCheck $check,
        private UpgradeCalculationDrafter $drafter,
    ) {
    }

    /**
     * @param int $id the id of the project, see list_projects
     *
     * @return string JSON object of the check
     */
    #[McpTool('get_upgrade_check', description: 'The upgrade check of a TYPO3 or WordPress project: for every newer TYPO3 major (WordPress: the latest version) what each package needs and whether PHP and the database meet the requirements. '.self::STATUSES.' WordPress: "compatible", "update", "untested" (not tested with the target) or "manual".', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function get(int $id): string
    {
        $site = $this->siteRepository->find($id) ?? throw new ToolCallException(sprintf('No project with id %d.', $id));
        $project = ['id' => $site->getId(), 'name' => $site->getName(), 'cms' => $site->getType()->value, 'coreVersion' => $site->getCurrentCoreVersion()];

        return McpUtility::json(match ($site->getType()) {
            CmsType::Typo3 => [...$project, ...self::typo3($this->check->typo3($site))],
            CmsType::WordPress => [...$project, ...self::wordpress($this->check->wordpress($site))],
            default => throw new ToolCallException(sprintf('No upgrade check for %s projects yet.', $site->getType()->label())),
        });
    }

    /**
     * @param ?int $targetMajor the TYPO3 major to check against; the next newer one of each project if not given
     *
     * @return string JSON object with the blocked projects and those that couldn't be checked
     */
    #[McpTool('list_upgrade_blockers', description: 'Lists the TYPO3 projects whose upgrade is blocked: packages without a version for the target major (show-stoppers) or a PHP or database version below its minimum. Projects that could not be checked against the target major, e.g. without a report or with a target that is not released, are listed under "notChecked", so they are no all-clear.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function blockers(?int $targetMajor = null): string
    {
        $blocked = $notChecked = [];
        foreach ($this->siteRepository->search(null, CmsType::Typo3, null) as $site) {
            $project = ['id' => $site->getId(), 'name' => $site->getName(), 'coreVersion' => $site->getCurrentCoreVersion()];
            $targets = null !== $site->getCurrentCoreVersion() ? $this->drafter->targetMajors($site) : [];
            $major = $targetMajor ?? $targets[0] ?? null;
            if (self::isPast($site, $major)) {
                continue;
            }
            if (!\in_array($major, $targets, true)) {
                $notChecked[] = $project;
            } elseif (null !== $blockers = $this->blockersOf($site, $major)) {
                $blocked[] = ['project' => $project, 'targetMajor' => $major, ...$blockers];
            }
        }

        return McpUtility::json(['blocked' => $blocked, 'notChecked' => $notChecked]);
    }

    /** On the newest major already, or past the given one */
    private static function isPast(Site $site, ?int $major): bool
    {
        return null !== $site->getCurrentCoreVersion() && (null === $major || $major <= (int) $site->getCurrentCoreVersion());
    }

    /**
     * @return ?array{blockingPackages: list<array<string, mixed>>, serverTooOld: list<array<string, mixed>>} null if nothing blocks
     */
    private function blockersOf(Site $site, int $major): ?array
    {
        $check = $this->check->typo3($site, $major);
        $packages = array_values(array_filter($check['itemsByMajor'][$major] ?? [], static fn (UpgradeItem $item): bool => UpgradeItemStatus::Blocker === $item->status));
        $server = array_values(array_filter(McpUtility::server($check['server']), static fn (array $row): bool => true === ($row['requirements'][$major]['tooOld'] ?? null)));

        return [] === $packages && [] === $server ? null : ['blockingPackages' => array_map(McpUtility::upgradeItem(...), $packages), 'serverTooOld' => $server];
    }

    /**
     * @param array{itemsByMajor: array<int, list<UpgradeItem>>, server: list<array{label: string, installed: string, requirements: array<int|string, ?\App\Dto\ServerRequirement>}>} $check
     *
     * @return array<string, mixed>
     */
    private static function typo3(array $check): array
    {
        return [
            'targetMajors' => array_map(static fn (array $items): array => array_map(McpUtility::upgradeItem(...), $items), $check['itemsByMajor']),
            'server' => McpUtility::server($check['server']),
        ];
    }

    /**
     * @param array{target: ?string, packages: list<\App\Dto\Wordpress\PackageCheck>, server: list<array{label: string, installed: string, requirements: array<int|string, ?\App\Dto\ServerRequirement>}>} $check
     *
     * @return array<string, mixed>
     */
    private static function wordpress(array $check): array
    {
        return [
            'targetVersion' => $check['target'],
            'packages' => array_map(McpUtility::packageCheck(...), $check['packages']),
            'server' => McpUtility::server($check['server']),
        ];
    }
}
