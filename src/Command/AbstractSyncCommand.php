<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\SecurityNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A sync that re-rates what it touched: the ratings are saved before the
 * security notifier sends its mails, so no sync can forget either step.
 */
abstract class AbstractSyncCommand extends Command
{
    /** One or two odd entries are glitches of the source, more mean that its format changed */
    private const int UNREADABLE_LIMIT = 3;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SecurityNotifier $securityNotifier,
    ) {
        parent::__construct();
    }

    /**
     * Syncs and re-rates, without flushing.
     *
     * @return string the success message
     *
     * @throws IncompleteSyncException once everything readable is synced and re-rated
     */
    abstract protected function syncAndEvaluate(): string;

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $message = $this->syncAndEvaluate();
        } catch (IncompleteSyncException $exception) {
            $this->saveAndNotify();

            throw $exception;
        }
        $this->saveAndNotify();

        new SymfonyStyle($input, $output)->success($message);

        return Command::SUCCESS;
    }

    /**
     * To call last in syncAndEvaluate(), so a few unreadable entries never hold back the others.
     *
     * @param list<string> $unreadable the entries the sync couldn't read
     */
    final protected static function failOnFormatChange(array $unreadable): void
    {
        if (count($unreadable) >= self::UNREADABLE_LIMIT) {
            throw new IncompleteSyncException(sprintf('Cannot read %s, did the format of the source change? Everything else is up to date.', implode(', ', $unreadable)));
        }
    }

    private function saveAndNotify(): void
    {
        $this->entityManager->flush();
        $this->securityNotifier->flush();
    }
}
