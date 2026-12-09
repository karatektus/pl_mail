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

    public function __construct(
        private readonly AccountAccessRepository $rows,
    ) {
    }

    public function reset(): void
    {
        $this->rights = [];
        $this->shared = [];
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

        foreach ($this->rows->findAllReaching($user) as $row) {
            $id = (int) $row->account->id;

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
