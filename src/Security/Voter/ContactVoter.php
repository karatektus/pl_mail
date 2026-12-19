<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\AddressBook\AddressBook;
use App\Entity\Contacts\Contact;
use App\Entity\User\User;
use App\Service\Contacts\SharedAddressBooks;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may look at or change a contact (#1027), as TaskVoter does for tasks:
 * the owner both, a member of a shared mailbox with Read the first and with
 * Organize the second, for the contacts in that mailbox's address books. A
 * contact in no book is plMail's own and only ever its owner's. EDIT is about
 * the contacts; the book itself — syncing, renaming, disconnecting — stays
 * its owner's. A read-only book is refused to everybody's EDIT.
 */
final class ContactVoter extends Voter
{
    public const string READ = 'CONTACT_READ';
    public const string EDIT = 'CONTACT_EDIT';

    public function __construct(private readonly SharedAddressBooks $shared)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::READ, self::EDIT], true)
            && ($subject instanceof Contact || $subject instanceof AddressBook);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (false === $user instanceof User) {
            $vote?->addReason('The request is not authenticated as a user.');

            return false;
        }

        $book  = $subject instanceof Contact ? $subject->addressBook : $subject;
        $owner = $subject->usr;

        if (self::EDIT === $attribute && true === $book?->isReadOnly) {
            return false;
        }

        if ($owner === $user) {
            return true;
        }

        // A contact is its book's owner's, whoever wrote it; one that is not,
        // or one in no book, is nobody else's to see.
        if (null === $book || $book->usr !== $owner) {
            return false;
        }

        return self::READ === $attribute
            ? $this->shared->mayRead($user, $book)
            : $this->shared->mayEdit($user, $book);
    }
}
