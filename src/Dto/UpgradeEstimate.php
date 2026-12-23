<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\UpgradeCalculationVersion;

/** A package row of another project's calculation, offered to take over */
final readonly class UpgradeEstimate
{
    public function __construct(
        public UpgradeItem $item,
        public UpgradeCalculationVersion $version,
    ) {
    }
}
