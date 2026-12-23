<?php

declare(strict_types=1);

namespace App\Tests\Service\Calendar;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Service\Calendar\CalendarTimeResolver;
use App\Service\User\UserTimezoneResolver;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Getting a calendar's zone wrong does not look like an error — it moves every
 * event by the local UTC offset and leaves a page that reads as if it worked.
 * These pin the places that decision is made.
 */
final class CalendarTimeResolverTest extends TestCase
{
    /**
     * A calendar with a zone picked writes new events in it. Differs from the
     * install default and the user's, so nothing but the calendar can have
     * produced it.
     */
    public function testANewEventStartsInTheDefaultCalendarsPickedZone(): void
    {
        $user           = new User();
        $user->timezone = 'Europe/Paris';

        self::assertSame('America/New_York', $this->resolver('America/New_York')->newEventZone($user)->getName());
    }

    /** And one that follows plMail writes them in its owner's. */
    public function testANewEventOnAFollowingCalendarStartsInTheOwnersZone(): void
    {
        $user           = new User();
        $user->timezone = 'Europe/Paris';
        $calendar       = new Calendar();
        $calendar->usr  = $user;

        self::assertSame('Europe/Paris', $this->resolverFor($calendar)->newEventZone($user)->getName());
    }

    /**
     * "Follow plMail" is resolved when it is asked, not when the calendar was
     * made — the copy taken at creation is what #343 was.
     */
    public function testAFollowingCalendarTracksAChangeToTheOwnersZone(): void
    {
        $user           = new User();
        $user->timezone = 'Europe/Paris';
        $calendar       = new Calendar();
        $calendar->usr  = $user;
        $resolver       = $this->resolverFor($calendar);

        self::assertSame('Europe/Paris', $resolver->calendarZone($calendar)->getName());

        $user->timezone = 'Asia/Tokyo';

        self::assertSame('Asia/Tokyo', $resolver->calendarZone($calendar)->getName());
    }

    /**
     * **No default calendar falls back to the USER, never to the process.**
     *
     * The flag is per-user and nothing re-asserts it, so an account reaches this
     * state by ordinary means: a default calendar deleted, or one provisioned
     * before the flag existed. This method used to answer
     * `date_default_timezone_get()` there, which frankenphp/conf.d/10-app.ini
     * pins to UTC — so every such account had its whole calendar drawn on a
     * clock two hours off the one it was labelled with. The current-time line
     * sat at the UTC minute over a gutter running 00:00–23:00 by hour index, and
     * a new event was proposed at the next full UTC hour, which for a Berlin
     * user in summer is a slot already an hour past.
     *
     * Asserted as "not UTC" as well as "the user's", because UTC is exactly the
     * wrong answer that looks like a right one.
     */
    public function testAnAccountWithNoDefaultCalendarIsReadInTheUsersOwnZone(): void
    {
        $zone = $this->resolverFor(null, 'Europe/Berlin')->zoneFor(new User());

        self::assertSame('Europe/Berlin', $zone->getName());
        self::assertNotSame('UTC', $zone->getName());
    }

    /**
     * **A mirrored calendar's zone is the remote account's, never the reader's.**
     *
     * Subscribing copies the zone Google (or the CalDAV server) holds for the
     * calendar, and that is routinely UTC for a shared one. When such a calendar
     * was the default, the whole page was drawn on its clock: an 11:30 Europe/Paris
     * appointment, stored correctly as 09:30 UTC, was printed as 09:30. Read in
     * the user's own zone it is 11:30.
     *
     * The calendar here is UTC and the install default is Berlin, so the answer
     * can only be the user's if the calendar's zone was ignored — and the
     * companion below fails the other way, if the calendar's zone is ignored
     * for a local calendar too.
     */
    public function testAMirroredDefaultCalendarIsReadInTheUsersZoneNotTheRemotes(): void
    {
        $user           = new User();
        $user->timezone = 'Europe/Paris';

        $zone = $this->resolverFor($this->mirror('UTC'), 'Europe/Berlin')->zoneFor($user);

        self::assertSame('Europe/Paris', $zone->getName());

        // The appointment from the report: 09:30 UTC is 11:30 on the wall clock.
        $startsAt = new DateTimeImmutable('2026-10-14 09:30:00', new DateTimeZone('UTC'));

        self::assertSame('11:30', $startsAt->setTimezone($zone)->format('H:i'));
    }

    /** With no zone chosen on the profile it is the install's, still not the remote's. */
    public function testAMirroredDefaultCalendarFallsBackToTheInstallsZoneForAUserWithNoPreference(): void
    {
        $zone = $this->resolverFor($this->mirror('UTC'), 'Europe/Berlin')->zoneFor(new User());

        self::assertSame('Europe/Berlin', $zone->getName());
    }

    /**
     * **Nor does a local calendar's zone move the page (#343).** It used to:
     * every local calendar carried a copy of its owner's zone from the day it
     * was made, the page was drawn in that copy, and a user who later changed
     * theirs had a header clock and a calendar grid that disagreed. A picked
     * zone decides how new events are written — see the tests above — and the
     * page stays on the reader's clock.
     */
    public function testALocalDefaultCalendarsZoneDoesNotMoveThePage(): void
    {
        $local           = new Calendar();
        $local->timeZone = 'America/New_York';

        $user           = new User();
        $user->timezone = 'Europe/Paris';

        self::assertSame(
            'Europe/Paris',
            $this->resolverFor($local, 'Europe/Berlin')->zoneFor($user)->getName(),
        );
    }

    /** And it follows the install's configured default rather than a constant. */
    public function testTheFallbackFollowsTheInstallsConfiguredZone(): void
    {
        self::assertSame(
            'America/New_York',
            $this->resolverFor(null, 'America/New_York')->zoneFor(new User())->getName(),
        );
    }

    /**
     * A calendar stored with a zone PHP does not recognise — hand-edited, or
     * imported from a client with its own vocabulary — must not take the page
     * down with it.
     */
    public function testAnUnknownZoneNameFallsBackToUtcRatherThanThrowing(): void
    {
        $calendar           = new Calendar();
        $calendar->timeZone = 'Mars/Olympus_Mons';

        self::assertSame('UTC', $this->resolverFor($calendar)->calendarZone($calendar)->getName());
        self::assertSame('UTC', $this->resolver(null)->safeZone('')->getName());
    }

    /**
     * An event carries its own zone because a meeting booked in Berlin stays a
     * Berlin meeting wherever it is later read.
     */
    public function testAnEventIsReadInItsOwnZoneWhenItHasOne(): void
    {
        $resolver = $this->resolver('Europe/Berlin');

        $event = new CalendarEvent();
        $event->timeZone = 'America/New_York';

        self::assertSame('America/New_York', $resolver->eventZone($event, new User())->getName());
    }

    /** iCalendar's `Z`, which is how most invitations are written. */
    public function testAnEventInUtcIsReadOnTheUsersClock(): void
    {
        $resolver = $this->resolver('Europe/Berlin');

        $event           = new CalendarEvent();
        $event->timeZone = 'UTC';

        self::assertSame('Europe/Berlin', $resolver->eventZone($event, new User())->getName());
    }

    /** Nine o'clock with no zone says nine to a reader anywhere (#1133). */
    public function testAnEventWithNoZoneIsReadOnTheClockItWasPutOn(): void
    {
        $resolver = $this->resolver('Asia/Tokyo');

        $event               = new CalendarEvent();
        $event->floatingZone = 'Europe/Berlin';

        self::assertSame('Europe/Berlin', $resolver->eventZone($event, new User())->getName());
    }

    /**
     * The exception to the line above, and the bug it caused: an all-day event
     * also has no zone, and it does not have one *on purpose*. It is floating —
     * a wall date at midnight, the same day everywhere — which is how
     * RecurrenceMaterialiser expands it. Falling back to the calendar's zone
     * here read midnight UTC as an instant and rendered it two hours later, so
     * every all-day invitation a Berlin user received opened in the editor
     * reading "02:00 – 02:00". West of UTC it moves onto the day before.
     */
    public function testAnAllDayEventIsFloatingAndReadsInUtc(): void
    {
        $resolver = $this->resolver('Europe/Berlin');

        $event           = new CalendarEvent();
        $event->isAllDay = true;

        self::assertSame('UTC', $resolver->eventZone($event, new User())->getName());
    }

    /**
     * And it wins over a zone the row happens to carry. Some sources stamp one
     * on an all-day event anyway; honouring it would move the event by that
     * zone's offset for no gain, since a floating date has no instant to
     * translate.
     */
    public function testAnAllDayEventIgnoresAZoneItWasStoredWith(): void
    {
        $event           = new CalendarEvent();
        $event->isAllDay = true;
        $event->timeZone = 'America/New_York';

        self::assertSame('UTC', $this->resolver('Europe/Berlin')->eventZone($event, new User())->getName());
    }

    /**
     * The date in a route segment is a day, not an instant: it has to start at
     * local midnight, or a week view anchored on it renders the wrong week for
     * anyone east of UTC.
     */
    public function testARouteDateBecomesLocalMidnight(): void
    {
        $parsed = $this->resolver(null)->parseDate('2026-03-14', new DateTimeZone('Europe/Berlin'));

        self::assertNotNull($parsed);
        self::assertSame('2026-03-14 00:00:00 Europe/Berlin', $parsed->format('Y-m-d H:i:s e'));
    }

    /**
     * A form field is wall time, so the same digits are different instants in
     * different zones. This fails if the zone is ever dropped on the way in.
     */
    public function testAFormValueIsReadAsWallTimeInTheGivenZone(): void
    {
        $resolver = $this->resolver(null);

        $berlin = $resolver->parseDateTime('2026-03-14T09:00', new DateTimeZone('Europe/Berlin'));
        $utc    = $resolver->parseDateTime('2026-03-14T09:00', new DateTimeZone('UTC'));

        self::assertNotNull($berlin);
        self::assertNotNull($utc);
        self::assertNotSame($berlin->getTimestamp(), $utc->getTimestamp());
        self::assertSame('09:00', $berlin->format('H:i'));
    }

    /**
     * Everything parsed here arrives from a request, so unusable input is an
     * answer of "nothing" the caller can refuse — never an exception.
     */
    public function testUnusableInputIsNullSoTheCallerCanRefuseIt(): void
    {
        $resolver = $this->resolver(null);
        $zone     = new DateTimeZone('UTC');

        self::assertNull($resolver->parseDateTime('', $zone));
        self::assertNull($resolver->parseDateTime('not a date', $zone));
        self::assertNull($resolver->parseDate('14/03/2026', $zone));
    }

    /** A calendar that mirrors a remote one, carrying the zone the remote reported. */
    private function mirror(string $zone): Calendar
    {
        $calendar           = new Calendar();
        $calendar->role     = CalendarRole::Remote;
        $calendar->remoteId = 'family@group.calendar.google.com';
        $calendar->timeZone = $zone;

        return $calendar;
    }

    /**
     * @param string|null $calendarZone null leaves the calendar following
     *                                  plMail, with no owner set — so it
     *                                  answers the install default
     */
    private function resolver(?string $calendarZone): CalendarTimeResolver
    {
        $calendar = new Calendar();

        if (null !== $calendarZone) {
            $calendar->timeZone = $calendarZone;
        }

        return $this->resolverFor($calendar);
    }

    /**
     * @param Calendar|null $calendar what findDefaultForUser() answers — null
     *                                for an account that has no default one
     */
    private function resolverFor(?Calendar $calendar, string $installDefault = 'Europe/Berlin'): CalendarTimeResolver
    {
        $calendars = $this->createStub(CalendarRepository::class);
        $calendars->method('findDefaultForUser')->willReturn($calendar);

        return new CalendarTimeResolver($calendars, new UserTimezoneResolver($installDefault));
    }
}
