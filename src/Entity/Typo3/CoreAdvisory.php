<?php

declare(strict_types=1);

namespace App\Entity\Typo3;

use App\Entity\PackageAdvisoryInterface;
use App\Repository\Typo3\CoreAdvisoryRepository;
use App\Utility\SeverityUtility;
use Doctrine\ORM\Mapping as ORM;

/**
 * A security advisory of the TYPO3 core, synced from Packagist by CoreAdvisorySynchronizer.
 * Packagist lists one advisory under several packages (typo3/cms, typo3/cms-core, a system
 * extension) and sources, so this is one of them merged; the system extensions share the core's
 * version, so affectedVersions joins their ranges.
 */
#[ORM\Entity(repositoryClass: CoreAdvisoryRepository::class)]
#[ORM\Table(name: 'typo3_core_advisory')]
class CoreAdvisory implements PackageAdvisoryInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<string> $packageNames
     */
    public function __construct(
        // the TYPO3-CORE-SA id, else the CVE, else the link: the same in every package and source
        #[ORM\Column(length: 255, unique: true)]
        private string $advisoryKey,
        #[ORM\Column(type: 'text')]
        private string $title,
        #[ORM\Column(length: 255)]
        private string $link,
        // a Composer constraint, e.g. ">=14.0.0,<14.3.12|>=13.0.0,<13.4.40"
        #[ORM\Column(type: 'text')]
        private string $affectedVersions,
        #[ORM\Column(length: 32, nullable: true)]
        private ?string $cve,
        #[ORM\Column(length: 16, nullable: true)]
        private ?string $severity,
        #[ORM\Column(type: 'json')]
        private array $packageNames,
    ) {
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @param list<string> $packageNames
     */
    public function update(string $title, string $link, string $affectedVersions, ?string $cve, ?string $severity, array $packageNames): void
    {
        $this->title = $title;
        $this->link = $link;
        $this->affectedVersions = $affectedVersions;
        $this->cve = $cve;
        $this->severity = $severity;
        $this->packageNames = $packageNames;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function rekey(string $advisoryKey): void
    {
        $this->advisoryKey = $advisoryKey;
    }

    public function getAdvisoryKey(): string
    {
        return $this->advisoryKey;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getLink(): string
    {
        return $this->link;
    }

    public function getAffectedVersions(): string
    {
        return $this->affectedVersions;
    }

    public function getCve(): ?string
    {
        return $this->cve;
    }

    public function getSeverity(): ?string
    {
        return $this->severity;
    }

    public function getSeverityRank(): int
    {
        return SeverityUtility::rank($this->severity);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return list<string>
     */
    public function getPackageNames(): array
    {
        return $this->packageNames;
    }
}
