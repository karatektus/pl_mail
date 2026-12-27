<?php

declare(strict_types=1);

namespace App\Command\Mail;

use App\Repository\Mail\MailCount\MailCountRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fold the counter journal into the counters (#1309).
 *
 * A change to mail writes the difference it makes to the badges and tab
 * numbers into mail_count_delta instead of updating mail_count in place, so
 * changes to different conversations no longer wait for each other on the
 * account's shared rows. Readers add both up, so the numbers are right whether
 * or not this has run; it only keeps the journal short enough that adding it
 * up stays cheap. MaintenanceSchedule runs it every minute.
 */
#[AsCommand(
    name: 'app:mail:fold-counts',
    description: 'Fold the counter changes written since the last run into the stored badge and list counts',
)]
final class FoldMailCountsCommand extends Command
{
    public function __construct(
        private readonly MailCountRepository $counts,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $io->text(sprintf('Folded changes into %d counter rows.', $this->counts->fold()));

        return Command::SUCCESS;
    }
}
