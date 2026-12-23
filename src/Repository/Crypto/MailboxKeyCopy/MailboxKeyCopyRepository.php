<?php

declare(strict_types=1);

namespace App\Repository\Crypto\MailboxKeyCopy;

use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\MailboxKeyCopy;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<MailboxKeyCopy>
 */
class MailboxKeyCopyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MailboxKeyCopy::class);
    }

    /**
     * The copies of these keys, with their holders and receiving keys.
     *
     * @param list<MailboxKey> $keys
     *
     * @return list<MailboxKeyCopy>
     */
    public function findForKeys(array $keys): array
    {
        if ([] === $keys) {
            return [];
        }

        return $this->createQueryBuilder('copy')
            ->addSelect('holder', 'receiving')
            ->join('copy.usr', 'holder')
            ->join('copy.receivingKey', 'receiving')
            ->where('copy.mailboxKey IN (:keys)')
            ->setParameter('keys', $keys)
            ->orderBy('copy.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * A person's copies, with their keys and the keys' accounts.
     *
     * @return list<MailboxKeyCopy>
     */
    public function findForUser(User $user): array
    {
        return $this->createQueryBuilder('copy')
            ->addSelect('mailboxKey', 'account', 'receiving')
            ->join('copy.mailboxKey', 'mailboxKey')
            ->join('mailboxKey.account', 'account')
            ->join('copy.receivingKey', 'receiving')
            ->where('copy.usr = :usr')
            ->setParameter('usr', $user)
            ->orderBy('copy.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function findOneFor(MailboxKey $key, User $user): ?MailboxKeyCopy
    {
        return $this->findOneBy(['mailboxKey' => $key, 'usr' => $user]);
    }
}
