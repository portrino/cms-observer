<?php

declare(strict_types=1);

namespace App\Repository\Typo3;

use App\Entity\Typo3\TerExtensionMeta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TerExtensionMeta>
 */
class TerExtensionMetaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TerExtensionMeta::class);
    }

    public function findOneByExtensionKey(string $extensionKey): ?TerExtensionMeta
    {
        return $this->findOneBy(['extensionKey' => $extensionKey]);
    }

    /**
     * When each extension key that has had a sync run was last fetched, least recently fetched
     * first, so refreshes rotate through all keys.
     *
     * @return array<string, \DateTimeImmutable>
     */
    public function findFetchedAtByExtensionKey(): array
    {
        $fetchedAt = [];
        foreach ($this->findBy([], ['fetchedAt' => 'ASC']) as $meta) {
            $fetchedAt[$meta->getExtensionKey()] = $meta->getFetchedAt();
        }

        return $fetchedAt;
    }
}
