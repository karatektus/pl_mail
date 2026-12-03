<?php

declare(strict_types=1);

namespace App\Jmap\Account;

/**
 * What one owner account holds, which decides the capabilities the Session
 * lists on it: an account that offers calendars holds at least one.
 */
final class Holdings
{
    public bool $calendars = false;
    public bool $tasks = false;
    public bool $contacts = false;

    public function __construct(
        public readonly Owner $owner,
    ) {
    }

    public function holdsAnything(): bool
    {
        return $this->calendars || $this->tasks || $this->contacts;
    }
}
