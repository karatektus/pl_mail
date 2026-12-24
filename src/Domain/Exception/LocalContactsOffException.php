<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * A new contact named no address book, and its owner has switched plMail's own
 * off (#912).
 *
 * An InvalidArgumentException, so a caller that already turns ContactManager's
 * refusals into an answer, as Contact/set does, answers this one too.
 */
final class LocalContactsOffException extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Contacts kept only in plMail are switched off. Choose a synced address book.');
    }
}
