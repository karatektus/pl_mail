<?php

declare(strict_types=1);

namespace App\Repository\Task;

use App\Domain\DTO\Task\TaskQueryFilter;
use App\Domain\Enum\Calendar\SyncState;
use App\Entity\Task\Task;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The reads JMAP for Tasks makes (#870): a user's tasks by id, and Task/query.
 *
 * Every one of them leaves out a row waiting for its remote to hear of its
 * delete, which a client was told is gone (TaskChangeLogListener), and takes
 * steps and finished entries like any other task: the draft has no notion of
 * either, so a client gets them all and reads `plmail.org:parentId` and
 * `plmail.org:occurrenceOf` to place them.
 *
 * @extends ServiceEntityRepository<Task>
 */
class TaskJmapRepository extends ServiceEntityRepository
{
    /**
     * What Task/query may sort by, as the SQL that sorts. A date that is a day
     * counts from its midnight, so a day and an instant on it sort together.
     *
     * @var array<string, string>
     */
    public const array SORTS = [
        'id'        => 't.id',
        'uid'       => 't.uid',
        'title'     => 't.title',
        'due'       => 'COALESCE(t.due_at, t.due_date::timestamp)',
        'start'     => 'COALESCE(t.start_at, t.start_date::timestamp)',
        'sortOrder' => 't.position',
        'priority'  => 't.priority',
        'progress'  => 't.status',
        'created'   => 't.created_at',
        'updated'   => 't.updated_at',
    ];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Task::class);
    }

    /**
     * The user's tasks with these ids, by id. One not theirs, or gone, is not in
     * the answer, so the caller lists it as notFound.
     *
     * @param list<int> $ids
     *
     * @return array<int, Task>
     */
    public function findOwnedByIds(User $user, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Task> $tasks */
        $tasks = $this->createQueryBuilder('t')
            ->where('t.usr = :usr')
            ->andWhere('t.id IN (:ids)')
            ->andWhere('t.syncState <> :pendingDelete')
            ->setParameter('usr', $user)
            ->setParameter('ids', $ids)
            ->setParameter('pendingDelete', SyncState::PendingDelete)
            ->getQuery()
            ->getResult();

        $byId = [];

        foreach ($tasks as $task) {
            $byId[(int) $task->id] = $task;
        }

        return $byId;
    }

    /** The user's task with this id, or null. */
    public function findOneOwned(User $user, int $id): ?Task
    {
        return $this->findOwnedByIds($user, [$id])[$id] ?? null;
    }

    /** Whether a list holds any task a client can see, for TaskList/set's onDestroyRemoveTasks. */
    public function listHasTasks(TaskList $list): bool
    {
        return null !== $this->createQueryBuilder('t')
            ->select('t.id')
            ->where('t.taskList = :list')
            ->andWhere('t.syncState <> :pendingDelete')
            ->setParameter('list', $list)
            ->setParameter('pendingDelete', SyncState::PendingDelete)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The ids of the user's tasks that pass $filter, in the order asked.
     *
     * Raw DBAL because the date sorts coalesce a timestamp and a date, as
     * TaskRepository's pane reads do. All of them, not a page: Task/query
     * needs the total and the position of an anchor, and one person's tasks
     * are a list of hundreds, not of millions.
     *
     * @param list<array{0: string, 1: bool}> $sort property => ascending, each a key of SORTS
     *
     * @return list<int>
     */
    public function queryIds(User $user, TaskQueryFilter $filter, array $sort): array
    {
        $where  = ['t.usr_id = :usr', 't.sync_state <> :pendingDelete'];
        $params = ['usr' => $user->id, 'pendingDelete' => SyncState::PendingDelete->value];
        $types  = [];

        if (null !== $filter->taskListId) {
            $where[]          = 't.task_list_id = :list';
            $params['list']   = $filter->taskListId;
        }

        if (null !== $filter->taskListIds) {
            if ([] === $filter->taskListIds) {
                return [];
            }

            $where[]         = 't.task_list_id IN (:lists)';
            $params['lists'] = $filter->taskListIds;
            $types['lists']  = ArrayParameterType::INTEGER;
        }

        if (null !== $filter->after) {
            $where[]         = 'COALESCE(t.due_at, t.due_date::timestamp) >= :after';
            $params['after'] = $filter->after->format('Y-m-d H:i:s');
        }

        if (null !== $filter->before) {
            $where[]          = 'COALESCE(t.start_at, t.start_date::timestamp, t.due_at, t.due_date::timestamp) < :before';
            $params['before'] = $filter->before->format('Y-m-d H:i:s');
        }

        if (null !== $filter->progress) {
            $where[]            = 't.status IN (:progress)';
            $params['progress'] = $filter->progress;
            $types['progress']  = ArrayParameterType::STRING;
        }

        if (null !== $filter->text) {
            $where[]        = "(t.title ILIKE :text OR COALESCE(t.notes, '') ILIKE :text)";
            $params['text'] = $this->like($filter->text);
        }

        if (null !== $filter->title) {
            $where[]         = 't.title ILIKE :title';
            $params['title'] = $this->like($filter->title);
        }

        if (null !== $filter->description) {
            $where[]               = "COALESCE(t.notes, '') ILIKE :description";
            $params['description'] = $this->like($filter->description);
        }

        if (null !== $filter->uid) {
            $where[]       = 't.uid = :uid';
            $params['uid'] = $filter->uid;
        }

        if (true === $filter->filtersParent) {
            if (null === $filter->parentId) {
                $where[] = 't.parent_id IS NULL';
            } else {
                $where[]          = 't.parent_id = :parent';
                $params['parent'] = $filter->parentId;
                $types['parent']  = Types::INTEGER;
            }
        }

        $order = [];

        foreach ($sort as [$property, $ascending]) {
            $order[] = sprintf('%s %s NULLS LAST', self::SORTS[$property], true === $ascending ? 'ASC' : 'DESC');
        }

        $order[] = 't.id ASC';

        $sql = sprintf('SELECT t.id FROM task t WHERE %s ORDER BY %s', implode(' AND ', $where), implode(', ', $order));

        return array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn($sql, $params, $types));
    }

    /** A substring match, with LIKE's own wildcards taken literally. */
    private function like(string $value): string
    {
        return '%'.addcslashes($value, '%_\\').'%';
    }
}
