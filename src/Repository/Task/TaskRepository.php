<?php

declare(strict_types=1);

namespace App\Repository\Task;

use App\Domain\Enum\Calendar\SyncState;
use App\Domain\Enum\Task\TaskStatus;
use App\Entity\Task\Task;
use App\Entity\Task\TaskAlertDelivery;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use App\Jmap\Account\Owner;
use SortDirection;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<Task>
 */
class TaskRepository extends ServiceEntityRepository
{
    /**
     * What one pane read returns at most.
     *
     * A cap rather than a pager: the pane is a side column, and a list that has
     * outgrown this many open tasks is not being read top to bottom. The oldest
     * due dates come first, so what falls off the end is what is furthest away.
     */
    public const int PANE_LIMIT = 500;

    /**
     * The conditions every pane read shares, so what counts as "on the pane"
     * cannot drift between the two reads below. Steps show inside their task,
     * and a row waiting for the remote to confirm its delete is gone already.
     */
    private const string PANE_BASE = <<<'SQL'
        t.usr_id = :usr
        AND t.parent_id IS NULL
        AND t.sync_state <> :pendingDelete
        SQL;

    /** Soonest first, undated last, whichever of the two columns holds the date. */
    private const string PANE_ORDER = 'COALESCE(t.due_at, t.due_date::timestamp) ASC NULLS LAST, t.id ASC';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Task::class);
    }

    /**
     * The open tasks of one list, or of all of them, soonest first; or its
     * finished ones, the latest first. The pane sorts the open ones into its groups.
     *
     * Raw DBAL for the ids because the order coalesces a timestamp and a date. The
     * rows are then hydrated by id so a caller gets the same entities every other
     * read hands out.
     *
     * @return list<Task>
     */
    public function findForList(User $user, ?TaskList $list, bool $finished, int $offset = 0, int $limit = self::PANE_LIMIT): array
    {
        [$where, $params, $types] = $this->listConditions($user, $list, $finished);

        return $this->hydrate($where, $params, $types, true === $finished ? 't.completed_at DESC NULLS LAST, t.id DESC' : self::PANE_ORDER, $offset, $limit);
    }

    /** How many findForList() has in all, for a group drawn before its rows are read. */
    public function countForList(User $user, ?TaskList $list, bool $finished): int
    {
        [$where, $params, $types] = $this->listConditions($user, $list, $finished);

        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            sprintf('SELECT COUNT(*) FROM task t WHERE %s', implode(' AND ', $where)),
            $params,
            $types,
        );
    }

    /**
     * Every task of a synced list, made local on another list: TaskListTransfer's
     * move, in two statements rather than one entity per task, since a To Do list
     * can hold thousands.
     *
     * A task deleted here and never told to the server is just gone, with nothing
     * left to tell. A uid is unique within a list, and transferring a list a
     * second time, after subscribing to it again, brings the same uids to the same
     * list: those get new ones. Nothing outside a local list reads them.
     */
    public function moveAllToLocalList(TaskList $from, TaskList $to): void
    {
        $db = $this->getEntityManager()->getConnection();

        $db->executeStatement(
            'DELETE FROM task WHERE task_list_id = :from AND sync_state = :pendingDelete',
            ['from' => $from->id, 'pendingDelete' => SyncState::PendingDelete->value],
        );

        $db->executeStatement(
            <<<'SQL'
                UPDATE task SET
                    task_list_id   = :to,
                    uid            = CASE WHEN EXISTS (
                                         SELECT 1 FROM task there
                                         WHERE there.task_list_id = :to AND there.uid_hash = task.uid_hash
                                     ) THEN gen_random_uuid()::text ELSE task.uid END,
                    remote_id      = NULL,
                    remote_etag    = NULL,
                    remote_payload = NULL,
                    sync_state     = :clean
                WHERE task_list_id = :from
                SQL,
            ['from' => $from->id, 'to' => $to->id, 'clean' => SyncState::Clean->value],
        );
    }

    /** @return array{list<string>, array<string, mixed>, array<string, mixed>} */
    private function listConditions(User $user, ?TaskList $list, bool $finished): array
    {
        $where  = [self::PANE_BASE, 't.status IN (:statuses)'];
        $types  = ['statuses' => ArrayParameterType::STRING];
        // One list is read as its owner's: a shared mailbox's (#1023) holds
        // the mailbox owner's tasks. The caller has checked the reader may.
        $params = $this->baseParams(null !== $list ? $list->usr : $user) + [
            'statuses' => true === $finished
                ? [TaskStatus::Completed->value, TaskStatus::Cancelled->value]
                : self::openStatuses(),
        ];

        if (null !== $list) {
            $where[]        = 't.task_list_id = :list';
            $params['list'] = $list->id;
        }

        return [$where, $params, $types];
    }

    /**
     * What My Day draws from: open and due, starting or reminding today, open
     * and overdue, or finished today.
     *
     * The window is the reader's day as two instants, and `today` the same day
     * as a date, because the two kinds of column need the two forms — see
     * Task's class docblock. The pane sorts these into its groups.
     *
     * @return list<Task>
     */
    public function findForMyDay(
        User $user,
        DateTimeImmutable $dayStart,
        DateTimeImmutable $dayEnd,
        string $today,
    ): array {
        $where = [
            self::PANE_BASE,
            <<<'SQL'
            (
                (
                    t.status IN (:open)
                    AND (
                        t.due_date <= :today
                        OR t.due_at < :dayEnd
                        OR t.start_date = :today
                        OR (t.start_at >= :dayStart AND t.start_at < :dayEnd)
                        OR (t.reminder_at >= :dayStart AND t.reminder_at < :dayEnd)
                    )
                )
                OR (t.status IN (:done) AND t.completed_at >= :dayStart AND t.completed_at < :dayEnd)
            )
            SQL,
        ];

        $params = $this->baseParams($user) + [
            'open'     => self::openStatuses(),
            'done'     => [TaskStatus::Completed->value, TaskStatus::Cancelled->value],
            'today'    => $today,
            'dayStart' => $dayStart,
            'dayEnd'   => $dayEnd,
        ];

        $types = [
            'open'     => ArrayParameterType::STRING,
            'done'     => ArrayParameterType::STRING,
            'dayStart' => Types::DATETIME_IMMUTABLE,
            'dayEnd'   => Types::DATETIME_IMMUTABLE,
        ];

        return $this->hydrate($where, $params, $types, self::PANE_ORDER);
    }

    /**
     * What the pusher owes the remote. Parents before their steps, so a step's
     * RELATED-TO never names a task the server has not been told about, then the
     * deletes the other way round, so a step leaves before the task it hung from.
     *
     * @return list<Task>
     */
    public function findPendingSync(TaskList $list): array
    {
        return $this->createQueryBuilder('task')
            ->where('task.taskList = :list')
            ->andWhere('task.syncState <> :clean')
            ->setParameter('list', $list)
            ->setParameter('clean', SyncState::Clean)
            ->addSelect(
                'CASE WHEN task.syncState <> :delete AND task.parent IS NULL THEN 0 '
                . 'WHEN task.syncState <> :delete THEN 1 '
                . 'WHEN task.parent IS NOT NULL THEN 2 ELSE 3 END AS HIDDEN pushOrder',
            )
            ->addOrderBy('pushOrder', SortDirection::Ascending)
            ->addOrderBy('task.id', SortDirection::Ascending)
            ->setParameter('delete', SyncState::PendingDelete)
            ->getQuery()
            ->getResult();
    }

    /**
     * Open tasks whose reminder has come due and has not gone out.
     *
     * The anti-join saves the claim a statement for each row it would refuse; the
     * claim stays the guarantee. A step has no reminder of its own to the pane, but
     * one from another client is still a reminder somebody set.
     *
     * @return list<Task>
     */
    public function findDueReminders(DateTimeImmutable $from, DateTimeImmutable $to, int $limit = 500): array
    {
        return $this->createQueryBuilder('task')
            ->leftJoin(TaskAlertDelivery::class, 'delivery', 'ON', 'delivery.task = task AND delivery.reminderAt = task.reminderAt')
            ->where('task.reminderAt > :from')
            ->andWhere('task.reminderAt <= :to')
            ->andWhere('task.status IN (:open)')
            ->andWhere('task.syncState <> :pendingDelete')
            ->andWhere('delivery.id IS NULL')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('open', self::openStatuses())
            ->setParameter('pendingDelete', SyncState::PendingDelete)
            ->orderBy('task.reminderAt', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** The newest finished entry of a repeating task; see TaskWriter::reopen(). */
    public function findLatestOccurrence(Task $task): ?Task
    {
        return $this->findOneBy(['occurrenceOf' => $task], ['completedAt' => 'DESC', 'id' => 'DESC']);
    }

    public function findOneByRemoteId(TaskList $list, string $remoteId): ?Task
    {
        return $this->findOneBy(['taskList' => $list, 'remoteId' => $remoteId]);
    }

    public function findOneByUid(TaskList $list, string $uid): ?Task
    {
        return '' === $uid ? null : $this->findOneBy(['taskList' => $list, 'uid' => $uid]);
    }

    /** @return list<Task> what a full read can find to be gone */
    public function findWithRemoteId(TaskList $list): array
    {
        return $this->createQueryBuilder('task')
            ->where('task.taskList = :list')
            ->andWhere('task.remoteId IS NOT NULL')
            ->setParameter('list', $list)
            ->getQuery()
            ->getResult();
    }

    /** @return array{usr: int|null, pendingDelete: string} */
    private function baseParams(User $user): array
    {
        return ['usr' => $user->id, 'pendingDelete' => SyncState::PendingDelete->value];
    }

    /** @return list<string> */
    private static function openStatuses(): array
    {
        return [TaskStatus::NeedsAction->value, TaskStatus::InProcess->value];
    }

    /**
     * @param list<string>         $where
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return list<Task>
     */
    private function hydrate(array $where, array $params, array $types, string $order, int $offset = 0, int $limit = self::PANE_LIMIT): array
    {
        $sql = sprintf(
            'SELECT t.id FROM task t WHERE %s ORDER BY %s LIMIT %d OFFSET %d',
            implode(' AND ', $where),
            $order,
            max(1, $limit),
            max(0, $offset),
        );

        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn($sql, $params, $types);

        if ([] === $ids) {
            return [];
        }

        // findBy has no idea about the order above, so it is put back by id.
        $byId = [];

        foreach ($this->findBy(['id' => $ids]) as $task) {
            $byId[$task->id] = $task;
        }

        $tasks = [];

        foreach ($ids as $id) {
            if (true === isset($byId[(int) $id])) {
                $tasks[] = $byId[(int) $id];
            }
        }

        return $tasks;
    }

    /**
     * Open tasks added since a moment, and open tasks falling due within a
     * window — a workspace tab's "new" count and its "happening soon" mark
     * (#783): the lists WorkspaceScope::taskListIds() gives it.
     *
     * $soonAfter leaves out what was already within the window at an earlier
     * moment (the last visit), so a visit clears the mark. Null is none.
     *
     * @param list<int>|null $listIds a workspace's task lists; null is all
     *
     * @return array{added: int, soon: int}
     */
    public function countNewsForWorkspace(User $user, ?array $listIds, DateTimeImmutable $since, DateTimeImmutable $now, DateTimeImmutable $soonUntil, ?DateTimeImmutable $soonAfter = null, ?string $today = null, bool $todaySince = true): array
    {
        $scope  = '';
        $params = [
            'user'  => $user->id,
            'since' => $since->format('Y-m-d H:i:s'),
            'now'   => $now->format('Y-m-d H:i:s'),
            'until' => $soonUntil->format('Y-m-d H:i:s'),
            'after' => ($soonAfter ?? $now)->format('Y-m-d H:i:s'),
            'done'  => TaskStatus::Completed->value,
            'today' => $today ?? $now->format('Y-m-d'),
        ];
        $types = [];

        if (null !== $listIds) {
            $scope = ' AND l.id IN (:lists)';
            $params['lists'] = [] === $listIds ? [0] : $listIds;
            $types['lists']  = ArrayParameterType::INTEGER;
        }

        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE t.created_at > :since) AS added,
                    COUNT(*) FILTER (WHERE (t.due_at >= :now AND t.due_at < :until AND t.due_at >= :after)'
                . ($todaySince ? ' OR (t.due_at IS NULL AND t.due_date = :today)' : '') . ') AS soon
               FROM task t
               JOIN task_list l ON l.id = t.task_list_id
              WHERE l.usr_id = :user
                AND t.status <> :done' . $scope,
            $params,
            $types,
        );

        return ['added' => (int) ($row['added'] ?? 0), 'soon' => (int) ($row['soon'] ?? 0)];
    }

    /**
     * Whether an open task falls due between now and $until (or is due today
     * with no time), and when the first one with a time after $until falls
     * due — the task half of WorkspaceNews::pulse(), in one read (#783).
     *
     * @return array{soon: int, next: DateTimeImmutable|null}
     */
    public function soonAndNext(User $user, DateTimeImmutable $now, DateTimeImmutable $until, string $today): array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE (t.due_at >= :now AND t.due_at < :until) OR (t.due_at IS NULL AND t.due_date = :today)) AS soon,
                    MIN(t.due_at) FILTER (WHERE t.due_at >= :until) AS next
               FROM task t
               JOIN task_list l ON l.id = t.task_list_id
              WHERE l.usr_id = :user
                AND t.status <> :done',
            [
                'user'  => $user->id,
                'now'   => $now->format('Y-m-d H:i:s'),
                'until' => $until->format('Y-m-d H:i:s'),
                'today' => $today,
                'done'  => TaskStatus::Completed->value,
            ],
        );

        return [
            'soon' => (int) ($row['soon'] ?? 0),
            'next' => is_string($row['next'] ?? null) ? new DateTimeImmutable($row['next'], new \DateTimeZone('UTC')) : null,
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

        $rows = $this->createQueryBuilder('task')
            ->select('task.id AS id', 'IDENTITY(holder.account) AS accountId', 'IDENTITY(holder.integration) AS integrationId')
            ->join('task.taskList', 'holder')
            ->where('task.usr = :user')
            ->andWhere('task.id IN (:ids)')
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
}
