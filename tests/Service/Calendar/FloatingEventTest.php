<?php

declare(strict_types=1);

namespace App\Tests\Service\Calendar;

use App\Command\Backfill\FloatingEventUpgradeTask;
use App\Domain\Enum\Calendar\CalendarRole;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use App\Repository\Calendar\CalendarEvent\CalendarEventRepository;
use App\Service\Calendar\CalendarEventWriter;
use App\Service\Calendar\FloatingEventAnchor;
use App\Service\Calendar\Ics\IcsExporter;
use App\Service\Calendar\Ics\IcsImporter;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Nine o'clock with no zone is nine o'clock on the calendar's clock (#1133):
 * in winter and in summer, in a series and its moved instances, in the file it
 * is exported to, and after the clock was changed.
 *
 * What is asserted is the occurrence rows. The grid, the reminders and the
 * free/busy reads have nothing else to go by.
 */
final class FloatingEventTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private IcsImporter $importer;
    private FloatingEventAnchor $anchor;
    private User $user;
    private Calendar $calendar;

    /** A summer the occurrence horizon reaches, and the winter before it. */
    private int $year;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->importer   = $container->get(IcsImporter::class);
        $this->anchor     = $container->get(FloatingEventAnchor::class);
        $this->year       = (int) new DateTimeImmutable('+2 months')->format('Y');

        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = 'floating-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Floating';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $user->timezone  = 'Europe/Berlin';
        $this->em->persist($user);

        // No zone of its own: it follows its owner's.
        $calendar       = new Calendar();
        $calendar->usr  = $user;
        $calendar->name = 'Follows its owner';
        $calendar->role = CalendarRole::Custom;
        $this->em->persist($calendar);
        $this->em->flush();

        $this->user     = $user;
        $this->calendar = $calendar;
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnImportedTimeWithNoZoneIsThatTimeOnTheCalendar(): void
    {
        $event = $this->import(sprintf("DTSTART:%d0704T090000\r\nDTEND:%d0704T101500", $this->year, $this->year));

        self::assertNull($event->timeZone);
        self::assertSame('Europe/Berlin', $event->floatingZone);
        self::assertSame([sprintf('%d-07-04 07:00-08:15', $this->year)], $this->rowsOf($event));
        self::assertSame(sprintf('%d-07-04T09:00:00', $this->year), $event->jscalendar['start']);
        self::assertArrayNotHasKey('timeZone', $event->jscalendar);
    }

    public function testAnImportedInstantStaysThatInstant(): void
    {
        $event = $this->import(sprintf("DTSTART:%d0704T090000Z\r\nDTEND:%d0704T100000Z", $this->year, $this->year));

        self::assertSame('UTC', $event->timeZone);
        self::assertNull($event->floatingZone);
        self::assertSame([sprintf('%d-07-04 09:00-10:00', $this->year)], $this->rowsOf($event));
    }

    public function testASeriesStaysAtItsHourAcrossTheClockChangeAndSoDoesAMovedInstance(): void
    {
        // The clocks go forward on the last Sunday in March, between the
        // second of these and the third.
        $event = $this->importSeries();

        self::assertSame([
            sprintf('%d-03-10 08:00-09:00', $this->year),
            sprintf('%d-03-20 10:00-11:00', $this->year),
            sprintf('%d-04-09 07:00-08:00', $this->year),
        ], $this->rowsOf($event));
    }

    public function testItIsExportedTheWayItCame(): void
    {
        $ics = self::getContainer()->get(IcsExporter::class)->one($this->importSeries());

        self::assertStringContainsString(sprintf("DTSTART:%d0310T090000\r\n", $this->year), $ics);
        self::assertStringContainsString(sprintf("RECURRENCE-ID:%d0320T090000\r\n", $this->year), $ics);
        self::assertStringContainsString(sprintf("DTSTART:%d0320T110000\r\n", $this->year), $ics);
        self::assertStringContainsString(sprintf("EXDATE:%d0330T090000\r\n", $this->year), $ics);
        self::assertStringNotContainsString('TZID', $ics);
    }

    public function testChangingTheZoneKeepsTheHourAndLeavesTheOtherEventsAlone(): void
    {
        $floating = $this->importSeries();
        $instant  = $this->import(sprintf("DTSTART:%d0704T090000Z\r\nDTEND:%d0704T100000Z", $this->year, $this->year), 'instant');
        $allDay   = $this->import(sprintf('DTSTART;VALUE=DATE:%d0705', $this->year), 'day');
        $before   = [$this->rowsOf($instant), $this->rowsOf($allDay)];
        $object   = $floating->jscalendar;

        $this->user->timezone = 'Asia/Tokyo';

        self::assertSame(1, $this->anchor->follow($this->user));
        $this->em->flush();

        // 09:00, 11:00 and 09:00 in Tokyo, which has no summer time.
        self::assertSame([
            sprintf('%d-03-10 00:00-01:00', $this->year),
            sprintf('%d-03-20 02:00-03:00', $this->year),
            sprintf('%d-04-09 00:00-01:00', $this->year),
        ], $this->rowsOf($floating));
        self::assertSame($object, $floating->jscalendar);
        self::assertSame($before, [$this->rowsOf($instant), $this->rowsOf($allDay)]);
        self::assertSame(0, $this->anchor->follow($this->user));
    }

    /** What the apps' events were before the update: their digits taken for UTC. */
    public function testTheUpgradePutsAnOldEventOnItsCalendarsClock(): void
    {
        $event = $this->handMade();
        $this->connection->executeStatement(
            "UPDATE calendar_event SET floating_zone = NULL, starts_at = starts_at + INTERVAL '2 hours', ends_at = ends_at + INTERVAL '2 hours' WHERE id = :id",
            ['id' => $event->id],
        );
        $this->em->refresh($event);

        $task = self::getContainer()->get(FloatingEventUpgradeTask::class);
        $io   = new SymfonyStyle(new ArrayInput([]), new NullOutput());

        self::assertSame(0, $task->run($io));
        self::assertSame([sprintf('%d-07-04 07:00-08:00', $this->year)], $this->rowsOf($event));

        self::assertSame(0, $task->run($io));
        self::assertSame([sprintf('%d-07-04 07:00-08:00', $this->year)], $this->rowsOf($event));
    }

    private function handMade(): CalendarEvent
    {
        $event      = new CalendarEvent();
        $event->uid = 'hand-made@example.test';
        $start      = new DateTimeImmutable(sprintf('%d-07-04 09:00', $this->year), new DateTimeZone('Europe/Berlin'));

        self::getContainer()->get(CalendarEventWriter::class)->write(
            event:    $event,
            calendar: $this->calendar,
            user:     $this->user,
            title:    'Hand made',
            startsAt: $start,
            endsAt:   $start->modify('+1 hour'),
            timeZone: null,
        );
        $this->em->flush();

        return $event;
    }

    /** Three times every ten days: one moved to 11:00, and a fourth taken off. */
    private function importSeries(): CalendarEvent
    {
        $year = $this->year;

        return $this->import(
            "DTSTART:{$year}0310T090000\r\nDTEND:{$year}0310T100000\r\n"
            . "RRULE:FREQ=DAILY;INTERVAL=10;COUNT=4\r\nEXDATE:{$year}0330T090000\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:floating@example.test\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Later\r\n"
            . "RECURRENCE-ID:{$year}0320T090000\r\nDTSTART:{$year}0320T110000\r\nDTEND:{$year}0320T120000",
        );
    }

    /** A new year's file, so that the dates are inside the occurrence horizon. */
    private function import(string $times, string $uid = 'floating'): CalendarEvent
    {
        $this->importer->import($this->calendar, $this->user, implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Test//EN',
            'BEGIN:VEVENT',
            sprintf('UID:%s@example.test', $uid),
            'DTSTAMP:20260101T000000Z',
            'SUMMARY:Watering',
            $times,
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]));
        $this->em->flush();

        $event = self::getContainer()->get(CalendarEventRepository::class)
            ->findOneByUid($this->calendar, sprintf('%s@example.test', $uid));

        self::assertNotNull($event);

        return $event;
    }

    /** @return list<string> */
    private function rowsOf(CalendarEvent $event): array
    {
        return $this->connection->fetchFirstColumn(
            "SELECT to_char(starts_at, 'YYYY-MM-DD HH24:MI') || '-' || to_char(ends_at, 'HH24:MI')
             FROM calendar_event_occurrence WHERE event_id = :id ORDER BY starts_at",
            ['id' => $event->id],
        );
    }
}
