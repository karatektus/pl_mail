<?php

declare(strict_types=1);

namespace App\Repository\Calendar\CalendarEvent;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Entity\User\User;
use App\Repository\Calendar\CalendarEventOccurrence\CalendarEventOccurrenceRepository;

use App\Domain\Enum\Calendar\SyncState;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Security\Core\User\UserInterface;
use App\Jmap\Account\Owner;

/**
 * @extends ServiceEntityRepository<CalendarEvent>
 */
class CalendarEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CalendarEvent::class);
    }

    public function findOneForUser(UserInterface $user, int $id): ?CalendarEvent
    {
        return $this->findOneBy(['id' => $id, 'usr' => $user]);
    }

    /** The identity a later message updates or cancels against. */
    public function findOneByUid(Calendar $calendar, string $uid): ?CalendarEvent
    {
        return $this->findOneBy(['calendar' => $calendar, 'uid' => $uid]);
    }

    /**
     * Every row this user holds under one UID, in sidebar order.
     *
     * The plural of findOneByUid(), and the query the duplicate-meeting merge
     * rests on: a UID is unique within a calendar and deliberately not across
     * them, because one meeting reaching plMail by two honest routes — extracted
     * from its invitation, and mirrored from the provider — is two correct rows
     * carrying the organiser's one UID.
     *
     * Fetch-joins the calendar because every caller reads it immediately: the
     * editor to name and colour each copy, the resolver to ask whether it is
     * visible and whether it accepts writes. Ordered by the calendar's sidebar
     * position so the copies are listed in the order the user arranged them,
     * with the event id breaking ties rather than the database's whim.
     *
     * @return list<CalendarEvent>
     */
    public function findByUidForUser(UserInterface $user, string $uid): array
    {
        return $this->createQueryBuilder('event')
            ->addSelect('calendar')
            ->join('event.calendar', 'calendar')
            ->where('event.usr = :usr')
            ->andWhere('event.uid = :uid')
            ->setParameter('usr', $user)
            ->setParameter('uid', $uid)
            ->orderBy('calendar.sortOrder', SortDirection::Ascending)
            ->addOrderBy('event.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The row a pulled change belongs to, matched on the remote's own id.
     *
     * Scoped to the calendar rather than looked up on remoteId alone: provider
     * ids are only unique within a calendar, and two calendars on one account
     * holding the same meeting is the normal case, not an edge one.
     */
    public function findOneByRemoteId(Calendar $calendar, string $remoteId): ?CalendarEvent
    {
        return $this->findOneBy(['calendar' => $calendar, 'remoteId' => $remoteId]);
    }

    /**
     * Every row on a calendar holding one remote id, oldest first.
     *
     * There should be one. There can be two: a sync that read back, in the same
     * run, an event its own push had just created used to insert it a second
     * time — see CalendarPuller::collapseTwins(), which is why this is a list
     * and not findOneByRemoteId(). The remote-id index is not unique on purpose,
     * so the database never refused the second.
     *
     * @return list<CalendarEvent>
     */
    public function findByRemoteId(Calendar $calendar, string $remoteId): array
    {
        return $this->findBy(['calendar' => $calendar, 'remoteId' => $remoteId], ['id' => 'ASC']);
    }

    /**
     * The series one of the remote's instance resources belongs to.
     *
     * The only question a bare tombstone can be asked. Microsoft reports a
     * cancelled occurrence as an id with nothing attached, and this is what
     * turns that id back into "one instance of this series is off" — without it
     * the id matches no row, the deletion does nothing, and the occurrence the
     * user removed in Outlook goes on being drawn.
     *
     * Raw DBAL because the test is jsonb key existence, which has no DQL
     * operator and no registered function. Written as jsonb_exists() rather than
     * the `?` operator that means the same thing, for the reason
     * MessageRepository gives: DBAL reads a bare `?` as a positional placeholder
     * and refuses the query. The id is fetched in SQL and the entity hydrated
     * through the ORM, so the caller gets a managed row it can write the
     * override onto — the same shape CalendarEventOccurrenceRepository uses for
     * its range query.
     *
     * Scoped to the calendar like every other identity lookup here: provider ids
     * are unique within a calendar and nowhere else.
     */
    public function findOneByRemoteInstanceId(Calendar $calendar, string $instanceId): ?CalendarEvent
    {
        $id = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT e.id FROM calendar_event e
              WHERE e.calendar_id = :calendarId
                AND jsonb_exists(e.remote_instances, :instanceId)
              LIMIT 1',
            [
                'calendarId' => $calendar->id,
                'instanceId' => $instanceId,
            ],
            [
                'calendarId' => ParameterType::INTEGER,
                'instanceId' => ParameterType::STRING,
            ],
        );

        return false === $id ? null : $this->find((int) $id);
    }

    /**
     * Everything on this calendar that owes the remote a write, oldest first.
     *
     * Ordered by id so the pushes go out in the order the edits were made. It
     * matters for the one sequence that is not commutative: an event created
     * and then deleted before either left produces a PendingCreate row that is
     * already gone, and any other ordering would push the delete for a resource
     * the remote has not been told about yet.
     *
     * @return list<CalendarEvent>
     */
    public function findPendingSync(Calendar $calendar): array
    {
        return $this->findBy(
            ['calendar' => $calendar, 'syncState' => SyncState::pendingCases()],
            ['id' => 'ASC'],
        );
    }

    /**
     * Every event in these calendars, by first start: what a JMAP
     * CalendarEvent/query names when it gives no window.
     *
     * From the event rows, not the occurrence index, because the index keeps
     * only a horizon's worth of past and future — an unbounded answer read
     * from it would stop at the horizon and look complete. A row deleted here
     * and not yet pushed is left out, as the index leaves it out.
     *
     * @param list<int> $calendarIds
     *
     * @return list<int>
     */
    public function findIdsInCalendars(UserInterface $user, array $calendarIds): array
    {
        if ([] === $calendarIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('event')
            ->select('event.id')
            ->join('event.calendar', 'calendar')
            ->where('calendar.usr = :user')
            ->andWhere('calendar.id IN (:calendarIds)')
            ->andWhere('event.syncState <> :deleted')
            ->setParameter('user', $user)
            ->setParameter('calendarIds', $calendarIds)
            ->setParameter('deleted', SyncState::PendingDelete)
            ->orderBy('event.startsAt', SortDirection::Ascending)
            ->addOrderBy('event.id', SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $rows);
    }

    /**
     * Locally known rows on this calendar that a full read did not mention.
     *
     * The other half of a resync: a full read returns every live event and no
     * tombstones, so anything deleted at the remote while the sync token was
     * dead is learned only by its absence. Rows with no remoteId are excluded —
     * an event made here and not yet pushed has never been at the remote, and
     * "the remote did not mention it" says nothing about it.
     *
     * QueryBuilder because NOT IN over a possibly-empty list is not expressible
     * through findBy(), and because the empty case has to be a different query
     * rather than `NOT IN ()`, which is a syntax error in SQL.
     *
     * @param list<string> $seenRemoteIds
     *
     * @return list<CalendarEvent>
     */
    public function findRemoteRowsNotIn(Calendar $calendar, array $seenRemoteIds): array
    {
        $query = $this->createQueryBuilder('event')
            ->where('event.calendar = :calendar')
            ->andWhere('event.remoteId IS NOT NULL')
            ->setParameter('calendar', $calendar);

        if ([] !== $seenRemoteIds) {
            $query->andWhere('event.remoteId NOT IN (:seen)')
                ->setParameter('seen', $seenRemoteIds);
        }

        return $query->getQuery()->getResult();
    }

    /**
     * Rows on this calendar the remote never gave us.
     *
     * The exact complement of findRemoteRowsNotIn()'s population, and the one
     * question unsubscribing has to ask: everything with a remoteId is a copy
     * of something the provider still holds, so deleting it loses nothing,
     * while everything without one exists only here. That second set is what an
     * extracted booking looks like when the user has pointed
     * Account::SETTING_CALENDAR_TARGET at a mirrored calendar, and deleting it
     * with the subscription would destroy the only copy of a dinner
     * reservation because somebody unticked a calendar.
     *
     * @return list<CalendarEvent>
     */
    public function findRowsTheRemoteNeverGave(Calendar $calendar): array
    {
        return $this->createQueryBuilder('event')
            ->where('event.calendar = :calendar')
            ->andWhere('event.remoteId IS NULL')
            ->setParameter('calendar', $calendar)
            ->orderBy('event.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Every event on one calendar, handed over one at a time.
     *
     * For the .ics export, which is the only reader here that has no bound on
     * how much it is about to touch: a person exporting a decade of a busy
     * calendar is asking for every row there is. findBy() would hydrate all of
     * them before the first byte reached the browser, so the response would
     * hold the whole calendar as entities *and* as text at once, on a request
     * whose size a user chooses.
     *
     * toIterable() hydrates one row per iteration instead, which pairs with
     * IcsExporter::document() yielding one event's worth of file at a time —
     * neither is much use without the other, and the peak stays at one meeting
     * however long the calendar is.
     *
     * Ordered by start rather than by id, because an exported file is read by
     * people as often as by programs and a calendar in chronological order is
     * the one they expect. The id breaks ties so the order is total, and a
     * re-export of an unchanged calendar therefore produces the same bytes —
     * which is what makes "diff two exports" a thing somebody can do.
     *
     * @return iterable<CalendarEvent>
     */
    public function iterateForCalendar(Calendar $calendar): iterable
    {
        return $this->createQueryBuilder('event')
            ->where('event.calendar = :calendar')
            ->setParameter('calendar', $calendar)
            ->orderBy('event.startsAt', SortDirection::Ascending)
            ->addOrderBy('event.id', SortDirection::Ascending)
            ->getQuery()
            ->toIterable();
    }

    /**
     * The user's events that have a time and no zone (#1133).
     *
     * @return list<CalendarEvent>
     */
    public function findFloatingForUser(UserInterface $user): array
    {
        return $this->findBy(['usr' => $user, 'timeZone' => null, 'isAllDay' => false], ['id' => 'ASC']);
    }

    /**
     * Recurring events whose materialised occurrences may not reach far enough
     * yet — everything unbounded, plus anything ending after the horizon the
     * last sweep wrote.
     *
     * QueryBuilder because that "plus" is an OR between a null test and a
     * comparison, and findBy() joins its criteria with AND.
     *
     * @return list<CalendarEvent>
     */
    public function findNeedingHorizonExtension(DateTimeImmutable $horizonEnd): array
    {
        return $this->createQueryBuilder('event')
            ->where('event.isRecurring = true')
            ->andWhere('event.recurrenceUntil IS NULL OR event.recurrenceUntil > :horizonEnd')
            ->setParameter('horizonEnd', $horizonEnd)
            ->orderBy('event.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Events added to the user's calendars since a moment, and events
     * starting within a window — a workspace tab's "new" count and its
     * "happening soon" mark (#783), on the calendars the caller names
     * (WorkspaceScope::calendarIds()). Raw SQL for the calendar condition.
     *
     * $soonAfter leaves out what was already within the window at an earlier
     * moment (the last visit), so a visit clears the mark. Null is none.
     *
     * @param list<int>|null $calendarIds a workspace's calendars (WorkspaceScope::calendarIds()); null is all
     *
     * @return array{added: int, soon: int}
     */
    public function countNewsForWorkspace(User $user, ?array $calendarIds, \DateTimeImmutable $since, \DateTimeImmutable $now, \DateTimeImmutable $soonUntil, ?\DateTimeImmutable $soonAfter = null): array
    {
        $scope  = '';
        $params = [
            'user'  => $user->id,
            'since' => $since->format('Y-m-d H:i:s'),
            'now'   => $now->format('Y-m-d H:i:s'),
            'until' => $soonUntil->format('Y-m-d H:i:s'),
            'after' => ($soonAfter ?? $now)->format('Y-m-d H:i:s'),
        ];
        $types = [];

        if (null !== $calendarIds) {
            $scope = ' AND c.id IN (:calendars)';
            $params['calendars'] = [] === $calendarIds ? [0] : $calendarIds;
            $types['calendars']  = \Doctrine\DBAL\ArrayParameterType::INTEGER;
        }

        $connection = $this->getEntityManager()->getConnection();

        // Nothing is added after now: a workspace seen this moment asks only
        // for "soon", and the count is not read.
        $added = $since >= $now ? 0 : $connection->fetchOne(
            'SELECT COUNT(*)
               FROM calendar_event e
               JOIN calendar c ON c.id = e.calendar_id
              WHERE c.usr_id = :user
                AND c.is_visible = true
                AND e.created_at > :since' . $scope,
            $params,
            $types,
        );

        // Starting soon reads the occurrences, which hold every dated
        // instance — a weekly meeting's next one included, which the event
        // row's own start (its first) never is. All-day events have no hour
        // to be an hour away from; cancelled ones are not happening.
        $soon = $connection->fetchOne(
            "SELECT COUNT(*)
               FROM calendar_event_occurrence o
               JOIN calendar_event e ON e.id = o.event_id
               JOIN calendar c ON c.id = o.calendar_id
              WHERE o.usr_id = :user
                AND c.is_visible = true
                AND o.cancelled = false
                AND e.is_all_day = false
                AND e.status <> 'cancelled'
                AND o.starts_at >= :now AND o.starts_at < :until AND o.starts_at >= :after" . $scope,
            $params,
            $types,
        );

        return ['added' => (int) $added, 'soon' => (int) $soon];
    }

    /**
     * Whether anything timed starts between now and $until in any visible
     * calendar, and when the first one after $until starts — the dot on
     * Happening soon and the moment the page asks again (#783), in one read.
     *
     * @return array{soon: int, next: \DateTimeImmutable|null}
     */
    public function soonAndNext(User $user, \DateTimeImmutable $now, \DateTimeImmutable $until): array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            "SELECT COUNT(*) FILTER (WHERE o.starts_at < :until) AS soon,
                    MIN(o.starts_at) FILTER (WHERE o.starts_at >= :until) AS next
               FROM calendar_event_occurrence o
               JOIN calendar_event e ON e.id = o.event_id
               JOIN calendar c ON c.id = o.calendar_id
              WHERE o.usr_id = :user
                AND c.is_visible = true
                AND o.cancelled = false
                AND e.is_all_day = false
                AND e.status <> 'cancelled'
                AND o.starts_at >= :now",
            ['user' => $user->id, 'now' => $now->format('Y-m-d H:i:s'), 'until' => $until->format('Y-m-d H:i:s')],
        );

        return [
            'soon' => (int) ($row['soon'] ?? 0),
            'next' => is_string($row['next'] ?? null) ? new \DateTimeImmutable($row['next'], new \DateTimeZone('UTC')) : null,
        ];
    }

    /**
     * Which JMAP account each of these still-existing rows is published under
     * (see Owner), by id. A row that is gone, or another user's, is absent.
     *
     * @param list<int> $ids
     *
     * @return array<string, string>
     */
    public function ownerAccountIdsOf(UserInterface $user, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->createQueryBuilder('event')
            ->select('event.id AS id', 'IDENTITY(holder.account) AS accountId', 'IDENTITY(holder.integration) AS integrationId')
            ->join('event.calendar', 'holder')
            ->where('event.usr = :user')
            ->andWhere('event.id IN (:ids)')
            ->setParameter('user', $user)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();

        $owners = [];

        foreach ($rows as $row) {
            $owners[(string) $row['id']] = Owner::idFor(
                null === $row['accountId'] ? null : (int) $row['accountId'],
                null === $row['integrationId'] ? null : (int) $row['integrationId'],
            );
        }

        return $owners;
    }

    /**
     * How many events a user has on calendars that sync nowhere — the ones
     * Calendar::isSynced() answers no for. The settings name the number when
     * local calendars are switched off (#912).
     */
    public function countLocalForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('event')
            ->select('COUNT(event.id)')
            ->join('event.calendar', 'calendar')
            ->where('calendar.usr = :user')
            ->andWhere('calendar.role != :remote OR calendar.remoteId IS NULL')
            ->setParameter('user', $user)
            ->setParameter('remote', CalendarRole::Remote)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
