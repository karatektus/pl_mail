<?php

declare(strict_types=1);

namespace App\Jmap\Account;

use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Jmap\Protocol\Exception\MethodException;
use App\Repository\AddressBook\AddressBook\AddressBookRepository;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Task\TaskListRepository;
use App\Service\Mail\MailboxAccess;

/**
 * The JMAP accounts a user's calendars, task lists and address books are
 * published under, and the one an accountId names.
 *
 * Each collection is in the account of its Owner: a mail account's under that
 * account's id, a connection's under `c<id>`, and the user's own under
 * `local`. A mail account is listed whether or not it holds any; a connection
 * only when it does, since without calendars, lists or books there is nothing
 * of it to publish; `local` always, as the plMail address book and the default
 * calendar and list are always there.
 *
 * Every calendar, task and contact method resolves its accountId here and
 * answers for that owner alone, so a client that reads each account it is
 * offered gets each collection once.
 */
final class JmapAccounts
{
    /** What the local account is called in the Session. */
    public const string LOCAL_NAME = 'plMail';

    public function __construct(
        private readonly CalendarRepository $calendars,
        private readonly TaskListRepository $taskLists,
        private readonly AddressBookRepository $addressBooks,
        private readonly IntegrationRepository $integrations,
        private readonly ?MailboxAccess $access = null,
    ) {
    }

    /**
     * The mailboxes shared with this user that they may read (#1068), each a
     * JMAP account of its own, with their rights, in the owners' order. Empty
     * while team features are off: MailboxAccess finds no access then.
     *
     * @return list<array{account: Account, rights: MailboxRights}>
     */
    public function sharedMailAccounts(User $user): array
    {
        return $this->access?->sharedWith($user) ?? [];
    }

    /**
     * The user's mail accounts in the order the user arranged them, ties by
     * id. User::$accounts carries no order, and "the first account" has to
     * be the same account on every request.
     *
     * @return list<Account>
     */
    public function mailAccounts(User $user): array
    {
        $accounts = $user->accounts->toArray();

        usort($accounts, static fn (Account $a, Account $b): int => [$a->sortOrder, (int) $a->id] <=> [$b->sortOrder, (int) $b->id]);

        return $accounts;
    }

    /** The account mail goes out from when nothing else names one. */
    public function primaryMailAccount(User $user): ?Account
    {
        return $this->mailAccounts($user)[0] ?? null;
    }

    /**
     * Every owner account of this user, with what it holds, keyed by account
     * id: the mail accounts, then the connections, then `local`.
     *
     * @return array<string, Holdings>
     */
    public function holdings(User $user): array
    {
        /** @var array<string, Holdings> $holdings */
        $holdings = [];

        foreach ($this->mailAccounts($user) as $account) {
            $owner = Owner::mail($account);
            $holdings[$owner->id()] = new Holdings($owner);
        }

        $connections = [];

        foreach ($this->calendars->findForUser($user) as $calendar) {
            $this->holder($holdings, $connections, Owner::of($calendar))->calendars = true;
        }

        foreach ($this->taskLists->findForUser($user) as $list) {
            $this->holder($holdings, $connections, Owner::of($list))->tasks = true;
        }

        foreach ($this->addressBooks->findForUser($user) as $book) {
            $this->holder($holdings, $connections, Owner::of($book))->contacts = true;
        }

        // The shared mailboxes' collections (#1073), under each mailbox's
        // account: the owner's calendars, lists and books on it.
        $shared = [];

        foreach ($this->sharedMailAccounts($user) as $entry) {
            $account = $entry['account'];

            if (null !== $account->usr) {
                $shared[(string) $account->id] = new Holdings(Owner::shared($account, $account->usr, $entry['rights']->mayOrganize()));
            }
        }

        if ([] !== $shared) {
            $ids = array_map(intval(...), array_keys($shared));

            foreach ($this->calendars->findForSharedAccounts($ids) as $calendar) {
                $shared[(string) $calendar->account?->id]->calendars = true;
            }

            foreach ($this->taskLists->findForSharedAccounts($ids) as $list) {
                $shared[(string) $list->account?->id]->tasks = true;
            }

            foreach ($this->addressBooks->findForSharedAccounts($ids) as $book) {
                $shared[(string) $book->account?->id]->contacts = true;
            }
        }

        // In the order they were connected, which is how the settings page
        // lists them too.
        ksort($connections, SORT_NATURAL);

        $local = new Holdings(Owner::local());
        $local->calendars = true;
        $local->tasks = true;
        $local->contacts = true;

        return $holdings + $connections + [Owner::LOCAL => $local] + $shared;
    }

    /**
     * The session-level state string (RFC 8620 §2): a digest of which
     * accounts there are and what each holds. It moves when a mail account or
     * a connection with calendars, lists or books comes or goes, or an account
     * gains or loses one of the three, which is a client's signal to fetch the
     * Session again and find the accounts it has to read.
     */
    public function sessionState(User $user): string
    {
        $parts = [];

        foreach ($this->holdings($user) as $id => $held) {
            $parts[] = sprintf('%s:%d%d%d', $id, (int) $held->calendars, (int) $held->tasks, (int) $held->contacts);
        }

        // A share given, taken away or changed is a new Session (#1068): the
        // client reads it again and finds the account, or loses it.
        foreach ($this->sharedMailAccounts($user) as $entry) {
            $rights  = $entry['rights'];
            $parts[] = sprintf(
                's%d:%s:%s:%d:%s',
                (int) $entry['account']->id,
                null === $rights->mail ? '-' : $rights->mail->value,
                $rights->sendMode()->value,
                (int) $rights->manage,
                implode(',', $rights->addresses ?? ['*']),
            );
        }

        sort($parts);

        return substr(hash('xxh128', implode('|', $parts)), 0, 16);
    }

    /**
     * The ids of the task lists in one account.
     *
     * @return list<int>
     */
    public function taskListIdsOf(User $user, Owner $owner): array
    {
        $ids = [];

        foreach ($this->taskLists->findForUser($user) as $list) {
            if (true === $owner->owns($list)) {
                $ids[] = (int) $list->id;
            }
        }

        return $ids;
    }

    /**
     * Each of the user's task lists' account, by list id.
     *
     * @return array<string, string>
     */
    public function taskListOwners(User $user): array
    {
        $owners = [];

        foreach ($this->taskLists->findForUser($user) as $list) {
            $owners[(string) $list->id] = Owner::of($list)->id();
        }

        return $owners;
    }

    /**
     * The owner an accountId names.
     *
     * Unknown and foreign ids are alike "accountNotFound": a stranger's
     * connection id has to read the same as one that never existed.
     */
    public function resolve(User $user, mixed $accountId): Owner
    {
        if (false === is_string($accountId) || '' === $accountId) {
            throw new MethodException('invalidArguments', 'A string "accountId" is required.');
        }

        if (Owner::LOCAL === $accountId) {
            return Owner::local();
        }

        if (1 === preg_match('/^' . Owner::CONNECTION_PREFIX . '([1-9]\d*)$/', $accountId, $match)) {
            $integration = $this->integrations->findOneForUser($user, (int) $match[1]);

            if (null !== $integration) {
                return Owner::connection($integration);
            }
        }

        foreach ($user->accounts as $account) {
            if ((string) $account->id === $accountId) {
                return Owner::mail($account);
            }
        }

        // A mailbox shared with them (#1073): its collections, as its owner's.
        foreach ($this->sharedMailAccounts($user) as $entry) {
            $account = $entry['account'];

            if ((string) $account->id === $accountId && null !== $account->usr) {
                return Owner::shared($account, $account->usr, $entry['rights']->mayOrganize());
            }
        }

        throw new MethodException('accountNotFound', sprintf('No account "%s" for this user.', $accountId));
    }

    /**
     * @param array<string, Holdings> $holdings
     * @param array<string, Holdings> $connections
     */
    private function holder(array &$holdings, array &$connections, Owner $owner): Holdings
    {
        $id = $owner->id();

        if (true === $owner->isLocal()) {
            // Always listed, and always holding all three; see holdings().
            return new Holdings($owner);
        }

        if (true === isset($holdings[$id])) {
            return $holdings[$id];
        }

        // A collection whose mail account is gone is cascaded away with it, so
        // anything not already listed here is a connection.
        return $connections[$id] ??= new Holdings($owner);
    }
}
