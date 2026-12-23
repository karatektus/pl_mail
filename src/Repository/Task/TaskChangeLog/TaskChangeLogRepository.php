<?php

declare(strict_types=1);

namespace App\Repository\Task\TaskChangeLog;

use App\Entity\Task\TaskChangeLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * Reading the task change log: one user's rows, about tasks or about lists.
 *
 * The two kinds are told apart by whether task_id is null, as on the calendar
 * side, and every read filters on it: a renamed list reported to Task/changes
 * would be an id no Task/get can find.
 *
 * @extends ServiceEntityRepository<TaskChangeLog>
 */
final class TaskChangeLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TaskChangeLog::class);
    }

    /** The newest sequence of one kind for a user: 0 when nothing is logged. */
    public function latestSequence(int $userId, bool $lists): int
    {
        return $this->aggregate($this->scoped($userId, $lists), 'MAX');
    }

    /**
     * The newest sequence of either kind for a user: 0 when nothing is logged.
     *
     * What the web tasks pane is drawn at and the `tasks.changed` nudge carries.
     * The pane shows lists and tasks together, so a change to either is one it
     * has to hear, and one number over both is what lets it tell a change it
     * has drawn from one it has not.
     */
    public function latestSequenceForUser(int $userId): int
    {
        return $this->aggregate(
            $this->createQueryBuilder('c')->where('c.userId = :userId')->setParameter('userId', $userId),
            'MAX',
        );
    }

    /** The oldest sequence still retained, for telling a pruned token apart. */
    public function oldestSequence(int $userId, bool $lists): int
    {
        return $this->aggregate($this->scoped($userId, $lists), 'MIN');
    }

    /**
     * Rows strictly newer than $since, oldest first, one more than $limit so
     * the caller can tell whether more remain.
     *
     * @return list<TaskChangeLog>
     */
    public function changesSince(int $userId, bool $lists, int $since, int $limit): array
    {
        /** @var list<TaskChangeLog> $rows */
        $rows = $this->scoped($userId, $lists)
            ->andWhere('c.sequence > :since')
            ->setParameter('since', $since)
            ->orderBy('c.sequence', SortDirection::Ascending)
            ->setMaxResults($limit + 1)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    private function scoped(int $userId, bool $lists): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->where('c.userId = :userId')
            ->andWhere(true === $lists ? 'c.taskId IS NULL' : 'c.taskId IS NOT NULL')
            ->setParameter('userId', $userId);
    }

    private function aggregate(QueryBuilder $builder, string $aggregate): int
    {
        $result = $builder
            ->select(sprintf('%s(c.sequence)', $aggregate))
            ->getQuery()
            ->getSingleScalarResult();

        return null === $result ? 0 : (int) $result;
    }
}
