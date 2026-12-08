<?php

declare(strict_types=1);

namespace App\Repository\Policy\PolicySetting;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Policy\PolicySetting;
use App\Entity\System\InstanceFeatures;
use App\Entity\User\Group;
use App\Entity\User\GroupMember;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PolicySetting>
 */
class PolicySettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PolicySetting::class);
    }

    /**
     * Every row, with the group or user each is for, in one query.
     *
     * For the Policies page, which shows every override, and the config
     * backup. Whatever team features say: those are where they are managed.
     *
     * @return list<PolicySetting>
     */
    public function findAllWithOwners(): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('g', 'u')
            ->leftJoin('p.group', 'g')
            ->leftJoin('p.usr', 'u')
            ->orderBy('p.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * The values that apply to one person, in one query: the ones for
     * everyone, the person's own, and those of the groups they are in — and
     * none at all while team features are off.
     *
     * One query rather than the switch, the groups and the table read one
     * after the other, because every page asks: the sidebar, the settings
     * tree and the layout all need an answer, and three reads on every page
     * is what ThreadListQueryBudgetTest exists to notice. The switch and the
     * membership are read in the same statement, so they cannot disagree
     * with the rows either.
     *
     * @return list<PolicySetting>
     */
    public function findApplyingTo(User $user): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('g')
            ->leftJoin('p.group', 'g')
            ->where(sprintf('EXISTS (SELECT f.id FROM %s f WHERE f.teamFeatures = true)', InstanceFeatures::class))
            ->andWhere(sprintf(
                '(p.group IS NULL AND p.usr IS NULL) OR p.usr = :user OR EXISTS (SELECT m.id FROM %s m WHERE m.group = g AND m.usr = :user)',
                GroupMember::class,
            ))
            ->setParameter('user', $user)
            ->orderBy('p.id')
            ->getQuery()
            ->getResult();
    }

    public function findOneFor(PolicyKey $key, ?Group $group, ?User $user): ?PolicySetting
    {
        $builder = $this->createQueryBuilder('p')
            ->where('p.key = :key')
            ->setParameter('key', $key);

        $builder = null === $group
            ? $builder->andWhere('p.group IS NULL')
            : $builder->andWhere('p.group = :group')->setParameter('group', $group);

        $builder = null === $user
            ? $builder->andWhere('p.usr IS NULL')
            : $builder->andWhere('p.usr = :user')->setParameter('user', $user);

        return $builder->getQuery()->getOneOrNullResult();
    }

    /** A deleted user's own values go with them, as their group memberships do. */
    public function deleteAllForUser(User $user): void
    {
        $this->createQueryBuilder('p')
            ->delete()
            ->where('p.usr = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }
}
