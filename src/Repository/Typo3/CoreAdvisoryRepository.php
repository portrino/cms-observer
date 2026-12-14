<?php

declare(strict_types=1);

namespace App\Repository\Typo3;

use App\Entity\Typo3\CoreAdvisory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CoreAdvisory>
 */
class CoreAdvisoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CoreAdvisory::class);
    }
}
