<?php

declare(strict_types=1);

namespace App\Repository\Mail\MailboxActivity;

use App\Entity\Mail\Account;
use App\Entity\Mail\MailboxActivity;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<MailboxActivity>
 */
class MailboxActivityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MailboxActivity::class);
    }

    /**
     * One page of a mailbox's log, newest first; `$before` is the id of the
     * last line of the page before, for Older.
     *
     * @return list<MailboxActivity>
     */
    public function findPage(Account $account, ?int $before, int $limit): array
    {
        $qb = $this->createQueryBuilder('a')
            ->leftJoin('a.actor', 'u')->addSelect('u')
            ->where('a.account = :account')
            ->setParameter('account', $account)
            ->orderBy('a.id', SortDirection::Descending)
            ->setMaxResults($limit);

        if (null !== $before) {
            $qb->andWhere('a.id < :before')->setParameter('before', $before);
        }

        /** @var list<MailboxActivity> */
        return $qb->getQuery()->getResult();
    }

    /** Take out every line older than the retention period; how many went. */
    public function deleteOlderThan(DateTimeImmutable $cutoff): int
    {
        return (int) $this->createQueryBuilder('a')
            ->delete()
            ->where('a.createdAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();
    }
}
