<?php

declare(strict_types=1);

namespace App\Utility;

/**
 * The domains a site reports, e.g. those of a multisite.
 */
final class DomainUtility
{
    private function __construct()
    {
    }

    /**
     * @param list<string> $domains
     *
     * @return list<string> lowercase and unique, the host of $siteUrl first, the others alphabetically
     */
    public static function sort(array $domains, string $siteUrl): array
    {
        $host = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
        $domains = array_unique(array_map(strtolower(...), $domains));
        usort($domains, static fn (string $a, string $b): int => [$a !== $host, $a] <=> [$b !== $host, $b]);

        return $domains;
    }
}
