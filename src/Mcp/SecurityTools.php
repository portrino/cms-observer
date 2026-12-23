<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\Site;
use App\Entity\SitePackage;
use App\Repository\SitePackageRepository;
use App\Repository\SiteRepository;
use App\Utility\McpUtility;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

/**
 * What is known to be insecure, across all projects.
 */
final readonly class SecurityTools
{
    public function __construct(
        private SiteRepository $siteRepository,
        private SitePackageRepository $packageRepository,
    ) {
    }

    /**
     * @param ?string $cms "typo3", "wordpress" or "craft"
     *
     * @return string JSON list of the projects with their insecure parts
     */
    #[McpTool('list_security_issues', description: 'Lists the projects with a known security issue: an insecure CMS, PHP or database version, or installed packages with a security advisory.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(?string $cms = null): string
    {
        $issues = [];
        foreach ($this->siteRepository->search(null, ProjectTools::cmsType($cms), null) as $site) {
            $packages = array_values(array_filter($this->packageRepository->findBy(['site' => $site], ['name' => 'ASC']), static fn (SitePackage $package): bool => true === $package->isInsecure()));
            if ([] !== $packages || self::hasInsecureRuntime($site)) {
                $issues[] = [...McpUtility::projectSummary($site), 'insecurePackages' => array_map(McpUtility::package(...), $packages)];
            }
        }

        return McpUtility::json($issues);
    }

    private static function hasInsecureRuntime(Site $site): bool
    {
        return true === $site->isCoreInsecure() || true === $site->isPhpInsecure() || true === $site->isDbInsecure();
    }
}
