<?php

declare(strict_types=1);

namespace App\Repository\System\InstanceFeatures;

use App\Entity\System\InstanceFeatures;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<InstanceFeatures>
 */
final class InstanceFeaturesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InstanceFeatures::class);
    }

    /**
     * The one row, or null on an install where neither switch was ever touched.
     *
     * Refreshed even when the entity manager already holds it: a worker keeps
     * its manager across messages, and an identity-mapped row would go on
     * answering with the switch as it was when the worker first read it.
     */
    public function current(): ?InstanceFeatures
    {
        return $this->createQueryBuilder('features')
            ->orderBy('features.id', SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** The row a switch is about to change, created on first use. */
    public function currentOrNew(): InstanceFeatures
    {
        return $this->current() ?? new InstanceFeatures();
    }
}
