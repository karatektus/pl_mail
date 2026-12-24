<?php

declare(strict_types=1);

namespace App\Repository\Mail\Message;

use App\Entity\Mail\Message;
use App\Entity\Mail\MessageLocation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * Messages that are on the wrong side of a Gmail account and another one (#842):
 * stored twice, once on each, or filed by Gmail under an account it does not
 * collect for.
 *
 * Whether two such rows really are one message is GmailTwinMerger's to say; a
 * shared Message-ID is also what a mail from one of the accounts to the other
 * has.
 *
 * Accounts by id: the caller clears the entity manager between pages.
 *
 * @extends ServiceEntityRepository<Message>
 */
class MessageGmailTwinRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Message::class);
    }

    public function countTwins(int $carrierId, int $accountId): int
    {
        return (int) $this->twins($carrierId, $accountId)
            ->select('COUNT(m.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The Gmail account's rows of such pairs, a page at a time in id order.
     *
     * @return list<int>
     */
    public function findTwinIds(int $carrierId, int $accountId, int $afterId, int $limit): array
    {
        return array_map(intval(...), $this->twins($carrierId, $accountId)
            ->select('m.id')
            ->andWhere('m.id > :afterId')
            ->setParameter('afterId', $afterId)
            ->orderBy('m.id', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult());
    }

    public function countFiledByGmail(int $accountId): int
    {
        return (int) $this->filedByGmail($accountId)
            ->select('COUNT(m.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The account's rows Gmail built and the account has no copy of, a page at
     * a time in id order: the opposite of GmailifyLinks::isOwnCopy().
     *
     * @return list<int>
     */
    public function findFiledByGmailIds(int $accountId, int $afterId, int $limit): array
    {
        return array_map(intval(...), $this->filedByGmail($accountId)
            ->select('m.id')
            ->andWhere('m.id > :afterId')
            ->setParameter('afterId', $afterId)
            ->orderBy('m.id', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult());
    }

    private function filedByGmail(int $accountId): QueryBuilder
    {
        return $this->createQueryBuilder('m')
            ->where('IDENTITY(m.account) = :accountId')
            ->andWhere('m.gmailCarrierAccount IS NOT NULL')
            ->andWhere("m.gmailId IS NOT NULL AND m.gmailId <> ''")
            ->andWhere('m.jmapId IS NULL AND m.graphId IS NULL AND m.providerThreadKey IS NOT NULL')
            ->andWhere('NOT EXISTS (SELECT l.id FROM ' . MessageLocation::class . ' l WHERE l.message = m)')
            ->setParameter('accountId', $accountId);
    }

    /**
     * Left out: an unsent draft, a row with a label change Gmail has not
     * confirmed, and one pinned or snoozed, alone or with its conversation.
     * Pins and snoozes are plMail's own and live on the row or the thread the
     * merge would erase, so that mail stays listed twice rather than losing
     * them.
     */
    private function twins(int $carrierId, int $accountId): QueryBuilder
    {
        return $this->createQueryBuilder('m')
            ->leftJoin('m.thread', 't')
            ->where('IDENTITY(m.account) = :carrierId')
            ->andWhere("m.gmailId IS NOT NULL AND m.gmailId <> ''")
            ->andWhere("m.messageId IS NOT NULL AND m.messageId <> ''")
            ->andWhere('m.sentAt IS NOT NULL')
            ->andWhere('m.labelsTouchedAt IS NULL')
            ->andWhere('m.pinnedAt IS NULL AND m.snoozedUntil IS NULL')
            ->andWhere('t.id IS NULL OR (t.pinnedAt IS NULL AND t.snoozedUntil IS NULL)')
            ->andWhere('EXISTS (SELECT twin.id FROM ' . Message::class . ' twin WHERE IDENTITY(twin.account) = :accountId AND twin.messageId = m.messageId)')
            ->setParameter('carrierId', $carrierId)
            ->setParameter('accountId', $accountId);
    }
}
