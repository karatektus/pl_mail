<?php

declare(strict_types=1);

namespace App\Service\Calendar;

use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use App\Repository\Calendar\CalendarEvent\CalendarEventRepository;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Keeps events with a time and no zone at that time when the clock changes.
 *
 * Nine o'clock with no zone is nine o'clock wherever its owner is. The views,
 * the reminders and the free/busy reads all work on instants, so it is stored
 * as the instant it means on its calendar's clock (CalendarEvent::$floatingZone).
 * When the owner picks another zone, for themselves or for the calendar, the
 * hour stays and the instant has to follow, or the event would be drawn at the
 * old zone's nine.
 *
 * Does not flush; it joins the caller's unit of work.
 */
final readonly class FloatingEventAnchor
{
    public function __construct(
        private CalendarEventRepository $events,
        private CalendarTimeResolver    $time,
        private RecurrenceMaterialiser  $materialiser,
    ) {
    }

    /** Call it with the new zone already set on the user or the calendar. */
    public function follow(User $user): int
    {
        $moved = 0;

        foreach ($this->events->findFloatingForUser($user) as $event) {
            $moved += true === $this->place($event) ? 1 : 0;
        }

        return $moved;
    }

    private function place(CalendarEvent $event): bool
    {
        if (null === $event->calendar || null === $event->startsAt || null === $event->endsAt) {
            return false;
        }

        $zone = $this->time->calendarZone($event->calendar);

        if ($event->floatingZone === $zone->getName()) {
            return false;
        }

        $utc    = new DateTimeZone('UTC');
        $length = $event->endsAt->getTimestamp() - $event->startsAt->getTimestamp();
        $digits = $event->startsAt->setTimezone($event->localZone())->format('Y-m-d H:i:s');

        // The columns alone. The canonical object holds the digits, and those
        // are what stays.
        $event->startsAt     = new DateTimeImmutable($digits, $zone)->setTimezone($utc);
        $event->endsAt       = $event->startsAt->modify(sprintf('%+d seconds', $length));
        $event->floatingZone = $zone->getName();

        $this->materialiser->materialise($event);

        return true;
    }
}
