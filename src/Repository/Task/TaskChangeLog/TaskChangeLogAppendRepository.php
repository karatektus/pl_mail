<?php

declare(strict_types=1);

namespace App\Repository\Task\TaskChangeLog;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Writing task_change_log, for the listener that records changes as Doctrine
 * flushes — and the two reads that listener needs while it can still make them.
 *
 * Raw DBAL on the connection for CalendarChangeLogAppendRepository's reason: the
 * listener runs inside the flush, where it can neither flush again nor lean on
 * the entity manager it is listening to.
 */
final readonly class TaskChangeLogAppendRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /** @param array<string, mixed> $row column => value */
    public function append(array $row): void
    {
        $this->connection->insert('task_change_log', $row);
    }

    /**
     * The tasks the database will take with these rows, which Doctrine never
     * hears of: a list's tasks go with the list, a task's steps and finished
     * entries with the task, all through ON DELETE CASCADE. Read during onFlush,
     * before the delete runs, so each can be logged as gone — left out, a phone
     * would keep every task of a deleted list forever.
     *
     * Rows already waiting to be deleted at their remote are left out: they were
     * logged as gone when they were marked.
     *
     * @param list<int> $listIds
     * @param list<int> $taskIds
     *
     * @return list<array{id: int, task_list_id: int, usr_id: int}>
     */
    public function cascadedTasks(array $listIds, array $taskIds): array
    {
        if ([] === $listIds && [] === $taskIds) {
            return [];
        }

        /** @var list<array{id: int|string, task_list_id: int|string, usr_id: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT id, task_list_id, usr_id FROM task
                WHERE (task_list_id IN (:lists) OR parent_id IN (:tasks) OR occurrence_of_id IN (:tasks))
                  AND sync_state <> 'pendingDelete'
                SQL,
            ['lists' => [] === $listIds ? [0] : $listIds, 'tasks' => [] === $taskIds ? [0] : $taskIds],
            ['lists' => ArrayParameterType::INTEGER, 'tasks' => ArrayParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'task_list_id' => (int) $row['task_list_id'], 'usr_id' => (int) $row['usr_id']],
            $rows,
        );
    }
}
