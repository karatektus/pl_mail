<?php

declare(strict_types=1);

namespace App\Command\Maintenance;

use App\Repository\Mail\MailboxActivity\MailboxActivityRepository;
use App\Service\Mail\MailboxActivityLog;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Retention for shared mailboxes' activity logs (#1010): a year, as the docs
 * promise, run nightly by MaintenanceSchedule.
 */
#[AsCommand(
    name: 'app:mailbox:prune-activity',
    description: 'Remove shared mailbox activity log lines older than the retention period',
)]
final class PruneMailboxActivityCommand extends Command
{
    public function __construct(
        private readonly MailboxActivityRepository $activity,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Retention in days', (string) MailboxActivityLog::RETENTION_DAYS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Clamped at one day: a typo on a nightly schedule must not empty
        // every log at once.
        $days = max(1, (int) $input->getOption('days'));

        $pruned = $this->activity->deleteOlderThan(new DateTimeImmutable(sprintf('-%d days', $days)));

        $io->success(sprintf('Pruned %d activity log lines (older than %dd).', $pruned, $days));

        return Command::SUCCESS;
    }
}
