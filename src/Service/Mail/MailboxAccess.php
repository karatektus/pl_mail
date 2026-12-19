<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who may do what with a mailbox (#597): the one reader of access rows.
 *
 * The owner may do everything, always. Anybody else gets the sum of their own
 * row and their groups' rows — and nothing while team features are off, so
 * the switch pauses every share at once and a paused share is really gone,
 * not just out of sight. The repository folds the switch and the group
 * membership into its one statement.
 *
 * Answers are kept for one request only (reset() between worker requests), so
 * a right taken away holds from the next request on.
 */
final class MailboxAccess implements ResetInterface
{
    /** @var array<string, MailboxRights> */
    private array $rights = [];

    /** @var array<int, list<array{account: Account, rights: MailboxRights}>> */
    private array $shared = [];

    /** @var array<int, array<int, true>> user id => the ids of their own mailboxes that are shared */
    private array $ownShared = [];

    /** @var array<int, array<int, MailboxRights>> account id => member id => their rights */
    private array $members = [];

    public function __construct(
        private readonly AccountAccessRepository $rows,
    ) {
    }

    public function reset(): void
    {
        $this->rights    = [];
        $this->shared    = [];
        $this->ownShared = [];
        $this->members   = [];
    }

    /**
     * Everybody a mailbox's access rows reach, with what they may do, by user
     * id — not its owner. One read per mailbox per request (#1051).
     *
     * @return array<int, MailboxRights>
     */
    public function membersOf(Account $account): array
    {
        if (null === $account->id) {
            return [];
        }

        if (isset($this->members[$account->id])) {
            return $this->members[$account->id];
        }

        $members = [];

        foreach ($this->rows->findWithMembers($account) as ['row' => $row, 'member' => $member]) {
            if ($member === $account->usr?->id) {
                continue;
            }

            $members[$member] = ($members[$member] ?? MailboxRights::none())->with($row->rights());
        }

        return $this->members[$account->id] = $members;
    }

    /**
     * Whether a person may be given a conversation of this mailbox (#1051):
     * its owner, or a member who may send from it. Also what tells a
     * conversation its assignee has lost access.
     */
    public function mayBeAssigned(User $user, Account $account): bool
    {
        // An organisation mailbox's holder (#1092) is nobody to give work to.
        if (true === $user->mailboxHolder) {
            return false;
        }

        if (null !== $user->id && $user->id === $account->usr?->id) {
            return true;
        }

        return null !== $user->id && true === ($this->membersOf($account)[$user->id] ?? null)?->maySend();
    }

    /**
     * Whether a mailbox is shared right now, as the person looking at it sees
     * it: at least one access row, team features on. What decides whether
     * they are shown who answered, who is on a conversation and who is
     * reading it (#980) — the owner as well as the members.
     *
     * Free once sharedWith() has run for them, which every page with a
     * sidebar does: a mailbox of somebody else's is shared with them exactly
     * when they may read it, and their own come back in the same read.
     */
    public function isSharedFor(mixed $reader, Account $account): bool
    {
        if (null === $account->id) {
            return false;
        }

        if (!$reader instanceof User || null === $reader->id) {
            return [] !== $this->rows->findSharedAmong([$account->id]);
        }

        if ($account->usr?->id !== $reader->id) {
            return $this->rightsFor($reader, $account)->isShared();
        }

        $this->sharedWith($reader);

        return isset($this->ownShared[$reader->id][$account->id]);
    }

    /**
     * Whether this person may report a conversation in the mailbox as spam
     * (#1096): its owner, or in an organisation mailbox anyone who may
     * organize its mail — they can move it to Spam by hand already. In a
     * mailbox somebody owns, Spam and the filter are the owner's.
     */
    public function mayReportSpam(User $user, Account $account): bool
    {
        $rights = $this->rightsFor($user, $account);

        return true === $rights->owner
            || (true === $account->isOrganisation && true === $rights->mayOrganize());
    }

    /**
     * Whether reporting may also write the filter that catches the sender's
     * next mail (#1096): the owner's own filter, or in an organisation
     * mailbox the mailbox's rule, which only Manage changes.
     */
    public function mayFilterSpam(User $user, Account $account): bool
    {
        $rights = $this->rightsFor($user, $account);

        return true === $rights->owner
            || (true === $account->isOrganisation && true === $rights->mayManage());
    }

    public function rightsFor(User $user, Account $account): MailboxRights
    {
        if (null !== $account->usr && $account->usr === $user) {
            return MailboxRights::owner();
        }

        if (null === $user->id || null === $account->id) {
            return MailboxRights::none();
        }

        $key = $user->id . ':' . $account->id;

        if (isset($this->rights[$key])) {
            return $this->rights[$key];
        }

        $rights = MailboxRights::none();

        foreach ($this->rows->findReaching($account, $user) as $row) {
            $rights = $rights->with($row->rights());
        }

        return $this->rights[$key] = $rights;
    }

    /**
     * What to draw for whoever is reading (#597): their rights, or the
     * owner's when nobody is signed in — a row rendered outside a request (a
     * test, a worker) has no reader to narrow it for, and every route checks
     * the real person again. Drawing only; never a guard.
     */
    public function rightsForReader(mixed $reader, Account $account): MailboxRights
    {
        return $reader instanceof User ? $this->rightsFor($reader, $account) : MailboxRights::owner();
    }

    /**
     * The mailboxes shared with a person that they may read, with their
     * rights, in the owners' order. Never their own.
     *
     * @return list<array{account: Account, rights: MailboxRights}>
     */
    public function sharedWith(User $user): array
    {
        if (null === $user->id) {
            return [];
        }

        if (isset($this->shared[$user->id])) {
            return $this->shared[$user->id];
        }

        /** @var array<int, array{account: Account, rights: MailboxRights}> $byAccount */
        $byAccount = [];

        $this->ownShared[$user->id] = [];

        foreach ($this->rows->findAllReachingOrOwned($user) as $row) {
            $id = (int) $row->account->id;

            if ($row->account->usr?->id === $user->id) {
                $this->ownShared[$user->id][$id] = true;

                continue;
            }

            $byAccount[$id] = [
                'account' => $row->account,
                'rights'  => ($byAccount[$id]['rights'] ?? MailboxRights::none())->with($row->rights()),
            ];
        }

        $shared = array_values(array_filter($byAccount, static fn (array $entry): bool => $entry['rights']->mayRead()));

        foreach ($shared as $entry) {
            $this->rights[$user->id . ':' . $entry['account']->id] = $entry['rights'];
        }

        return $this->shared[$user->id] = $shared;
    }

    /**
     * Ids of the mailboxes shared with a person, for queries.
     *
     * @return list<int>
     */
    public function sharedIdsFor(User $user): array
    {
        return array_map(static fn (array $entry): int => (int) $entry['account']->id, $this->sharedWith($user));
    }
}
