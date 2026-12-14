<?php

declare(strict_types=1);

namespace App\Entity\Craft;

use App\Entity\PackageAdvisoryInterface;
use App\Repository\Craft\AdvisoryRepository;
use App\Utility\SeverityUtility;
use Doctrine\ORM\Mapping as ORM;

/**
 * A Packagist security advisory of Craft CMS (craftcms/cms) or a Craft plugin, synced by
 * AdvisorySynchronizer; Packagist merges the GitHub Advisory Database and FriendsOfPHP.
 */
#[ORM\Entity(repositoryClass: AdvisoryRepository::class)]
#[ORM\Table(name: 'craft_advisory')]
#[ORM\Index(name: 'craft_advisory_package', columns: ['package_name'])]
class Advisory implements PackageAdvisoryInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        // Packagist's PKSA id
        #[ORM\Column(length: 32, unique: true)]
        private string $advisoryId,
        #[ORM\Column(length: 255)]
        private string $packageName,
        #[ORM\Column(type: 'text')]
        private string $title,
        #[ORM\Column(length: 255)]
        private string $link,
        // a Composer constraint, e.g. ">=4.0.0-RC1,<4.18.2|>=5.0.0-RC1,<5.10.6"
        #[ORM\Column(type: 'text')]
        private string $affectedVersions,
        #[ORM\Column(length: 32, nullable: true)]
        private ?string $cve = null,
        #[ORM\Column(length: 16, nullable: true)]
        private ?string $severity = null,
    ) {
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function update(string $title, string $link, string $affectedVersions, ?string $cve, ?string $severity): void
    {
        $this->title = $title;
        $this->link = $link;
        $this->affectedVersions = $affectedVersions;
        $this->cve = $cve;
        $this->severity = $severity;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getAdvisoryId(): string
    {
        return $this->advisoryId;
    }

    public function getPackageName(): string
    {
        return $this->packageName;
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
}
