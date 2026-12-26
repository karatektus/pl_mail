<?php

declare(strict_types=1);

namespace App\Command\Mail;

use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\MailCount\MailCountRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Count one account's mail, or everybody's, again from nothing (#961).
 *
 * The badges, tab numbers and pager totals are kept by the database as mail
 * changes (MailCountRepository). They cannot drift on any write the triggers
 * see, which is every write, so nothing runs this on a schedule: it is the
 * repair for a number found to disagree with its list, and the one way to
 * check that suspicion without reading SQL. A recount that changes nothing is
 * the answer that the counters were right.
 */
#[AsCommand(
    name: 'app:mail:recount',
    description: 'Count the badges, tab numbers and list totals of one account or every account again from its mail',
)]
final class RecountMailCommand extends Command
{
    public function __construct(
        private readonly AccountRepository   $accountRepository,
        private readonly MailCountRepository $counts,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('account-id', InputArgument::OPTIONAL, 'Recount one account by ID; omit for every account');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $accountId = $input->getArgument('account-id');

        if (null === $accountId) {
            $this->counts->recount(null);
            $io->success('Counted every account again.');

            return Command::SUCCESS;
        }

        $account = $this->accountRepository->find((int) $accountId);

        if (null === $account) {
            $io->error(sprintf('Account %s not found.', $accountId));

            return Command::FAILURE;
        }

        $this->counts->recount((int) $account->id);
        $io->success(sprintf('Counted %s (#%d) again.', $account->email, $account->id));

        return Command::SUCCESS;
    }
}
