<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * A known vulnerability of a package or core version, whatever its source: the TYPO3 security
 * team, Wordfence or Packagist.
 */
interface PackageAdvisoryInterface
{
    public function getTitle(): string;

    public function getLink(): string;

    public function getCve(): ?string;

    /** As the source spells it, e.g. "High" or "critical" */
    public function getSeverity(): ?string;

    /** A higher rank is worse, 0 for an unknown severity */
    public function getSeverityRank(): int;

    /** When the Observer first stored it: whether a site was already told about it */
    public function getCreatedAt(): \DateTimeImmutable;
}
