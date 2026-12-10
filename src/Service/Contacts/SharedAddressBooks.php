<?php

declare(strict_types=1);

namespace App\Service\Contacts;

use App\Entity\AddressBook\AddressBook;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\AddressBook\AddressBook\AddressBookRepository;
use App\Service\Mail\MailboxAccess;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The address books a person reaches through mailboxes shared with them
 * (#1027), as SharedTaskLists does for task lists: a shared mailbox's books
 * are those whose account is the mailbox and whose owner is its owner. Read
 * opens their contacts; Organize changes them. Nothing while team features
 * are off.
 *
 * Per request, like MailboxAccess.
 */
final class SharedAddressBooks implements ResetInterface
{
    /** @var array<int, list<SharedAddressBook>> */
    private array $byUser = [];

    public function __construct(
        private readonly MailboxAccess         $access,
        private readonly AddressBookRepository $books,
    ) {
    }

    public function reset(): void
    {
        $this->byUser = [];
    }

    /** @return list<SharedAddressBook> */
    public function all(User $user): array
    {
        if (null === $user->id) {
            return [];
        }

        if (isset($this->byUser[$user->id])) {
            return $this->byUser[$user->id];
        }

        $rights = [];

        foreach ($this->access->sharedWith($user) as $entry) {
            $rights[(int) $entry['account']->id] = $entry['rights'];
        }

        $shared = [];

        foreach ($this->books->findForSharedAccounts(array_keys($rights)) as $book) {
            /** @var Account $account findForSharedAccounts() joins it */
            $account  = $book->account;
            $shared[] = new SharedAddressBook(
                $book,
                $account,
                $rights[(int) $account->id]->mayOrganize() && false === $book->isReadOnly,
            );
        }

        return $this->byUser[$user->id] = $shared;
    }

    /**
     * The books a member may put a new contact in.
     *
     * @return list<AddressBook>
     */
    public function writable(User $user): array
    {
        return array_values(array_map(
            static fn (SharedAddressBook $shared): AddressBook => $shared->book,
            array_filter($this->all($user), static fn (SharedAddressBook $shared): bool => $shared->editable),
        ));
    }

    public function find(User $user, int $bookId): ?SharedAddressBook
    {
        foreach ($this->all($user) as $shared) {
            if ((int) $shared->book->id === $bookId) {
                return $shared;
            }
        }

        return null;
    }

    public function mayRead(User $user, AddressBook $book): bool
    {
        return null !== $book->id && null !== $this->find($user, $book->id);
    }

    public function mayEdit(User $user, AddressBook $book): bool
    {
        return null !== $book->id && true === $this->find($user, $book->id)?->editable;
    }
}
