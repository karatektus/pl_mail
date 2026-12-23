<?php

declare(strict_types=1);

namespace App\Repository\Crypto\MailboxKey;

use App\Entity\Crypto\MailboxKey;
use App\Entity\Mail\Account;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<MailboxKey>
 */
class MailboxKeyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MailboxKey::class);
    }

    /**
     * A mailbox's keys, the active one first, then the replaced ones newest
     * first.
     *
     * @return list<MailboxKey>
     */
    public function findForAccount(Account $account): array
    {
        return $this->createQueryBuilder('mailboxKey')
            ->where('mailboxKey.account = :account')
            ->setParameter('account', $account)
            ->orderBy('mailboxKey.status', SortDirection::Ascending)
            ->addOrderBy('mailboxKey.id', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The keys of these mailboxes, their accounts fetch-joined.
     *
     * @param list<int> $accountIds
     *
     * @return list<MailboxKey>
     */
    public function findForAccounts(array $accountIds): array
    {
        if ([] === $accountIds) {
            return [];
        }

        return $this->createQueryBuilder('mailboxKey')
            ->addSelect('account')
            ->join('mailboxKey.account', 'account')
            ->where('account.id IN (:accounts)')
            ->setParameter('accounts', $accountIds)
            ->orderBy('account.id', SortDirection::Ascending)
            ->addOrderBy('mailboxKey.id', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Ids of the accounts that have a key of their own: their addresses are
     * the mailbox key's, and no person's keyring covers them any more.
     *
     * @return list<int>
     */
    public function findAccountIdsWithKey(): array
    {
        /** @var list<array{id: int|string}> $rows */
        $rows = $this->createQueryBuilder('mailboxKey')
            ->select('DISTINCT IDENTITY(mailboxKey.account) AS id')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** @return list<MailboxKey> */
    public function findAllWithAccounts(): array
    {
        return $this->createQueryBuilder('mailboxKey')
            ->addSelect('account')
            ->join('mailboxKey.account', 'account')
            ->orderBy('mailboxKey.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }
}
