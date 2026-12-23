<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Repository\SitePackageRepository;
use App\Repository\SiteRepository;
use App\Utility\McpUtility;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * The monitored projects, with what their latest report says.
 */
final readonly class ProjectTools
{
    public function __construct(
        private SiteRepository $siteRepository,
        private SitePackageRepository $packageRepository,
    ) {
    }

    /**
     * @param ?string $query matches the name, URL, domains and organization of a project
     * @param ?string $cms   "typo3", "wordpress" or "craft"
     * @param ?bool   $sla   only projects with (true) or without (false) a service level agreement
     *
     * @return string JSON list of the projects
     */
    #[McpTool('list_projects', description: 'Lists the monitored projects with their CMS, PHP and database versions, which of these are outdated or insecure, and package counts. Use get_project for the latest versions and the packages of one.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(?string $query = null, ?string $cms = null, ?bool $sla = null): string
    {
        $sites = $this->siteRepository->search($query, self::cmsType($cms), $sla);
        $packages = $this->packageRepository->getPackageSummaryBySite($sites);

        return McpUtility::json(array_values(array_map(static fn (Site $site): array => [
            ...McpUtility::projectSummary($site),
            'packages' => $packages[(int) $site->getId()] ?? null,
        ], $sites)));
    }

    /**
     * @param int $id the id of the project, see list_projects
     *
     * @return string JSON object of the project
     */
    #[McpTool('get_project', description: 'One project with all its installed packages (extensions, plugins, themes): versions, whether they are outdated or insecure and the matched security advisory.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function get(int $id): string
    {
        $site = $this->siteRepository->find($id) ?? throw new ToolCallException(sprintf('No project with id %d.', $id));

        return McpUtility::json([
            ...McpUtility::project($site),
            'domains' => $site->getReportedDomains(),
            'packages' => array_map(McpUtility::package(...), $this->packageRepository->findBy(['site' => $site], ['name' => 'ASC'])),
        ]);
    }

    public static function cmsType(?string $cms): ?CmsType
    {
        return null === $cms ? null : CmsType::tryFrom(strtolower($cms)) ?? throw new ToolCallException(sprintf('Unknown CMS "%s", use one of: %s.', $cms, implode(', ', array_column(CmsType::cases(), 'value'))));
    }
}
