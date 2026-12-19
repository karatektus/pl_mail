<?php

declare(strict_types=1);

namespace App\Service\Calendar;

use App\Entity\Calendar\Calendar;
use App\Entity\Mail\Account;

/** One shared mailbox calendar as one member sees it (#1020). */
final readonly class SharedCalendar
{
    public function __construct(
        public Calendar $calendar,
        public Account  $mailbox,
        public bool     $editable,
        public bool     $visible,
        public bool     $inSoon = false,
    ) {
    }
}
