<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Account;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Entity\Calendar\Calendar;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\Owner;
use App\Jmap\Method\Calendar\CalendarEventChangesMethod;
use App\Jmap\Method\Calendar\CalendarEventGetMethod;
use App\Jmap\Method\Calendar\CalendarEventSetMethod;
use App\Jmap\Method\Calendar\CalendarGetMethod;
use App\Jmap\Protocol\JmapContext;
use App\Service\Calendar\Change\CalendarChangeReader;
use App\Tests\Jmap\Method\Calendar\CalendarMethodTestCase;

/**
 * A calendar is in the account of what owns it, and so is every event on it
 * (pl_mail#923).
 *
 * The bug this replaced: one mail account, "the user's first", served every
 * calendar, and which account was first was whatever order the database
 * returned. A client that kept calendars per account ended up with every
 * calendar once per account it had ever been told was the one.
 */
final class OwnerAccountsTest extends CalendarMethodTestCase
{
    public function testAMailAccountsCalendarIsInThatAccountAndNowhereElse(): void
    {
        $extracted = $this->accountCalendar();
        $own       = $this->seedCalendar('Own');

        self::assertSame([(string) $extracted->id], $this->calendarIds($this->accountIdOfMail()));
        self::assertSame([(string) $own->id], $this->calendarIds(Owner::LOCAL));
    }

    public function testAnEventIsInItsCalendarsAccount(): void
    {
        $event = $this->seedEvent($this->accountCalendar(), 'Flight', $this->baseDay()->setTime(9, 0));

        $local = $this->handle(CalendarEventGetMethod::class, Owner::LOCAL, ['ids' => [(string) $event->id]]);
        $mail  = $this->handle(CalendarEventGetMethod::class, $this->accountIdOfMail(), ['ids' => [(string) $event->id]]);

        self::assertSame([(string) $event->id], $local['notFound']);
        self::assertSame((string) $event->id, $mail['list'][0]['id']);
    }

    /**
     * Moving an event to a calendar of another account takes it out of the one
     * it left: that account's /changes report it destroyed, the other's
     * updated, and a client keeping calendars per account drops one copy and
     * fetches the other.
     */
    public function testAnEventMovedToAnotherAccountIsDestroyedInTheOneItLeft(): void
    {
        $own   = $this->seedCalendar('Own');
        $event = $this->seedEvent($own, 'Dentist', $this->baseDay()->setTime(9, 0));
        $since = self::getContainer()->get(CalendarChangeReader::class)->stateForUser((int) $this->user->id);

        $moved = $this->handle(CalendarEventSetMethod::class, Owner::LOCAL, [
            'update' => [(string) $event->id => ['calendarId' => (string) $this->accountCalendar()->id]],
        ]);

        self::assertArrayHasKey((string) $event->id, $moved['updated']);

        $left    = $this->handle(CalendarEventChangesMethod::class, Owner::LOCAL, ['sinceState' => $since]);
        $arrived = $this->handle(CalendarEventChangesMethod::class, $this->accountIdOfMail(), ['sinceState' => $since]);

        self::assertSame([(string) $event->id], $left['destroyed']);
        self::assertSame([], $left['updated']);
        self::assertSame([(string) $event->id], $arrived['updated']);
        self::assertSame($left['newState'], $arrived['newState'], 'one state for the user, in every account');
    }

    /** A create is answered in the account it was asked in, so it is made there. */
    public function testAnEventIsNotCreatedOnAnotherAccountsCalendar(): void
    {
        $result = $this->handle(CalendarEventSetMethod::class, Owner::LOCAL, ['create' => ['e' => [
            'calendarId' => (string) $this->accountCalendar()->id,
            'title'      => 'Nope',
            'start'      => $this->baseDay()->format('Y-m-d\T09:00:00'),
            'timeZone'   => 'UTC',
            'duration'   => 'PT1H',
        ]]]);

        self::assertSame('invalidProperties', $result['notCreated']['e']['type']);
        self::assertSame(['calendarId'], $result['notCreated']['e']['properties']);
    }

    /**
     * "The first mail account" is the one the user put first, and the same
     * one on every request — not whichever the database returned first.
     */
    public function testTheFirstMailAccountIsTheOneTheUserPutFirst(): void
    {
        $second            = $this->secondAccount();
        $second->sortOrder = -1;
        $this->em->flush();

        $accounts = self::getContainer()->get(JmapAccounts::class);

        self::assertSame($second, $accounts->primaryMailAccount($this->user));
        self::assertSame([$second, $this->account], $accounts->mailAccounts($this->user));
    }

    private function accountCalendar(): Calendar
    {
        $calendar = self::getContainer()->get('doctrine')->getRepository(Calendar::class)
            ->findOneBy(['account' => $this->account, 'role' => CalendarRole::Account]);

        if (null !== $calendar) {
            return $calendar;
        }

        $calendar           = new Calendar();
        $calendar->usr      = $this->user;
        $calendar->account  = $this->account;
        $calendar->name     = 'From mail';
        $calendar->role     = CalendarRole::Account;
        $calendar->timeZone = 'UTC';
        $this->em->persist($calendar);
        $this->em->flush();

        return $calendar;
    }

    private function accountIdOfMail(): string
    {
        return (string) $this->account->id;
    }

    /** @return list<string> */
    private function calendarIds(string $accountId): array
    {
        return array_column($this->handle(CalendarGetMethod::class, $accountId, ['ids' => null])['list'], 'id');
    }

    /**
     * @param class-string         $method
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function handle(string $method, string $accountId, array $arguments): array
    {
        return self::getContainer()->get($method)->handle(['accountId' => $accountId] + $arguments, new JmapContext($this->user));
    }
}
