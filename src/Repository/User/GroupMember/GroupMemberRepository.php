<?php

declare(strict_types=1);

namespace App\Repository\User\GroupMember;

use App\Entity\User\GroupMember;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GroupMember>
 */
class GroupMemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GroupMember::class);
    }

    /**
     * Take a removed person out of every group.
     *
     * Users are soft-deleted, so the database cascade never fires for them,
     * and a tombstone left in a group would keep "Deleted User 12" in its
     * member list and — once groups give access — in every count of who can
     * read a mailbox.
     */
    public function deleteAllForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('m')
            ->delete()
            ->where('m.usr = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }
}
