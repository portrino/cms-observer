<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\SitePackage;
use App\Repository\SitePackageRepository;
use App\Utility\McpUtility;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Which projects use a package, e.g. when a new advisory comes in.
 */
final readonly class PackageTools
{
    public function __construct(private SitePackageRepository $packageRepository)
    {
    }

    /**
     * @param string  $package the extension key, plugin slug or Composer name, e.g. "news" or "georgringer/news"
     * @param ?string $version a Composer version constraint, e.g. "<12.3.2" or "^11.0"
     *
     * @return string JSON list of the installations
     */
    #[McpTool('find_projects_by_package', description: 'Finds the projects that have a package installed, optionally only in versions matching a constraint, e.g. to see which projects an advisory affects.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function find(string $package, ?string $version = null): string
    {
        if (null !== $version) {
            try {
                new VersionParser()->parseConstraints($version);
            } catch (\UnexpectedValueException $exception) {
                throw new ToolCallException(sprintf('Invalid version constraint "%s".', $version), previous: $exception);
            }
        }
        $matches = array_filter(
            $this->packageRepository->findByNameOrComposerName($package),
            static fn (SitePackage $installed): bool => null === $version || self::satisfies($installed->getVersion(), $version),
        );

        return McpUtility::json(array_values(array_map(static fn (SitePackage $installed): array => [
            'project' => ['id' => $installed->getSite()->getId(), 'name' => $installed->getSite()->getName(), 'cms' => $installed->getSite()->getType()->value],
            ...McpUtility::package($installed),
        ], $matches)));
    }

    private static function satisfies(string $installed, string $constraint): bool
    {
        try {
            return Semver::satisfies($installed, $constraint);
        } catch (\UnexpectedValueException) {
            // a version Composer can't read, e.g. of a custom package, matches no constraint
            return false;
        }
    }
}
