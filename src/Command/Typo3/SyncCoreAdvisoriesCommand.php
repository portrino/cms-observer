<?php

declare(strict_types=1);

namespace App\Command\Typo3;

use App\Command\AbstractSyncCommand;
use App\Entity\CmsType;
use App\Repository\SiteRepository;
use App\Service\SecurityNotifier;
use App\Service\SiteCoreVersionEvaluator;
use App\Service\Typo3\CoreAdvisorySynchronizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(
    name: 'app:typo3:sync-core-advisories',
    description: 'Fetch the Packagist security advisories of the TYPO3 core and its system extensions, then re-rate every TYPO3 project',
)]
#[AsCronTask('53 * * * *')] // hourly, like the other advisories; never at the full hour, as Packagist asks
class SyncCoreAdvisoriesCommand extends AbstractSyncCommand
{
    public function __construct(
        private readonly CoreAdvisorySynchronizer $synchronizer,
        private readonly SiteCoreVersionEvaluator $coreVersionEvaluator,
        private readonly SiteRepository $siteRepository,
        EntityManagerInterface $entityManager,
        SecurityNotifier $securityNotifier,
    ) {
        parent::__construct($entityManager, $securityNotifier);
    }

    protected function syncAndEvaluate(): string
    {
        $advisoryCount = $this->synchronizer->sync();
        $sites = $this->siteRepository->findBy(['type' => CmsType::Typo3]);
        $this->coreVersionEvaluator->evaluateAll($sites);

        return sprintf('Synced %d TYPO3 core advisories and re-evaluated %d sites.', $advisoryCount, count($sites));
    }
}
