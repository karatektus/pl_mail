<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\User\User;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * How each member keeps the mailboxes shared with them (#1000): what they
 * call one, its colour, its place in their sidebar, whether they hide it and
 * which of their own inboxes lists it.
 *
 * Read once per request and person, and only by somebody who has a shared
 * mailbox: everybody else never reaches the query. A mailbox the
 * administrator made always visible is never hidden, whatever the row says,
 * so turning that on brings it back without touching anybody's choices.
 */
final class SharedMailboxPreferences implements ResetInterface
{
    /** @var array<int, array<int, SharedMailboxPreference>> user id => (account id => row) */
    private array $rows = [];

    public function __construct(
        private readonly SharedMailboxPreferenceRepository $repository,
        private readonly MailboxAccess                     $access,
        private readonly EntityManagerInterface            $em,
    ) {
    }

    public function reset(): void
    {
        $this->rows = [];
    }

    /**
     * Every mailbox shared with the person, hidden ones too, in their order:
     * their own arrangement first, the owners' order where they made none.
     *
     * @return list<array{account: Account, rights: MailboxRights, preference: SharedMailboxPreference, hidden: bool}>
     */
    public function listed(User $user): array
    {
        $shared = $this->access->sharedWith($user);

        if ([] === $shared) {
            return [];
        }

        $entries = [];

        foreach ($shared as $position => $entry) {
            $preference = $this->of($user, $entry['account']);

            $entries[] = [
                'account'    => $entry['account'],
                'rights'     => $entry['rights'],
                'preference' => $preference,
                'hidden'     => $preference->hidden && false === $entry['rights']->alwaysVisible,
                'position'   => $position,
            ];
        }

        usort($entries, static fn (array $a, array $b): int => [$a['preference']->sortOrder, $a['position']] <=> [$b['preference']->sortOrder, $b['position']]);

        return array_map(static fn (array $entry): array => [
            'account'    => $entry['account'],
            'rights'     => $entry['rights'],
            'preference' => $entry['preference'],
            'hidden'     => $entry['hidden'],
        ], $entries);
    }

    /**
     * The shared mailboxes the person did not hide, for their sidebar.
     *
     * @return list<Account>
     */
    public function shown(User $user): array
    {
        return array_values(array_map(
            static fn (array $entry): Account => $entry['account'],
            array_filter($this->listed($user), static fn (array $entry): bool => false === $entry['hidden']),
        ));
    }

    /**
     * Ids of the shared mailboxes the person put in one of their inboxes, or in
     * the one given. Hidden ones are in none.
     *
     * @return list<int>
     */
    public function placed(User $user, ?UnifiedInbox $inbox = null): array
    {
        $ids = [];

        foreach ($this->listed($user) as $entry) {
            $in = $entry['preference']->inbox;

            if (true === $entry['hidden'] || null === $in) {
                continue;
            }

            if (null === $inbox || $in->id === $inbox->id) {
                $ids[] = (int) $entry['account']->id;
            }
        }

        return $ids;
    }

    /**
     * The person's row for a mailbox, or a new one that is not saved: what no
     * row means.
     */
    public function of(User $user, Account $account): SharedMailboxPreference
    {
        return $this->rowsOf($user)[(int) $account->id] ?? new SharedMailboxPreference($account, $user);
    }

    /**
     * Keep a changed row, or drop it once it says nothing the default does
     * not: a person who undoes every choice leaves no row behind.
     */
    public function save(SharedMailboxPreference $preference): void
    {
        if (true === $preference->isDefault() && 0 === $preference->sortOrder) {
            if (null !== $preference->id) {
                $this->em->remove($preference);
            }
        } else {
            $this->em->persist($preference);
        }

        $this->em->flush();
        unset($this->rows[(int) $preference->usr->id]);
    }

    /**
     * The order of the person's Shared mailboxes section, the whole of it.
     * Ids that are not shared with them are ignored; any left out keep their
     * order at the end.
     *
     * @param list<int> $ids
     */
    public function arrange(User $user, array $ids): void
    {
        $byId = [];

        foreach ($this->listed($user) as $entry) {
            $byId[(int) $entry['account']->id] = $entry['preference'];
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }

        foreach ([...$ordered, ...array_values($byId)] as $position => $preference) {
            $preference->sortOrder = $position + 1;
            $this->em->persist($preference);
        }

        $this->em->flush();
        unset($this->rows[(int) $user->id]);
    }

    /** @return array<int, SharedMailboxPreference> */
    private function rowsOf(User $user): array
    {
        return $this->rows[(int) $user->id] ??= $this->repository->findForUser($user);
    }
}
