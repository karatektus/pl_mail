<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Domain\Interface\UpgradeTaskInterface;
use App\Entity\Mail\Account;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Label\MailboxLabels;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gives every mailbox its own labels and filters (#1347), the way a shared
 * mailbox's became its own when it was first shared (#1014, #1016).
 *
 * Until now the owner decided where a label was seen: sharing a mailbox moved
 * its labels to it, and they left the sharer's list. From here on every
 * mailbox owns its labels, shared or not, and where a person sees them is a
 * question of its own. So the move that sharing did happens once, for every
 * account that has not had it, through the same MailboxLabels::adopt():
 *
 *   - a label on one account only moves as it is, id and binding and all;
 *   - a label on several is split, each account keeping its binding and its
 *     mail, and the last one takes the original;
 *   - a rule for every account is copied to each mailbox and linked to the
 *     original (MailRule::$template), which from then on runs nowhere itself.
 *
 * Labels on no account at all stay their owner's: they have no mail to say
 * which mailbox they are of. System labels are not touched.
 *
 * Not a migration: adopt() goes through the label resolver, the change log and
 * the rules, and a migration reaching into those breaks the day one of them
 * moves. Idempotent: an account that owns its labels is skipped, so a run that
 * was killed picks up at the next account.
 */
final readonly class MailboxLabelsUpgradeTask implements UpgradeTaskInterface
{
    public function __construct(
        private AccountRepository      $accounts,
        private MailboxLabels          $labels,
        private EntityManagerInterface $em,
    ) {
    }

    public function getName(): string
    {
        return 'mailbox_labels';
    }

    public function getDescription(): string
    {
        return 'Give every mailbox its own labels and filters.';
    }

    public function run(SymfonyStyle $io): int
    {
        $adopted = 0;

        foreach ($this->accounts->findIdsNotOwningLabels() as $id) {
            $account = $this->accounts->find($id);

            if ($account instanceof Account && false === $account->ownsLabels) {
                $this->labels->adopt($account);
                ++$adopted;
            }

            // One account at a time in memory: a person with years of labels
            // and rules on a dozen accounts is a lot of rows to hold at once.
            // adopt() forgets the paths it cached for the account and owner,
            // so nothing it kept points at a detached label.
            $this->em->clear();
        }

        $io->success(sprintf('%d mailbox(es) given their own labels and filters.', $adopted));

        return Command::SUCCESS;
    }
}
