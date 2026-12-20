<?php

declare(strict_types=1);

namespace App\Dto\Wordpress;

final readonly class PackageCheck
{
    public function __construct(
        public string $label,
        public string $installedVersion,
        public PackageCheckStatus $status,
        public ?string $latestVersion = null,
        // the WordPress version, only known for plugins
        public ?string $testedUpTo = null,
    ) {
    }
}
