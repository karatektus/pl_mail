<?php

declare(strict_types=1);

namespace App\Repository\System\SystemMailSettings;

use App\Entity\System\SystemMailSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<SystemMailSettings>
 */
final class SystemMailSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SystemMailSettings::class);
    }

    /** The one row, read fresh for the reason InstanceFeaturesRepository::current() gives. */
    public function current(): ?SystemMailSettings
    {
        return $this->createQueryBuilder('s')
            ->addSelect('a')
            ->leftJoin('s.account', 'a')
            ->orderBy('s.id', SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function currentOrNew(): SystemMailSettings
    {
        return $this->current() ?? new SystemMailSettings();
    }
}
