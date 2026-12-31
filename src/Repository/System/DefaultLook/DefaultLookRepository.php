<?php

declare(strict_types=1);

namespace App\Repository\System\DefaultLook;

use App\Entity\System\DefaultLook;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DefaultLook> */
class DefaultLookRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DefaultLook::class);
    }

    public function current(): ?DefaultLook
    {
        return $this->findOneBy([], ['id' => 'ASC']);
    }

    public function currentOrNew(): DefaultLook
    {
        return $this->current() ?? new DefaultLook();
    }
}
