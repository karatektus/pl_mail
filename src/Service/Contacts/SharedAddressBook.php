<?php

declare(strict_types=1);

namespace App\Service\Contacts;

use App\Entity\AddressBook\AddressBook;
use App\Entity\Mail\Account;

/** One shared mailbox's address book as one member sees it (#1027). */
final readonly class SharedAddressBook
{
    public function __construct(
        public AddressBook $book,
        public Account     $mailbox,
        public bool        $editable,
    ) {
    }
}
