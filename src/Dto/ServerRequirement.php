<?php

declare(strict_types=1);

namespace App\Dto;

use App\Utility\VersionUtility;

/**
 * The versions of PHP or a database a core version runs on, against the installed one.
 */
final readonly class ServerRequirement
{
    public function __construct(
        private string $installed,
        public string $min,
        public ?string $max = null,
    ) {
    }

    public function isTooOld(): bool
    {
        return version_compare($this->installed, $this->min, '<');
    }

    public function isTooNew(): bool
    {
        // by minor: get.typo3.org's "7.4" and "8.5.99" both cover every patch release
        return null !== $this->max && version_compare(VersionUtility::minor($this->installed), VersionUtility::minor($this->max), '>');
    }

    /** e.g. "8.2 – 8.5" or "≥ 10.4.3" */
    public function getRange(): string
    {
        $min = (string) preg_replace('/^(\d+\.\d+)\.0$/', '$1', $this->min);

        return null === $this->max ? '≥ '.$min : $min.' – '.VersionUtility::minor($this->max);
    }
}
