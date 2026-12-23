<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\UpgradeItem;
use App\Dto\Wordpress\PackageCheck;
use App\Entity\Site;
use App\Repository\Typo3\CoreReleaseRepository as Typo3CoreReleaseRepository;
use App\Repository\Wordpress\CoreReleaseRepository as WordpressCoreReleaseRepository;
use App\Service\Wordpress\PackageChecker;

/**
 * Whether the packages and the server of a project are ready for newer core versions,
 * judged live from its latest report; nothing is saved. For the page and the MCP tools.
 */
class UpgradeCheck
{
    public function __construct(
        private readonly UpgradeCalculationDrafter $drafter,
        private readonly ServerRequirementChecker $requirementChecker,
        private readonly Typo3CoreReleaseRepository $typo3ReleaseRepository,
        private readonly WordpressCoreReleaseRepository $wordpressReleaseRepository,
        private readonly PackageChecker $packageChecker,
    ) {
    }

    /**
     * The newer TYPO3 majors side by side.
     *
     * @param ?int $onlyMajor just this one of them, e.g. the next
     *
     * @return array{itemsByMajor: array<int, list<UpgradeItem>>, server: list<array{label: string, installed: string, requirements: array<int|string, ?\App\Dto\ServerRequirement>}>}
     */
    public function typo3(Site $site, ?int $onlyMajor = null): array
    {
        $itemsByMajor = [];
        foreach ($this->drafter->targetMajors($site) as $major) {
            if (null === $onlyMajor || $major === $onlyMajor) {
                $itemsByMajor[$major] = $this->drafter->packageItems($site, $major);
            }
        }

        return [
            'itemsByMajor' => $itemsByMajor,
            'server' => $this->requirementChecker->check($site, array_replace(array_fill_keys(array_keys($itemsByMajor), null), array_intersect_key($this->typo3ReleaseRepository->findRequirementsByMajor(), $itemsByMajor))),
        ];
    }

    /**
     * WordPress versions are steps of the same size, 6.9 to 7.0 like 7.0 to 7.1, so only the latest one counts.
     *
     * @return array{target: ?string, packages: list<PackageCheck>, server: list<array{label: string, installed: string, requirements: array<int|string, ?\App\Dto\ServerRequirement>}>}
     */
    public function wordpress(Site $site): array
    {
        $latest = null !== $site->getCurrentCoreVersion() ? $this->wordpressReleaseRepository->findLatest() : null;

        return [
            'target' => $latest?->getVersion(),
            'packages' => null !== $latest ? $this->packageChecker->check($site, $latest->getVersion()) : [],
            'server' => null !== $latest ? $this->requirementChecker->check($site, [$latest->getVersion() => $latest->getRequirements()]) : [],
        ];
    }
}
