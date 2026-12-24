<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\InboxCategory;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Service\Label\MailboxLabels;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Organisation mailboxes (#1092): mailboxes nobody owns.
 *
 * Every mailbox has an owner row, and its calendars, task lists, address
 * books and labels hang off it. An organisation mailbox gets a row of its
 * own, a holder (User::$mailboxHolder), which never signs in and is never
 * listed among people. Nobody is its owner, so everybody, the administrator
 * who set it up included, reaches it through an access row, and the people
 * with Manage on it edit that list like an administrator does. There is no
 * chain: a right is held or not, whoever gave it.
 *
 * One holder per mailbox rather than one for the organisation, so nothing
 * that is one mailbox's (a calendar, a rule, a setting kept on the owner)
 * can show up in another's.
 */
final readonly class MailboxHolders
{
    public function __construct(
        private EntityManagerInterface  $em,
        private AccountCreator          $creator,
        private AccountRepository       $accounts,
        private AccountAccessRepository $access,
        private MailboxLabels           $labels,
        private MailboxActivityLog      $activity,
        private InboxCategoryRepository $categories,
    ) {
    }

    /**
     * The mailbox's inbox tabs go with it (#1096): the person's sorting
     * settings become the mailbox's, and every tab of theirs its mail is
     * filed under becomes one of the holder's, mail and all. Otherwise the
     * mailbox would open on the default strip with that mail in no tab. The
     * person keeps their tabs, now empty of this mailbox's mail.
     */
    private function handOverTabs(Account $account, User $from, User $holder): void
    {
        $keys = [];

        foreach ($this->categories->findUsedByAccount($account) as $category) {
            if ($category->usr !== $from) {
                continue;
            }

            $copy       = new InboxCategory();
            $copy->usr  = $holder;
            $copy->name = $category->name;
            $this->em->persist($copy);
            $this->em->flush();

            $this->categories->refileAccount($account, $category, $copy);
            $keys[$category->tabKey()] = $copy->tabKey();
        }

        $sorting             = $from->categorySorting->toArray();
        $sorting['tabOrder'] = array_values(array_filter(array_map(
            static fn (string $key): ?string => InboxTab::looksCustom($key) ? ($keys[$key] ?? null) : $key,
            $from->categorySorting->tabOrder,
        )));
        $holder->categorySorting->applyArray($sorting);
    }

    /** A new holder, named like the mailbox it will hold. Persisted, not flushed. */
    public function holder(string $name): User
    {
        $holder                = new User();
        $holder->mailboxHolder = true;
        // An address nobody can have: `.invalid` never resolves (RFC 2606),
        // and the column is unique, so the random part keeps holders apart.
        $holder->email     = sprintf('mailbox-%s@holder.invalid', bin2hex(random_bytes(8)));
        $holder->nameFirst = mb_substr('' !== trim($name) ? trim($name) : 'Mailbox', 0, 100);
        $holder->nameLast  = '';
        // No hash a password could match; UserChecker refuses it anyway.
        $holder->useServerHashedPassword('');

        $this->em->persist($holder);

        return $holder;
    }

    /**
     * A new organisation mailbox from the Add mailbox form: a holder, the
     * account as a managed one of the holder's, and its labels its own from
     * the start, since it is shared by nature.
     */
    public function create(Account $account): void
    {
        $holder = $this->holder((string) ($account->name ?? $account->email));
        $this->em->flush();

        $account->ownsLabels = true;

        $this->creator->createManaged($account, $holder);
    }

    /**
     * Make a person's managed mailbox an organisation mailbox. Its labels
     * become its own first (the share-time split, #1014), then it and
     * everything that hangs off it go to a new holder, and the person who
     * owned it keeps it through an access row with every right.
     *
     * @return User the holder
     */
    public function convert(Account $account): User
    {
        $from = $account->usr;

        if (null === $from || true === $from->mailboxHolder) {
            throw new \LogicException('Only a person\'s mailbox can become an organisation mailbox.');
        }

        // While the person still owns it: the split reads the owner's labels.
        $this->labels->adopt($account);

        $holder = $this->holder((string) ($account->name ?? $account->email));
        $this->em->flush();

        $this->accounts->handOverCollections($account, $from, $holder);
        $this->handOverTabs($account, $from, $holder);

        $wasPrimary          = $account->isPrimary;
        $account->usr        = $holder;
        $account->managed    = true;
        $account->isPrimary  = true;
        $account->sortOrder  = 0;

        $row = $this->access->findOneForUser($account, $from) ?? AccountAccess::forUser($account, $from);
        $row->mailRight     = MailRight::Organize;
        $row->sendRight     = SendRight::As;
        $row->manage        = true;
        $row->alwaysVisible = true;
        $this->em->persist($row);

        $this->activity->access(
            MailboxActivityAction::AccessGiven,
            $account,
            $from->getName(),
            sprintf('%s|%s|1', MailRight::Organize->value, SendRight::As->value),
        );

        $this->em->flush();

        // What the person has left is renumbered, and has a primary again.
        $left = $this->accounts->findForUserOrdered($from);
        $this->creator->resequence($left);

        if (true === $wasPrimary) {
            $this->creator->ensurePrimary($left);
        }

        $this->em->flush();

        return $holder;
    }
}
