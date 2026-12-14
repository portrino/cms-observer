<?php

declare(strict_types=1);

namespace App\Repository\Typo3;

use App\Entity\Typo3\ExtensionAdvisory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExtensionAdvisory>
 */
class ExtensionAdvisoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExtensionAdvisory::class);
    }

    public function findOneByAdvisoryId(string $advisoryId): ?ExtensionAdvisory
    {
        return $this->findOneBy(['advisoryId' => $advisoryId]);
    }

    /**
     * @return ExtensionAdvisory[]
     */
    public function findByExtensionKey(string $extensionKey): array
    {
        return $this->findBy(['extensionKey' => $extensionKey]);
    }

    /**
     * When the newest advisory of each extension key was stored: an advisory stored after the
     * key's last TER sync may come with a fixed release, so the key is synced right away.
     *
     * @return array<string, \DateTimeImmutable>
     */
    public function findLatestByExtensionKey(): array
    {
        $latest = [];
        foreach ($this->findAll() as $advisory) {
            $key = $advisory->getExtensionKey();
            if (!isset($latest[$key]) || $advisory->getUpdatedAt() > $latest[$key]) {
                $latest[$key] = $advisory->getUpdatedAt();
            }
        }

        return $latest;
    }
}
