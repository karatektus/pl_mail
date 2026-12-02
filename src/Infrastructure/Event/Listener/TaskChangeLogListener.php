<?php

declare(strict_types=1);

namespace App\Infrastructure\Event\Listener;

use App\Domain\Enum\Calendar\CalendarChangeKind;
use App\Domain\Enum\Calendar\SyncState;
use App\Entity\Task\Task;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Repository\Task\TaskChangeLog\TaskChangeLogAppendRepository;
use App\Service\Task\Change\TaskChangeTracker;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Writes the task change log from inside the flush that causes the change (#870).
 *
 * CalendarChangeLogListener's design, and for its reasons: Task and TaskList
 * have public mutable properties that the web, the sync and TaskWriter all
 * assign, so asking Doctrine what changed is the only way to be complete. The
 * ignore lists are ignore lists, so a field added later is logged by default;
 * onFlush collects and postFlush writes plain SQL, so an insert has its id and
 * nobody's flush is re-run.
 *
 * ── What a client sees as gone ────────────────────────────────────────────
 *
 * TaskWriter does not remove a task the remote still holds: it marks it
 * PendingDelete, and the row stays until the remote has heard. Every reader
 * skips such a row, so the mark is the destruction a client has to be told of,
 * and the row's later removal is not news. A stand-in left on a list by a move
 * is inserted already marked, and is never news at all.
 *
 * The database deletes some rows itself: a list's tasks with the list, a task's
 * steps and finished entries with the task. Doctrine never schedules those, so
 * they are read before the delete runs and logged here, or a phone would keep
 * them for ever.
 *
 * ── Which list is the default ─────────────────────────────────────────────
 *
 * TaskList.isDefault is where new tasks land, which is the user's choice
 * (User::SETTING_TASKS_ADD_TO) rather than a column of the list. Changing it
 * changes two lists for a client, so a move of that setting is logged as both.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class TaskChangeLogListener
{
    /** Movement no client can observe: sync bookkeeping and timestamps. */
    private const array IGNORED_TASK = [
        'createdAt',
        'updatedAt',
        'syncState',
        'remoteId',
        'remoteEtag',
        'remotePayload',
    ];

    /** The TaskList equivalent: what is left is the name, colour, order and the flags. */
    private const array IGNORED_LIST = [
        'createdAt',
        'updatedAt',
        'account',
        'integration',
        'remoteId',
        'syncToken',
        'lastSyncedAt',
        'lastSyncError',
        'syncFailureCount',
        'syncBackoffUntil',
    ];

    /**
     * Rows to write once the flush has finished. A deferred entity is an insert
     * whose id the flush has yet to assign.
     *
     * @var list<array{user: int, list: ?int, listEntity: ?TaskList, task: ?int, taskEntity: ?Task, isTask: bool, kind: CalendarChangeKind}>
     */
    private array $pending = [];

    public function __construct(
        private readonly TaskChangeLogAppendRepository $changeLog,
        private readonly TaskChangeTracker $tracker,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // A flush that threw never reached postFlush; its rows describe changes
        // the database rolled back. CalendarChangeLogListener says more.
        $this->pending = [];

        $uow = $args->getObjectManager()->getUnitOfWork();

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Task && SyncState::PendingDelete !== $entity->syncState) {
                $this->queueTask($entity, CalendarChangeKind::Created, defer: true);
            }

            if ($entity instanceof TaskList) {
                $this->queueList($entity, CalendarChangeKind::Created);
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Task) {
                $this->queueTaskUpdate($entity, $uow->getEntityChangeSet($entity));
            }

            if ($entity instanceof TaskList && [] !== array_diff(array_keys($uow->getEntityChangeSet($entity)), self::IGNORED_LIST)) {
                $this->queueList($entity, CalendarChangeKind::Updated);
            }

            if ($entity instanceof User) {
                $this->queueLanding($entity, $uow->getEntityChangeSet($entity));
            }
        }

        $deletedLists = [];
        $deletedTasks = [];

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Task) {
                $deletedTasks[] = (int) $entity->id;

                // Already reported gone when it was marked.
                if (SyncState::PendingDelete !== $entity->syncState) {
                    $this->queueTask($entity, CalendarChangeKind::Destroyed);
                }
            }

            if ($entity instanceof TaskList) {
                $deletedLists[] = (int) $entity->id;
                $this->queueList($entity, CalendarChangeKind::Destroyed);
            }
        }

        $this->queueCascades($deletedLists, $deletedTasks);
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->pending) {
            return;
        }

        $rows          = $this->pending;
        $this->pending = [];
        $now           = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        foreach ($rows as $row) {
            $listId = $row['list'] ?? $row['listEntity']?->id;
            $taskId = $row['task'] ?? $row['taskEntity']?->id;

            // A task row whose id never arrived could never be fetched.
            if (null === $listId || (true === $row['isTask'] && null === $taskId)) {
                continue;
            }

            $this->changeLog->append([
                'user_id'      => $row['user'],
                'task_list_id' => $listId,
                'task_id'      => true === $row['isTask'] ? $taskId : null,
                'change_kind'  => $row['kind']->value,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);

            $this->tracker->touch($row['user']);
        }
    }

    /** @param array<string, mixed> $changeSet */
    private function queueTaskUpdate(Task $task, array $changeSet): void
    {
        if (true === array_key_exists('syncState', $changeSet)) {
            /** @var array{0: mixed, 1: mixed} $state */
            $state = $changeSet['syncState'];

            // The enum, or its value: Doctrine's change set for an enum column
            // holds what it compares, which is not always the case object.
            $after = $state[1] instanceof SyncState ? $state[1] : SyncState::tryFrom(is_string($state[1]) ? $state[1] : '');

            if (SyncState::PendingDelete === $after) {
                $this->queueTask($task, CalendarChangeKind::Destroyed);

                return;
            }
        }

        // Invisible either way while it waits to be deleted.
        if (SyncState::PendingDelete === $task->syncState) {
            return;
        }

        if ([] !== array_diff(array_keys($changeSet), self::IGNORED_TASK)) {
            $this->queueTask($task, CalendarChangeKind::Updated);
        }
    }

    /**
     * The default moved from one list to another, as a client sees it.
     *
     * @param array<string, mixed> $changeSet
     */
    private function queueLanding(User $user, array $changeSet): void
    {
        if (false === array_key_exists('settings', $changeSet) || null === $user->id) {
            return;
        }

        /** @var array{0: mixed, 1: mixed} $settings */
        $settings = $changeSet['settings'];
        $before   = is_array($settings[0]) ? ($settings[0][User::SETTING_TASKS_ADD_TO] ?? null) : null;
        $after    = is_array($settings[1]) ? ($settings[1][User::SETTING_TASKS_ADD_TO] ?? null) : null;

        if ($before === $after) {
            return;
        }

        foreach ([$before, $after] as $listId) {
            if (true === is_numeric($listId)) {
                $this->pending[] = $this->row((int) $user->id, (int) $listId, null, null, null, false, CalendarChangeKind::Updated);
            }
        }
    }

    /**
     * @param list<int> $lists lists being deleted
     * @param list<int> $tasks tasks being deleted
     */
    private function queueCascades(array $lists, array $tasks): void
    {
        $lists = array_values(array_filter($lists));
        $tasks = array_values(array_filter($tasks));

        foreach ($this->changeLog->cascadedTasks($lists, $tasks) as $row) {
            // Scheduled itself, and already queued above.
            if (true === in_array($row['id'], $tasks, true)) {
                continue;
            }

            $this->pending[] = $this->row($row['usr_id'], $row['task_list_id'], null, $row['id'], null, true, CalendarChangeKind::Destroyed);
        }
    }

    private function queueTask(Task $task, CalendarChangeKind $kind, bool $defer = false): void
    {
        $userId = $task->usr->id;
        $listId = $task->taskList->id;

        if (null === $userId) {
            return;
        }

        $this->pending[] = $this->row(
            $userId,
            $listId,
            null === $listId ? $task->taskList : null,
            true === $defer ? null : $task->id,
            true === $defer ? $task : null,
            true,
            $kind,
        );
    }

    /**
     * The id is taken now whenever there is one: by postFlush a removed list
     * reports null, and its tombstone would be the row dropped.
     */
    private function queueList(TaskList $list, CalendarChangeKind $kind): void
    {
        $userId = $list->usr->id;

        if (null === $userId) {
            return;
        }

        $this->pending[] = $this->row($userId, $list->id, null === $list->id ? $list : null, null, null, false, $kind);
    }

    /** @return array{user: int, list: ?int, listEntity: ?TaskList, task: ?int, taskEntity: ?Task, isTask: bool, kind: CalendarChangeKind} */
    private function row(int $user, ?int $list, ?TaskList $listEntity, ?int $task, ?Task $taskEntity, bool $isTask, CalendarChangeKind $kind): array
    {
        return [
            'user'       => $user,
            'list'       => $list,
            'listEntity' => $listEntity,
            'task'       => $task,
            'taskEntity' => $taskEntity,
            'isTask'     => $isTask,
            'kind'       => $kind,
        ];
    }
}
