<?php

declare(strict_types=1);

namespace App\Domain\DTO\Settings;

use App\Entity\AddressBook\AddressBook;
use App\Entity\Calendar\BookingPage;
use App\Entity\Calendar\Calendar;

/**
 * What a "synced only" card in the settings shows (#912), for calendars or for
 * contacts, and whether its switch may be turned on now.
 */
final readonly class SyncedOnlyState
{
    /**
     * @param list<Calendar>|list<AddressBook> $destinations what new entries could go to instead
     * @param bool                             $needsDefault whether new events have no chosen calendar that syncs
     * @param int                              $kept         how many local entries stay where they are
     * @param list<BookingPage>                $bookingPages the ones putting bookings on a local calendar
     */
    public function __construct(
        public bool  $on,
        public array $destinations,
        public bool  $needsDefault,
        public int   $kept,
        public array $bookingPages = [],
    ) {
    }

    /**
     * Not without somewhere to go instead, which would only make every save
     * fail. Not while a booking page files locally either: it would stop taking
     * bookings, and nobody but the person trying to book would find out.
     */
    public function canTurnOn(): bool
    {
        return [] !== $this->destinations && [] === $this->bookingPages;
    }
}
