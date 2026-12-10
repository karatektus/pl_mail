<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\AddressBook\AddressBook;
use App\Entity\Contacts\Contact;
use App\Entity\User\User;
use App\Security\Voter\ContactVoter;
use App\Service\Contacts\SharedAddressBook;
use App\Service\Contacts\SharedAddressBooks;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `shared_address_book(book)`: the shared mailbox an address book reaches the
 * reader through (#1027), or null for their own. `contact_locked(contact)`:
 * whether the reader may not change a contact — a read-only book, or a shared
 * mailbox's book they may only read. Drawing only; every route checks again.
 */
final class SharedAddressBookExtension extends AbstractExtension
{
    public function __construct(
        private readonly SharedAddressBooks $shared,
        private readonly Security           $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('shared_address_book', $this->sharedBook(...)),
            new TwigFunction('contact_locked', $this->locked(...)),
        ];
    }

    public function sharedBook(?AddressBook $book): ?SharedAddressBook
    {
        $user = $this->security->getUser();

        if (null === $book?->id || false === $user instanceof User || $book->usr === $user) {
            return null;
        }

        return $this->shared->find($user, $book->id);
    }

    public function locked(Contact $contact): bool
    {
        return false === $this->security->isGranted(ContactVoter::EDIT, $contact);
    }
}
