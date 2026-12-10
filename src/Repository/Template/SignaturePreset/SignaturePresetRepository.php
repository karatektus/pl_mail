<?php

declare(strict_types=1);

namespace App\Repository\Template\SignaturePreset;

use App\Entity\Template\SignaturePreset;
use App\Entity\User\Group;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SignaturePreset>
 */
class SignaturePresetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SignaturePreset::class);
    }

    /**
     * Every preset with its group: few enough to read whole, for the admin
     * page, the backup and deciding a person's.
     *
     * @return list<SignaturePreset>
     */
    public function findAllWithGroups(): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('g')
            ->leftJoin('p.group', 'g')
            ->orderBy('p.id')
            ->getQuery()
            ->getResult();
    }

    public function findForAudience(?Group $group): ?SignaturePreset
    {
        return null === $group
            ? $this->findOneBy(['group' => null], ['id' => 'ASC'])
            : $this->findOneBy(['group' => $group]);
    }
}
