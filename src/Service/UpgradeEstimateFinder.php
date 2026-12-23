<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\UpgradeEstimate;
use App\Entity\Site;
use App\Entity\UpgradeCalculationVersion;
use App\Entity\UpgradeSection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Estimates of third-party packages from the calculations of other projects, to take over
 * for the same package and target major.
 */
class UpgradeEstimateFinder
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return array<string, non-empty-list<UpgradeEstimate>> by "packageType|package", like the rows of a refresh;
     *                                                        final versions first, then the newest
     */
    public function find(Site $site, int $targetMajor): array
    {
        /** @var list<UpgradeCalculationVersion> $versions */
        $versions = $this->entityManager->createQueryBuilder()
            ->select('v', 'c', 's')
            ->from(UpgradeCalculationVersion::class, 'v')
            ->join('v.calculation', 'c')
            ->join('c.site', 's')
            ->where('c.targetMajor = :target')
            ->andWhere('s.type = :type')
            ->andWhere('s != :site')
            ->setParameter('target', $targetMajor)
            ->setParameter('type', $site->getType())
            ->setParameter('site', $site)
            ->orderBy('v.createdAt', 'DESC')
            ->addOrderBy('v.id', 'DESC')
            ->getQuery()
            ->getResult();

        $latest = [];
        foreach ($versions as $version) {
            $latest[$version->getCalculation()->getId()] ??= $version;
        }
        // agreed estimates first, then the newest
        usort($latest, static fn (UpgradeCalculationVersion $a, UpgradeCalculationVersion $b): int => $b->isFinal() <=> $a->isFinal());

        $estimates = [];
        foreach ($latest as $version) {
            foreach ($version->getItems(UpgradeSection::Packages) as $item) {
                if (null !== $item->package && ($item->maxHours ?? $item->minHours ?? 0.0) > 0) {
                    $estimates[($item->packageType->value ?? '').'|'.$item->package][] = new UpgradeEstimate($item, $version);
                }
            }
        }

        return $estimates;
    }
}
