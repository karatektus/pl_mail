<?php

declare(strict_types=1);

namespace App\Tests\Service\Calendar;

use App\Domain\Enum\Calendar\EventStatus;
use App\Domain\Enum\Calendar\ParticipationStatus;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Calendar\EventSourceLink;
use App\Entity\Calendar\EventSuppression;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Repository\Calendar\EventSuppression\EventSuppressionRepository;
use App\Repository\Mail\Message\MessageAiRepository;
use App\Service\Calendar\CalendarProvisioner;
use App\Service\Calendar\EventReconciler;
use App\Service\Calendar\Extraction\EventExtractionRunner;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An invite, from a text/calendar part to a row on a calendar.
 *
 * The interesting cases are not "does it parse" — sabre does that — but what
 * happens when the same booking arrives three times. A confirmation, a change
 * and a cancellation is the normal life of a meeting, they are not delivered in
 * order, and getting it wrong shows up as three copies of one standup or a
 * cancelled meeting that quietly un-cancels itself.
 */
final class IcsExtractionTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private EventExtractionRunner $runner;
    private EventReconciler $reconciler;
    private Account $account;
    private User $user;
    private Calendar $calendar;
    private ?Calendar $accountCalendar = null;
    private string $projectDir;

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->runner     = $container->get(EventExtractionRunner::class);
        $this->reconciler = $container->get(EventReconciler::class);
        $this->projectDir = $container->getParameter('kernel.project_dir');

        $this->connection->beginTransaction();
        $this->seed();
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            @unlink($path);
        }

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnInviteBecomesAnEvent(): void
    {
        $event = $this->ingest($this->ics('standup@example.test', 'Standup', '20260803T090000Z', '20260803T091500Z'));

        self::assertNotNull($event);
        self::assertSame('Standup', $event->title);
        self::assertSame('standup@example.test', $event->uid);
        self::assertSame(EventStatus::Confirmed, $event->status);
        self::assertSame('2026-08-03 09:00', $event->startsAt->format('Y-m-d H:i'));

        // Materialised, or it is on no calendar anyone can see.
        self::assertCount(1, $event->occurrences);
    }

    /** Google names the call outside the description too; that is read as the join link. */
    public function testAnInvitationsConferencePropertyBecomesItsVirtualLocation(): void
    {
        $ics = str_replace(
            "SUMMARY:Sync\r\n",
            "SUMMARY:Sync\r\nX-GOOGLE-CONFERENCE:https://meet.google.com/abc-defg-hij\r\n",
            $this->ics('conference@example.test', 'Sync', '20260803T090000Z', '20260803T091500Z'),
        );

        $event = $this->ingest($ics);

        self::assertNotNull($event);
        self::assertSame(
            'https://meet.google.com/abc-defg-hij',
            $event->jscalendar['virtualLocations']['1']['uri'] ?? null,
        );
    }

    /**
     * Whoever sends the invitation picks the UID, and the source link's dedup key
     * contains it. 130 is past that key's old 128, 100,000 past what a btree takes.
     */
    #[DataProvider('longUids')]
    public function testAnInviteWithALongUidBecomesAnEvent(int $bytes): void
    {
        $uid = bin2hex(random_bytes($bytes / 2));

        self::assertSame($uid, $this->ingest($this->ics($uid, 'Standup', '20260803T090000Z', '20260803T091500Z'))?->uid);
    }

    /**
     * @return iterable<string,array{int}>
     */
    public static function longUids(): iterable
    {
        yield 'past the dedup key' => [130];
        yield 'past a btree' => [100000];
    }

    /**
     * RFC 5545 says a calendar is UTF-8, and senders send latin-1 anyway.
     *
     * Nothing converts these bytes on the way in: an invite is stored as the
     * attachment it arrived as, and MessagePart keeps the bare MIME type
     * without the `charset=` parameter that would say so. Read literally, one
     * 0xE4 in a SUMMARY is not a mangled title — it is an INSERT Postgres
     * refuses, and the whole extraction goes with it.
     */
    public function testAnInviteInLatinOneStillBecomesAnEvent(): void
    {
        $utf8   = $this->ics('beratung@example.test', 'Beratungsgespräch', '20260803T090000Z', '20260803T093000Z');
        $latin1 = (string) mb_convert_encoding($utf8, 'ISO-8859-1', 'UTF-8');

        self::assertFalse(mb_check_encoding($latin1, 'UTF-8'), 'The fixture has to be the broken case.');

        $event = $this->ingest($latin1);

        self::assertNotNull($event);
        self::assertSame('Beratungsgespräch', $event->title);
    }

    /**
     * A person has one diary. Which mailbox the invitation happened to arrive
     * at is a property of the message and not of the meeting, so filing by it
     * split one day across as many calendars as the user had accounts — and did
     * it silently, because a per-account calendar is visible and coloured like
     * any other, so the event was on screen and simply not where its owner
     * would look.
     */
    public function testAnInviteLandsOnTheDefaultCalendarRatherThanTheAccountsOwn(): void
    {
        $event = $this->ingest($this->ics('home@example.test', 'Home', '20260803T090000Z', '20260803T100000Z'));

        self::assertNotNull($event);
        self::assertTrue($event->calendar->isDefault, 'extraction files into the default calendar');
        self::assertNotSame($this->accountCalendar?->id, $event->calendar->id);
    }

    /**
     * The per-account calendar has not gone away — it is what a user who *does*
     * want the split points the setting at, and the setting still wins.
     */
    public function testTheAccountSettingStillDirectsWhereAnInviteLands(): void
    {
        $this->account->setSetting(
            Account::SETTING_CALENDAR_TARGET,
            (int) $this->accountCalendar?->id,
        );
        $this->em->flush();

        $event = $this->ingest($this->ics('split@example.test', 'Split', '20260803T090000Z', '20260803T100000Z'));

        self::assertNotNull($event);
        self::assertSame($this->accountCalendar?->id, $event->calendar->id);
    }

    /** The provenance that makes "why is this on my calendar?" answerable. */
    public function testTheSourceMessageIsRecorded(): void
    {
        $event = $this->ingest($this->ics('linked@example.test', 'Linked', '20260803T090000Z', '20260803T100000Z'));

        $links = $this->em->getRepository(EventSourceLink::class)->findBy(['event' => $event]);

        self::assertCount(1, $links);
        self::assertSame('ics', $links[0]->extractor);
        self::assertTrue($links[0]->applied);

        // The invite itself, kept verbatim so a better mapper can be replayed
        // over it without going back to the mail server.
        self::assertStringContainsString('BEGIN:VCALENDAR', (string) ($links[0]->payload['ics'] ?? ''));
    }

    /** A resend is the same booking, not a second one. */
    public function testTheSameInviteTwiceIsOneEvent(): void
    {
        $ics = $this->ics('once@example.test', 'Once', '20260803T090000Z', '20260803T100000Z');

        $this->ingest($ics);
        $this->ingest($ics);

        self::assertCount(1, $this->eventsWithUid('once@example.test'));
    }

    /**
     * #912: with local calendars off and the default a local one, a new
     * invitation is filed nowhere, and an update still reaches the event that
     * is on a local calendar already.
     */
    public function testWithLocalCalendarsOffOnlyAnEventAlreadyThereIsWritten(): void
    {
        $this->ingest($this->ics('kept-1', 'Kickoff', '20260804T090000Z', '20260804T093000Z'));

        $this->user->syncedCalendarsOnly = true;
        $this->em->flush();

        $this->ingest($this->ics('new-1', 'Nowhere', '20260804T090000Z', '20260804T093000Z'));
        $this->ingest($this->ics('kept-1', 'Kickoff moved', '20260804T100000Z', '20260804T103000Z', sequence: 1));

        self::assertSame([], $this->em->getRepository(CalendarEvent::class)->findBy(['uid' => 'new-1']));
        self::assertSame('Kickoff moved', $this->eventsWithUid('kept-1')[0]->title);
    }

    public function testAHigherSequenceUpdatesTheEvent(): void
    {
        $this->ingest($this->ics('moved@example.test', 'Review', '20260803T090000Z', '20260803T100000Z'));

        $event = $this->ingest(
            $this->ics('moved@example.test', 'Review, moved', '20260803T140000Z', '20260803T150000Z', sequence: 1),
        );

        self::assertNotNull($event);
        self::assertSame('Review, moved', $event->title);
        self::assertSame('2026-08-03 14:00', $event->startsAt->format('Y-m-d H:i'));
        self::assertCount(1, $this->eventsWithUid('moved@example.test'));
    }

    /**
     * Mail is not delivered in the order it was sent, and a backfill processes
     * all of it at once. An older revision arriving last must not win.
     */
    public function testAnOlderSequenceArrivingLaterIsNotApplied(): void
    {
        $this->ingest(
            $this->ics('stale@example.test', 'Newer', '20260803T140000Z', '20260803T150000Z', sequence: 2),
        );

        $this->ingest(
            $this->ics('stale@example.test', 'Older', '20260803T090000Z', '20260803T100000Z', sequence: 1),
        );

        $events = $this->eventsWithUid('stale@example.test');

        self::assertCount(1, $events);
        self::assertSame('Newer', $events[0]->title);

        // The loser is still recorded — that is the audit trail.
        $links = $this->em->getRepository(EventSourceLink::class)->findBy(['event' => $events[0]]);

        self::assertCount(2, $links);
        self::assertSame([true, false], array_map(static fn (EventSourceLink $l): bool => $l->applied, $links));
    }

    /** Cancelled is a state, not a delete — the answer to "wasn't there something?" */
    public function testACancellationMarksTheEventRatherThanRemovingIt(): void
    {
        $this->ingest($this->ics('called-off@example.test', 'Sync', '20260803T090000Z', '20260803T100000Z'));

        $event = $this->ingest(
            $this->ics('called-off@example.test', 'Sync', '20260803T090000Z', '20260803T100000Z', sequence: 1, method: 'CANCEL'),
        );

        self::assertNotNull($event);
        self::assertSame(EventStatus::Cancelled, $event->status);
        self::assertCount(1, $this->eventsWithUid('called-off@example.test'));

        foreach ($event->occurrences as $occurrence) {
            self::assertTrue($occurrence->cancelled);
        }
    }

    /**
     * A later mail may know more about the booking. It does not know more than
     * the person who corrected it.
     */
    public function testAUserEditedEventIsNeverOverwritten(): void
    {
        $event = $this->ingest($this->ics('mine@example.test', 'Original', '20260803T090000Z', '20260803T100000Z'));

        $event->isUserEdited = true;
        $event->title        = 'My own title';
        $this->em->flush();

        $this->ingest(
            $this->ics('mine@example.test', 'Sender wins?', '20260803T140000Z', '20260803T150000Z', sequence: 5),
        );

        $events = $this->eventsWithUid('mine@example.test');

        self::assertSame('My own title', $events[0]->title);
        self::assertSame('2026-08-03 09:00', $events[0]->startsAt->format('Y-m-d H:i'));
    }

    /**
     * Dismissing an event has to survive re-extraction, or every backfill puts
     * back what the user just threw away.
     */
    public function testASuppressedEventIsNotRecreated(): void
    {
        $suppression               = new EventSuppression();
        $suppression->usr          = $this->user;
        $suppression->dedupKeyHash = EventSuppressionRepository::hash('ics:unwanted@example.test');
        $this->em->persist($suppression);
        $this->em->flush();

        $this->ingest($this->ics('unwanted@example.test', 'Unwanted', '20260803T090000Z', '20260803T100000Z'));

        self::assertSame([], $this->eventsWithUid('unwanted@example.test'));
    }

    /**
     * The one that broke on a real mailbox.
     *
     * findOneByUid() asks the database, which cannot see a queued INSERT, so
     * two messages carrying the same UID in one unflushed batch each found
     * nothing, each created an event, and the flush was rejected by the unique
     * constraint on (calendar_id, uid) — which closed the entity manager and
     * took the rest of the run with it.
     *
     * A resend and its original land in the same batch routinely: a backfill
     * walks a whole mailbox at once, and invites are sent more than once.
     */
    public function testTheSameUidTwiceBeforeAFlushIsStillOneEvent(): void
    {
        $ics = $this->ics('batched@example.test', 'Batched', '20260803T090000Z', '20260803T100000Z');

        // BOTH messages first: creating one persists and flushes, and a flush
        // between the two reconciles would commit the first event and hand the
        // second a database lookup that finds it — which is exactly the
        // situation this test exists to rule out.
        $first  = $this->messageWithInvite($ics);
        $second = $this->messageWithInvite($ics);

        $this->reconciler->reconcile($first, $this->runner->run($first));
        $this->reconciler->reconcile($second, $this->runner->run($second));

        $this->em->flush();

        self::assertCount(1, $this->eventsWithUid('batched@example.test'));
    }

    /** And a genuine second event in the same batch is still its own row. */
    public function testTwoDifferentUidsInOneBatchAreTwoEvents(): void
    {
        $first  = $this->messageWithInvite(
            $this->ics('first@example.test', 'First', '20260803T090000Z', '20260803T100000Z'),
        );
        $second = $this->messageWithInvite(
            $this->ics('second@example.test', 'Second', '20260804T090000Z', '20260804T100000Z'),
        );

        $this->reconciler->reconcile($first, $this->runner->run($first));
        $this->reconciler->reconcile($second, $this->runner->run($second));

        $this->em->flush();

        self::assertCount(1, $this->eventsWithUid('first@example.test'));
        self::assertCount(1, $this->eventsWithUid('second@example.test'));
    }

    /** No UID means no identity, so every resend would be a new event. */
    public function testAnInviteWithNoUidIsIgnored(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\n"
            . "SUMMARY:Anonymous\r\nDTSTART:20260803T090000Z\r\nDTEND:20260803T100000Z\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR";

        self::assertNull($this->ingest($ics));
    }

    /** Senders emit all sorts; a broken part costs an event, never the message. */
    public function testUnparseableCalendarDataIsSurvivable(): void
    {
        self::assertNull($this->ingest('this is not a calendar at all'));
    }

    /**
     * The organiser is usually in the attendee list as well — they are going
     * too. Both lines name the same address, and the participant map is keyed
     * by address, so the second used to land on top of the first and take the
     * `owner` role away with it. The event then had no organiser at all: the
     * invite card had nobody to reply to and offered no answer, on every real
     * Google Calendar invitation there is.
     */
    public function testAnOrganiserWhoIsAlsoAnAttendeeKeepsBothRoles(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\n"
            . "UID:both-roles@example.test\r\nSUMMARY:Testevent\r\nSEQUENCE:0\r\n"
            . "DTSTART:20260805T090000Z\r\nDTEND:20260805T100000Z\r\n"
            . "ORGANIZER;CN=The Chair:mailto:chair@example.test\r\n"
            . "ATTENDEE;CN=The Chair;PARTSTAT=ACCEPTED:mailto:chair@example.test\r\n"
            . "ATTENDEE;CN=Me;PARTSTAT=NEEDS-ACTION:mailto:me@example.test\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR";

        $event = $this->ingest($ics);

        self::assertNotNull($event);

        $chair = $event->jscalendar['participants']['chair@example.test'];

        self::assertTrue($chair['roles']['owner'] ?? false, 'the organiser must still be the organiser');
        self::assertTrue($chair['roles']['attendee'] ?? false, 'and is going, which is why they are listed twice');

        // The ORGANIZER line carries no PARTSTAT, so the answer can only have
        // come from the attendee line for the same person.
        self::assertSame('accepted', $chair['participationStatus']);
        self::assertSame('The Chair', $chair['name']);

        self::assertSame(
            ['attendee' => true],
            $event->jscalendar['participants']['me@example.test']['roles'],
            'everybody else is only ever an attendee',
        );
    }

    /**
     * A weekly meeting somebody emailed is a weekly meeting.
     *
     * The rule used to be stashed verbatim under `plmail:rrule` because
     * RRULE→JSCalendar had not been written, and RecurrenceMaterialiser reads
     * recurrenceRules and nothing else — so an invitation to a standing meeting
     * put exactly one morning on the calendar and nobody could tell it apart
     * from a one-off.
     */
    public function testARecurringInviteIsDrawnEveryWeekRatherThanOnce(): void
    {
        $ics = str_replace(
            'DTEND:20260804T093000Z',
            "DTEND:20260804T093000Z\r\nRRULE:FREQ=WEEKLY;COUNT=6",
            $this->ics('weekly@example.test', 'Standup', '20260804T090000Z', '20260804T093000Z'),
        );

        $event = $this->ingest($ics);

        self::assertNotNull($event);
        self::assertTrue($event->isRecurring);
        self::assertCount(6, $event->occurrences);
        self::assertSame(
            ['@type' => 'RecurrenceRule', 'frequency' => 'weekly', 'count' => 6],
            $event->jscalendar['recurrenceRules'][0] ?? null,
        );
        self::assertArrayNotHasKey('plmail:rrule', $event->jscalendar);
    }

    /**
     * An instance the organiser cancelled is an EXDATE on the invitation, and
     * nothing else in the mail says it — so a mapping that skips it draws a
     * meeting that was called off weeks ago.
     */
    public function testAnExcludedInstanceOfAnEmailedSeriesIsNotDrawn(): void
    {
        $ics = str_replace(
            'DTEND:20260804T093000Z',
            "DTEND:20260804T093000Z\r\nRRULE:FREQ=WEEKLY;COUNT=6\r\nEXDATE:20260811T090000Z",
            $this->ics('weekly-gap@example.test', 'Standup', '20260804T090000Z', '20260804T093000Z'),
        );

        $event = $this->ingest($ics);

        self::assertNotNull($event);
        self::assertCount(5, $event->occurrences, 'five of the six remain');

        foreach ($event->occurrences as $occurrence) {
            self::assertNotSame('2026-08-11 09:00', $occurrence->startsAt?->format('Y-m-d H:i'));
        }
    }

    /**
     * A CANCEL naming one instance calls off that instance. It shares the
     * series' UID, and used to be applied as an update of the whole series —
     * cancelling every week of it.
     */
    public function testCancellingOneInstanceLeavesTheRestOfTheSeries(): void
    {
        $this->ingest($this->weekly('one-off-cancel@example.test'));

        $event = $this->ingest(str_replace(
            'DTSTART:20260811T090000Z',
            "RECURRENCE-ID:20260811T090000Z\r\nDTSTART:20260811T090000Z",
            $this->ics('one-off-cancel@example.test', 'Standup', '20260811T090000Z', '20260811T093000Z', sequence: 1, method: 'CANCEL'),
        ));

        self::assertNotNull($event);
        self::assertSame(EventStatus::Confirmed, $event->status, 'the series is not cancelled');
        self::assertCount(5, $event->occurrences, 'only the one instance is gone');

        foreach ($event->occurrences as $occurrence) {
            self::assertFalse($occurrence->cancelled);
            self::assertNotSame('2026-08-11 09:00', $occurrence->startsAt?->format('Y-m-d H:i'));
        }
    }

    /**
     * A REQUEST carrying the series and one moved instance keeps the series as
     * the series. The exception used to be applied last and overwrite the
     * master, so the weekly meeting became one meeting at the moved time.
     */
    public function testAnInviteWithAMovedInstanceKeepsTheSeriesAndMovesOnlyThatOne(): void
    {
        $exception = "BEGIN:VEVENT\r\nUID:series-with-exception@example.test\r\nSUMMARY:Standup (moved)\r\n"
            . "SEQUENCE:0\r\nRECURRENCE-ID:20260818T090000Z\r\n"
            . "DTSTART:20260818T140000Z\r\nDTEND:20260818T143000Z\r\nEND:VEVENT\r\n";

        $event = $this->ingest(str_replace(
            'END:VCALENDAR',
            $exception . 'END:VCALENDAR',
            $this->weekly('series-with-exception@example.test'),
        ));

        self::assertNotNull($event);
        self::assertSame('Standup', $event->title);
        self::assertTrue($event->isRecurring);
        self::assertCount(6, $event->occurrences);

        $starts = array_map(
            static fn ($occurrence): string => (string) $occurrence->startsAt?->format('Y-m-d H:i'),
            $event->occurrences->toArray(),
        );

        self::assertContains('2026-08-18 14:00', $starts);
        self::assertNotContains('2026-08-18 09:00', $starts);
        self::assertContains('2026-08-25 09:00', $starts);
    }

    /** An invite that says nothing about its length is not an invite to nothing. */
    public function testAnEventWithNoEndGetsAUsableLength(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:instant@example.test\r\n"
            . "SUMMARY:Instant\r\nDTSTART:20260803T090000Z\r\nEND:VEVENT\r\nEND:VCALENDAR";

        $event = $this->ingest($ics);

        self::assertNotNull($event);
        self::assertGreaterThan($event->startsAt, $event->endsAt);
    }

    /**
     * Reported 2026-10-08: an interview invitation from a recruiting system,
     * with the appointment attached as "termineinladung.ics" and declared as
     * application/octet-stream. Nothing read it — the content type was the
     * whole test — so the mail offered a download and the calendar stayed
     * empty.
     *
     * The calendar below is the reported one with its description cut down:
     * METHOD:PUBLISH, a named zone, no organiser and no attendee.
     *
     * Read, and NOT drawn. Anybody can mail a calendar file, so one that names
     * nobody here waits as an unanswered offer — the card above the message
     * asks — and reaches the calendar when the reader says so.
     */
    public function testACalendarFileAttachedAsAPlainFileIsOfferedAndNotDrawn(): void
    {
        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//GuideCom//Recruiting//DE',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:32a71733-927b-40e4-b3cc-e0ee0834e89b',
            'DTSTAMP:20261008T143837Z',
            'DTSTART;TZID=Europe/Berlin:20261023T130000',
            'DTEND;TZID=Europe/Berlin:20261023T140000',
            'LOCATION:',
            'SUMMARY:Einladung zum digitalen Kennenlernen - Full Stack Webentwickler (w/m/x)',
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);

        $event = $this->ingest($ics, 'application/octet-stream', 'Termineinladung.ICS');

        self::assertNotNull($event);
        self::assertSame('Einladung zum digitalen Kennenlernen - Full Stack Webentwickler (w/m/x)', $event->title);
        // 13:00 in Berlin, still on summer time that week.
        self::assertSame(
            '2026-10-23 11:00',
            $event->startsAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'),
        );
        self::assertSame(ParticipationStatus::NeedsAction, $event->myParticipation);
        self::assertCount(0, $event->occurrences);
    }

    /** The owner's own file, in Sent, is not something to ask them about. */
    public function testACalendarFileTheOwnerSentIsDrawn(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:PUBLISH\r\nBEGIN:VEVENT\r\n"
            . "UID:own-file@example.test\r\nSUMMARY:Sommerfest\r\n"
            . "DTSTART:20260803T090000Z\r\nDTEND:20260803T100000Z\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR";

        $message = $this->messageWithInvite($ics, 'application/octet-stream', 'sommerfest.ics');
        $message->fromAddress = 'ics-fixture@example.test';

        $touched = $this->reconciler->reconcile($message, $this->runner->run($message));
        $this->em->flush();

        self::assertNull($touched[0]->myParticipation);
        self::assertCount(1, $touched[0]->occurrences);
    }

    public function testAnAttachmentThatIsNotACalendarIsLeftAlone(): void
    {
        self::assertNull($this->ingest('%PDF-1.7', 'application/octet-stream', 'lebenslauf.pdf'));
    }

    /**
     * The query that picks stored mail to re-read has to agree with the
     * runner, or mail that arrived before the fix is never looked at again.
     */
    public function testAStoredMessageWithSuchAFileIsACandidateForReReading(): void
    {
        $message = $this->messageWithInvite('BEGIN:VCALENDAR', 'application/octet-stream', 'termineinladung.ics');

        $candidates = self::getContainer()->get(MessageAiRepository::class)->extractionCandidates((int) $message->id - 1, 10);

        self::assertContains($message->id, array_map(static fn (Message $m): ?int => $m->id, $candidates));
    }

    /**
     * `app:backfill events --since=…`: mail from before the window is not a
     * candidate, however much calendar data it carries.
     */
    public function testTheCandidateQueryCanBeNarrowedToRecentMail(): void
    {
        $old = $this->messageWithInvite('BEGIN:VCALENDAR');
        $old->receivedAt = new DateTimeImmutable('-3 days');
        $new = $this->messageWithInvite('BEGIN:VCALENDAR');
        $this->em->flush();

        $messages = self::getContainer()->get(MessageAiRepository::class);
        $after    = (int) $old->id - 1;
        $ids      = static fn (array $found): array => array_map(static fn (Message $m): ?int => $m->id, $found);

        $recent = $ids($messages->extractionCandidates($after, 10, new DateTimeImmutable('-24 hours')));

        self::assertContains($new->id, $recent);
        self::assertNotContains($old->id, $recent);
        self::assertContains($old->id, $ids($messages->extractionCandidates($after, 10)), 'no window, no limit');
        self::assertLessThan(
            $messages->countExtractionCandidates(),
            $messages->countExtractionCandidates(new DateTimeImmutable('-24 hours')),
        );
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    /**
     * A message carrying one text/calendar part, run through the real
     * extractor and the real reconciler.
     */
    private function ingest(string $ics, string $contentType = 'text/calendar', string $filename = 'invite.ics'): ?CalendarEvent
    {
        $message = $this->messageWithInvite($ics, $contentType, $filename);

        $touched = $this->reconciler->reconcile($message, $this->runner->run($message));
        $this->em->flush();

        return $touched[0] ?? null;
    }

    /** A persisted message carrying one text/calendar part with these bytes. */
    private function messageWithInvite(
        string $ics,
        string $contentType = 'text/calendar',
        string $filename = 'invite.ics',
    ): Message {
        $message = new Message();
        $message->account = $this->account;
        $message->subject = 'Invitation';
        $message->fromAddress = 'organiser@example.test';
        $message->receivedAt = new DateTimeImmutable();
        $message->hasAttachments = false;
        $message->messageId = sprintf('<%s@example.test>', uniqid('', true));
        $this->em->persist($message);
        $this->em->flush();

        $relative = sprintf('var/test-ics/%s.ics', uniqid('', true));
        $absolute = $this->projectDir . '/' . $relative;

        if (false === is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0o775, true);
        }

        file_put_contents($absolute, $ics);
        $this->written[] = $absolute;

        $part = new MessagePart();
        $part->message     = $message;
        $part->contentType = $contentType;
        $part->filename    = $filename;
        $part->disposition = 'inline';
        $part->size        = strlen($ics);
        $part->storagePath = $relative;
        $part->isInline    = true;
        $this->em->persist($part);
        $this->em->flush();

        // Read back, because the builder does not touch the inverse side.
        $this->em->refresh($message);

        return $message;
    }

    /**
     * @return list<CalendarEvent>
     */
    private function eventsWithUid(string $uid): array
    {
        return $this->em->getRepository(CalendarEvent::class)
            ->findBy(['calendar' => $this->calendar, 'uid' => $uid]);
    }

    /** A weekly series of six from 4 August 2026, 09:00 UTC. */
    private function weekly(string $uid): string
    {
        return str_replace(
            'DTEND:20260804T093000Z',
            "DTEND:20260804T093000Z\r\nRRULE:FREQ=WEEKLY;COUNT=6",
            $this->ics($uid, 'Standup', '20260804T090000Z', '20260804T093000Z'),
        );
    }

    private function ics(
        string $uid,
        string $summary,
        string $start,
        string $end,
        int    $sequence = 0,
        string $method = 'REQUEST',
    ): string {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:{$method}\r\nBEGIN:VEVENT\r\n"
            . "UID:{$uid}\r\nSUMMARY:{$summary}\r\nSEQUENCE:{$sequence}\r\n"
            . "DTSTART:{$start}\r\nDTEND:{$end}\r\n"
            . "ORGANIZER;CN=Organiser:mailto:organiser@example.test\r\n"
            // Addressed to the fixture account, and already accepted. These
            // tests are about what is read and drawn; whether an invitation
            // waits for an answer is InviteAcceptanceTest's subject, and one
            // that names nobody here would wait too — see
            // testACalendarFileAttachedAsAPlainFileIsOfferedAndNotDrawn.
            . "ATTENDEE;CN=Me;PARTSTAT=ACCEPTED:mailto:ics-fixture@example.test\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR";
    }

    private function seed(): void
    {
        $user = new User();
        $user->email = 'ics-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Ics';
        $user->nameLast = 'Fixture';
        $user->roles = ['ROLE_USER'];
        $user->password = 'x';
        $this->em->persist($user);
        $this->user = $user;

        $account = new Account();
        $account->usr = $user;
        $account->email = 'Ics Fixture';
        $account->username = 'ics-fixture@example.test';
        $account->imapHost = 'localhost';
        $account->imapPort = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost = 'localhost';
        $account->smtpPort = 587;
        $account->smtpEncryption = 'starttls';
        $account->password = 'x';
        $account->authType = 'password';
        $account->mailEnabled = true;
        $this->em->persist($account);
        $this->em->flush();

        $this->account = $account;

        $provisioner = self::getContainer()->get(CalendarProvisioner::class);

        // Both are provisioned, and the DEFAULT one is where extraction files
        // its results — see ExtractedEventCalendarResolver. The per-account
        // calendar is created here anyway because the fixture must reproduce
        // the real shape: it exists, it is visible, and an event landing on it
        // instead is exactly the regression this fixture would otherwise hide.
        $this->calendar        = $provisioner->defaultFor($user);
        $this->accountCalendar = $provisioner->forAccount($account);
        $this->em->flush();

        self::assertNotNull($this->accountCalendar);
    }
}
