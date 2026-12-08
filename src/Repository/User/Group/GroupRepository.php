<?php

declare(strict_types=1);

namespace App\Repository\User\Group;

use App\Entity\User\Group;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Group>
 */
class GroupRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Group::class);
    }

    /**
     * Every group by name, members fetched in the same query: the admin list
     * shows each group's members, and one query per group would grow with the
     * team.
     *
     * @return list<Group>
     */
    public function findAllOrdered(): array
    {
        return $this->withMembers()
            ->orderBy('LOWER(g.name)')
            ->getQuery()
            ->getResult();
    }

    /**
     * The groups whose members are chosen by hand — the ones the user form may
     * offer.
     *
     * @return list<Group>
     */
    public function findManual(): array
    {
        return $this->withMembers()
            ->where('g.ssoValue IS NULL')
            ->orderBy('LOWER(g.name)')
            ->getQuery()
            ->getResult();
    }

    /**
     * The groups a sign-in through the provider keeps in step.
     *
     * @return list<Group>
     */
    public function findFollowingSso(): array
    {
        return $this->withMembers()
            ->where('g.ssoValue IS NOT NULL')
            ->orderBy('LOWER(g.name)')
            ->getQuery()
            ->getResult();
    }

    /**
     * The groups a person is in, whatever team features says — see
     * App\Service\User\UserGroups for the answer that honours the switch.
     *
     * @return list<Group>
     */
    public function findForUser(User $user): array
    {
        return $this->createQueryBuilder('g')
            ->join('g.members', 'm')
            ->where('m.usr = :user')
            ->setParameter('user', $user)
            ->orderBy('LOWER(g.name)')
            ->getQuery()
            ->getResult();
    }

    /**
     * For the "a group of that name exists" check, which has to ignore case:
     * "Support" and "support" side by side would be two rows in every picker
     * that nobody could tell apart.
     */
    public function findOneByNameIgnoringCase(string $name): ?Group
    {
        return $this->createQueryBuilder('g')
            ->where('LOWER(g.name) = LOWER(:name)')
            ->setParameter('name', trim($name))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function withMembers(): QueryBuilder
    {
        return $this->createQueryBuilder('g')
            ->addSelect('m', 'u')
            ->leftJoin('g.members', 'm')
            ->leftJoin('m.usr', 'u');
    }
}
