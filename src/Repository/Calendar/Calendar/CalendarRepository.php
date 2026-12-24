<?php

declare(strict_types=1);

namespace App\Repository\Calendar\Calendar;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Entity\Calendar\Calendar;
use App\Entity\Integration\Integration;
use App\Entity\Mail\Account;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<Calendar>
 */
class CalendarRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Calendar::class);
    }

    /**
     * Every calendar a user owns, in sidebar order.
     *
     * @return list<Calendar>
     */
    public function findForUser(UserInterface $user): array
    {
        return $this->findBy(['usr' => $user], ['sortOrder' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * The ones a view should actually read. Kept separate from findForUser()
     * because the settings page wants the hidden ones too.
     *
     * @return list<Calendar>
     */
    public function findVisibleForUser(UserInterface $user): array
    {
        return $this->findBy(
            ['usr' => $user, 'isVisible' => true],
            ['sortOrder' => 'ASC', 'id' => 'ASC'],
        );
    }

    public function findDefaultForUser(UserInterface $user): ?Calendar
    {
        return $this->findOneBy(['usr' => $user, 'isDefault' => true]);
    }

    /** The calendar mail from this account lands on. */
    public function findForAccount(Account $account): ?Calendar
    {
        return $this->findOneBy(['account' => $account, 'role' => CalendarRole::Account]);
    }

    /**
     * The calendars mirrored from one mail account's provider.
     *
     * Filtered on the role rather than on the account alone, and that is the
     * whole reason this is not findBy(['account' => …]) at the call site: every
     * account also owns a CalendarRole::Account calendar, which mirrors nothing
     * and is where extraction files what it finds in that account's mail.
     * Including it would offer the user the chance to "unsubscribe" from the
     * one calendar the provisioner would immediately make again.
     *
     * @return list<Calendar>
     */
    public function findMirroredForAccount(Account $account): array
    {
        return $this->findBy(
            ['account' => $account, 'role' => CalendarRole::Remote],
            ['sortOrder' => 'ASC', 'id' => 'ASC'],
        );
    }

    /**
     * The calendars mirrored from one connection.
     *
     * No role filter is needed here — an Integration has no calendar other than
     * the ones subscribing created — but it is asked for anyway, so the two
     * halves of the subscribe screen cannot answer "what do we already mirror?"
     * with two different rules.
     *
     * @return list<Calendar>
     */
    public function findMirroredForIntegration(Integration $integration): array
    {
        return $this->findBy(
            ['integration' => $integration, 'role' => CalendarRole::Remote],
            ['sortOrder' => 'ASC', 'id' => 'ASC'],
        );
    }

    /**
     * How many calendars each of a user's connections mirrors, keyed by the
     * connection's id. A connection mirroring none is absent.
     *
     * For the disconnect confirmation in Settings → Integrations: a Nextcloud
     * connection takes its calendars with it, and the sentence says how many.
     *
     * @return array<int,int>
     */
    public function countMirroredByIntegration(UserInterface $user): array
    {
        /** @var list<array{integrationId:int|string,mirrored:int|string}> $rows */
        $rows = $this->createQueryBuilder('calendar')
            ->select('IDENTITY(calendar.integration) AS integrationId', 'COUNT(calendar.id) AS mirrored')
            ->where('calendar.usr = :user')
            ->andWhere('calendar.integration IS NOT NULL')
            ->andWhere('calendar.role = :remote')
            ->groupBy('calendar.integration')
            ->setParameter('user', $user)
            ->setParameter('remote', CalendarRole::Remote)
            ->getQuery()
            ->getArrayResult();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['integrationId']] = (int) $row['mirrored'];
        }

        return $counts;
    }

    /**
     * A user's mirrored calendars pointing at any of these remote ids, from
     * whichever account or connection mirrors them.
     *
     * The unique index on calendars is per connection, so the same Nextcloud
     * calendar reached through a separate CalDAV connection and through the
     * Nextcloud one would be two rows syncing the same events twice. The
     * subscribe screen asks this to refuse the second (#158).
     *
     * @param list<string> $remoteIds
     *
     * @return list<Calendar>
     */
    public function findMirroredForUserByRemoteIds(UserInterface $user, array $remoteIds): array
    {
        if ([] === $remoteIds) {
            return [];
        }

        /** @var list<Calendar> */
        return $this->createQueryBuilder('calendar')
            ->where('calendar.usr = :user')
            ->andWhere('calendar.role = :remote')
            ->andWhere('calendar.remoteId IN (:remoteIds)')
            ->setParameter('user', $user)
            ->setParameter('remote', CalendarRole::Remote)
            ->setParameter('remoteIds', $remoteIds)
            ->getQuery()
            ->getResult();
    }

    public function findOneForUser(UserInterface $user, int $id): ?Calendar
    {
        return $this->findOneBy(['id' => $id, 'usr' => $user]);
    }

    /**
     * The calendar a push notification names, by the channel id it carries.
     *
     * A named method although it is one findOneBy, because of who calls it: two
     * unauthenticated endpoints reachable from the internet, whose entire
     * attribution of a notification to a user's calendar is this lookup. It is
     * unfiltered on purpose — no user, no active flag — since the channel id is
     * 128 bits minted here and the secret is checked immediately after. Adding
     * a filter would only change a refusal into a silent miss.
     *
     * At most one row by construction: uniq_calendar_push_channel_id.
     */
    public function findOneByPushChannel(string $channelId): ?Calendar
    {
        return $this->findOneBy(['pushChannelId' => $channelId]);
    }

    /**
     * Every mirrored calendar push could be registered for, oldest first.
     *
     * The same "mirrored and bound to a remote" definition findDueForSync()
     * uses, deliberately: a calendar the sweep syncs is exactly a calendar push
     * could deliver for, and two definitions of that would drift into a
     * calendar that polls but never registers, or worse the reverse.
     *
     * Unlimited, unlike findDueForSync(). That query dispatches a job per row
     * into a queue shared with mail; this one is walked in a console process
     * that then does nothing at all for a calendar whose channel is live — one
     * column read per row — so capping it would only mean an install's last
     * calendars never getting push.
     *
     * @return list<Calendar>
     */
    public function findMirrored(): array
    {
        return $this->createQueryBuilder('calendar')
            ->where('calendar.role = :remote')
            ->andWhere('calendar.remoteId IS NOT NULL')
            ->setParameter('remote', CalendarRole::Remote)
            ->orderBy('calendar.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Mirrored calendars that have not been synced since $before, longest wait
     * first.
     *
     * QueryBuilder rather than findBy() for one reason: a calendar that has
     * never synced has a null lastSyncedAt, and `lastSyncedAt < :before` is
     * unknown rather than true for a null in SQL — so the naive criterion
     * skips exactly the calendars that most need the sweep, the ones just
     * subscribed to. The IS NULL arm is the whole point of the method.
     *
     * The ordering goes through a COALESCE rather than the column, because
     * Postgres sorts nulls last on an ascending order and the never-synced
     * calendars are the ones that most need to go first — a fresh subscription
     * would otherwise queue behind every established calendar and, at the
     * limit below, behind more of them than the sweep dispatches.
     *
     * Limited so one install with two hundred calendars does not dispatch two
     * hundred jobs into a queue that also carries mail. The remainder is picked
     * up by the next sweep, which is fifteen minutes away.
     *
     * ── The backoff arm ──────────────────────────────────────────────────────
     * A calendar that cannot sync never updates lastSyncedAt, so on the two
     * criteria above it is due again on every single sweep, for as long as it
     * stays broken — which is how three calendars produced 2 193 identical
     * error lines in two days on the install this was written for. Calendars
     * inside a backoff window are excluded here, at the point the work is
     * created, rather than being dispatched and then declined: a job that is
     * queued only to do nothing still costs a worker, still carries a retry
     * policy, and still ends up in the failure transport.
     *
     * ── The slow lane ───────────────────────────────────────────────────────
     * A read-only calendar whose provider refuses every sync token it hands out
     * (Calendar::isInSlowLane()) is due SLOW_LANE_INTERVAL later than the
     * others. Measured from $before rather than from now, so a cutoff in the
     * future ("everything", the command without --stale) still means
     * everything. Spelled out as columns rather than by calling the method,
     * because this is the query and the method cannot run inside it.
     *
     * `syncBackoffUntil IS NULL` is an explicit arm for the same reason the
     * lastSyncedAt one is — a null compares as unknown, not as true, and
     * without it this would skip every healthy calendar and sweep only the
     * broken ones.
     *
     * @return list<Calendar>
     */
    public function findDueForSync(DateTimeImmutable $before, int $limit = 200, ?DateTimeImmutable $now = null): array
    {
        // The left join leaves a calendar mirrored through a connection rather
        // than a mail account untouched; one whose account has its calendars
        // switched off (#575) is not due, however long ago it last synced.
        return $this->createQueryBuilder('calendar')
            ->addSelect('COALESCE(calendar.lastSyncedAt, :epoch) AS HIDDEN dueSince')
            ->leftJoin('calendar.account', 'account')
            ->where('calendar.role = :remote')
            ->andWhere('calendar.remoteId IS NOT NULL')
            ->andWhere('account.id IS NULL OR account.calendarEnabled = true')
            ->andWhere('calendar.lastSyncedAt IS NULL OR calendar.lastSyncedAt < :before')
            ->andWhere('calendar.syncBackoffUntil IS NULL OR calendar.syncBackoffUntil <= :now')
            ->andWhere(
                'calendar.lastSyncedAt IS NULL OR calendar.isReadOnly = false'
                . ' OR calendar.syncTokenRejections < :slowLaneAfter OR calendar.lastSyncedAt < :slowBefore',
            )
            ->setParameter('remote', CalendarRole::Remote)
            ->setParameter('before', $before)
            ->setParameter('now', $now ?? new DateTimeImmutable())
            ->setParameter('epoch', new DateTimeImmutable('@0'))
            ->setParameter('slowLaneAfter', Calendar::SLOW_LANE_AFTER_REJECTIONS)
            ->setParameter('slowBefore', $before->modify('-' . Calendar::SLOW_LANE_INTERVAL))
            ->orderBy('dueSince', SortDirection::Ascending)
            ->addOrderBy('calendar.id', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The calendars of shared mailboxes (#1020): those whose account is one of
     * these, and which belong to that account's owner, so a calendar somebody
     * else attached to the mailbox is never handed out. In the owners' sidebar
     * order, mailbox by mailbox.
     *
     * @param list<int> $accountIds
     *
     * @return list<Calendar>
     */
    public function findForSharedAccounts(array $accountIds): array
    {
        if ([] === $accountIds) {
            return [];
        }

        return $this->createQueryBuilder('calendar')
            ->addSelect('account')
            ->join('calendar.account', 'account')
            ->where('account.id IN (:accounts)')
            ->andWhere('calendar.usr = account.usr')
            ->setParameter('accounts', $accountIds)
            ->orderBy('account.id', SortDirection::Ascending)
            ->addOrderBy('calendar.sortOrder', SortDirection::Ascending)
            ->addOrderBy('calendar.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }
}
