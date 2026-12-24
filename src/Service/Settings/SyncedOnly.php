<?php

declare(strict_types=1);

namespace App\Service\Settings;

use App\Domain\DTO\Settings\SyncedOnlyState;
use App\Entity\Calendar\BookingPage;
use App\Entity\Calendar\Calendar;
use App\Entity\User\User;
use App\Repository\AddressBook\AddressBook\AddressBookRepository;
use App\Repository\Calendar\BookingPage\BookingPageRepository;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Repository\Calendar\CalendarEvent\CalendarEventRepository;
use App\Repository\Contacts\Contact\ContactRepository;

/**
 * Switching plMail's own calendars, or its own address book, off as places for
 * new entries (#912).
 *
 * Only the switch is here: what it needs before it may go on, and what the
 * cards say about it. Refusing a write is each writer's, through
 * Calendar::isClosedToNewEvents() and ContactManager::create().
 */
final readonly class SyncedOnly
{
    public function __construct(
        private CalendarRepository      $calendars,
        private CalendarEventRepository $events,
        private BookingPageRepository   $bookingPages,
        private AddressBookRepository   $books,
        private ContactRepository       $contacts,
    ) {
    }

    public function calendars(User $user): SyncedOnlyState
    {
        $all = $this->calendars->findForUser($user);

        $synced = array_values(array_filter(
            $all,
            static fn (Calendar $calendar): bool => true === $calendar->isSynced() && false === $calendar->isReadOnly,
        ));

        return new SyncedOnlyState(
            on:           $user->syncedCalendarsOnly,
            destinations: $synced,
            needsDefault: false === array_any($synced, static fn (Calendar $calendar): bool => true === $calendar->isDefault),
            kept:         $this->events->countLocalForUser($user),
            bookingPages: array_values(array_filter(
                $this->bookingPages->findForUser($user),
                static fn (BookingPage $page): bool => false === $page->calendar->isSynced(),
            )),
        );
    }

    public function contacts(User $user): SyncedOnlyState
    {
        return new SyncedOnlyState(
            on:           $user->syncedContactsOnly,
            destinations: $this->books->findWritableForUser($user),
            needsDefault: false,
            kept:         $this->contacts->countForUser($user, null, 'local'),
        );
    }

    /**
     * Turns local calendars off as a destination, with $defaultId as the
     * calendar new events land on from now on. It is needed only when the
     * present default does not sync, and then has to be given: which calendar
     * takes its place is not this method's to pick.
     *
     * @return bool whether it was turned on
     */
    public function turnOnForCalendars(User $user, int $defaultId): bool
    {
        $state = $this->calendars($user);

        if (false === $state->canTurnOn()) {
            return false;
        }

        if (true === $state->needsDefault) {
            $default = array_find(
                $state->destinations,
                static fn (object $calendar): bool => $calendar instanceof Calendar && $calendar->id === $defaultId,
            );

            if (false === $default instanceof Calendar) {
                return false;
            }

            foreach ($this->calendars->findForUser($user) as $calendar) {
                $calendar->isDefault = $calendar === $default;
            }

            // A default nobody can see is a default whose events nobody can see.
            $default->isVisible = true;
        }

        $user->syncedCalendarsOnly = true;

        return true;
    }

    /** @return bool whether it was turned on */
    public function turnOnForContacts(User $user): bool
    {
        if (false === $this->contacts($user)->canTurnOn()) {
            return false;
        }

        $user->syncedContactsOnly = true;

        return true;
    }
}
