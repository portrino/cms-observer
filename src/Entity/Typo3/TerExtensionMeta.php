<?php

declare(strict_types=1);

namespace App\Entity\Typo3;

use App\Repository\Typo3\TerExtensionMetaRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Caches one extension key's TER metadata (Packagist/repository/manual
 * links) - fetched via TerExtensionApiClient::getExtensionMeta() alongside
 * the version history in Typo3\ExtensionVersionSynchronizer, since it lives
 * on the same per-key TER endpoint. One row per extension key, unlike
 * Typo3\TerExtensionVersion which has one row per (key, version). A key unknown
 * to TER has a row without links, so the sync knows it was looked up.
 */
#[ORM\Entity(repositoryClass: TerExtensionMetaRepository::class)]
#[ORM\Table(name: 'typo3_ter_extension_meta')]
class TerExtensionMeta
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // the last TER sync of the key's versions
    #[ORM\Column]
    private \DateTimeImmutable $fetchedAt;

    // the links change rarely, so they are fetched less often than the versions
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $linksFetchedAt;

    public function __construct(
        #[ORM\Column(length: 255, unique: true)]
        private string $extensionKey,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $packagistUrl,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $repositoryUrl,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $manualUrl,
    ) {
        $this->fetchedAt = new \DateTimeImmutable();
        $this->linksFetchedAt = $this->fetchedAt;
    }

    public function update(?string $packagistUrl, ?string $repositoryUrl, ?string $manualUrl): void
    {
        $this->packagistUrl = $packagistUrl;
        $this->repositoryUrl = $repositoryUrl;
        $this->manualUrl = $manualUrl;
        $this->fetchedAt = new \DateTimeImmutable();
        $this->linksFetchedAt = $this->fetchedAt;
    }

    /** The versions were synced, the links kept */
    public function markFetched(): void
    {
        $this->fetchedAt = new \DateTimeImmutable();
    }

    public function getLinksFetchedAt(): ?\DateTimeImmutable
    {
        return $this->linksFetchedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExtensionKey(): string
    {
        return $this->extensionKey;
    }

    public function getPackagistUrl(): ?string
    {
        return $this->packagistUrl;
    }

    public function getRepositoryUrl(): ?string
    {
        return $this->repositoryUrl;
    }

    public function getManualUrl(): ?string
    {
        return $this->manualUrl;
    }

    public function getFetchedAt(): \DateTimeImmutable
    {
        return $this->fetchedAt;
    }
}
