<?php

declare(strict_types=1);

namespace App\Command\Typo3;

use App\Command\AbstractSyncCommand;
use App\Service\SecurityNotifier;
use App\Service\Typo3\CoreAdvisorySynchronizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(
    name: 'app:typo3:sync-core-advisories',
    description: 'Fetch the Packagist security advisories of the TYPO3 core and its system extensions',
)]
#[AsCronTask('53 * * * *')] // hourly, like the other advisories; never at the full hour, as Packagist asks
class SyncCoreAdvisoriesCommand extends AbstractSyncCommand
{
    public function __construct(
        private readonly CoreAdvisorySynchronizer $synchronizer,
        EntityManagerInterface $entityManager,
        SecurityNotifier $securityNotifier,
    ) {
        parent::__construct($entityManager, $securityNotifier);
    }

    protected function syncAndEvaluate(): string
    {
        return sprintf('Synced %d TYPO3 core advisories.', $this->synchronizer->sync());
    }
}
