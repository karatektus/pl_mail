<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Calendar\EventSource;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use App\Service\Calendar\CalendarEventWriter;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261226100000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * That the upgrade labels what is in UTC, has a server's calendar read again,
 * and leaves alone what was written here without a zone (#1133).
 */
final class FloatingEventMigrationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = 'floating-migration-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Floating';
        $user->nameLast  = 'Migration';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        $this->user = $user;
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAServersEventIsInUtcAndItsCalendarIsReadAgain(): void
    {
        $event = $this->event(EventSource::RemoteSync, null);
        $other = $this->event(EventSource::RemoteSync, 'Europe/Berlin');

        $this->migrate();

        self::assertSame(['UTC', 'UTC', null, null], $this->row($event));
        self::assertSame(['Europe/Berlin', 'Europe/Berlin', 'etag', 'token'], $this->row($other));
        self::assertSame(1, $this->changes($event));
        self::assertSame(0, $this->changes($other));
    }

    public function testAnUnsentEditKeepsTheEtagItIsSentWith(): void
    {
        $event = $this->event(EventSource::RemoteSync, null);
        $this->connection->executeStatement("UPDATE calendar_event SET sync_state = 'dirty' WHERE id = :id", ['id' => $event->id]);

        $this->migrate();

        self::assertSame(['UTC', 'UTC', 'etag', null], $this->row($event));
    }

    public function testAnEventWrittenHereHasNoZoneAndADayNeedsNone(): void
    {
        $manual = $this->event(EventSource::Manual, null);
        $day    = $this->event(EventSource::RemoteSync, null, isAllDay: true);

        $this->migrate();

        self::assertSame([null, null, 'etag', 'token'], $this->row($manual));
        self::assertSame([null, null, 'etag', 'token'], $this->row($day));
    }

    private function event(EventSource $source, ?string $timeZone, bool $isAllDay = false): CalendarEvent
    {
        $calendar            = new Calendar();
        $calendar->usr       = $this->user;
        $calendar->name      = 'Migrated';
        $calendar->role      = CalendarRole::Custom;
        $calendar->syncToken = 'token';
        $this->em->persist($calendar);

        $event             = new CalendarEvent();
        $event->uid        = uniqid('migrated-', true);
        $event->source     = $source;
        $event->remoteEtag = 'etag';

        self::getContainer()->get(CalendarEventWriter::class)->write(
            event:    $event,
            calendar: $calendar,
            user:     $this->user,
            title:    'Migrated',
            startsAt: new DateTimeImmutable('2026-07-04 00:00 UTC'),
            endsAt:   new DateTimeImmutable('2026-07-05 00:00 UTC'),
            timeZone: $timeZone,
            isAllDay: $isAllDay,
        );
        $this->em->flush();

        return $event;
    }

    private function migrate(): void
    {
        $this->connection->executeStatement('DELETE FROM calendar_change_log');
        $this->connection->executeStatement('ALTER TABLE calendar_event DROP floating_zone');

        require_once dirname(__DIR__, 2) . '/migrations/Version20261226100000.php';

        $migration = new Version20261226100000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /** @return list<string|null> the zone, the zone in the object, the etag, the calendar's token */
    private function row(CalendarEvent $event): array
    {
        $row = $this->connection->fetchNumeric(
            "SELECT e.time_zone, e.jscalendar->>'timeZone', e.remote_etag, c.sync_token
             FROM calendar_event e JOIN calendar c ON c.id = e.calendar_id WHERE e.id = :id",
            ['id' => $event->id],
        );

        self::assertIsArray($row);

        return $row;
    }

    private function changes(CalendarEvent $event): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM calendar_change_log WHERE event_id = :id AND change_kind = 'updated'",
            ['id' => $event->id],
        );
    }
}
