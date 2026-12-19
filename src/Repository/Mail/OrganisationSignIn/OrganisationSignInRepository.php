<?php

declare(strict_types=1);

namespace App\Repository\Mail\OrganisationSignIn;

use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrganisationSignIn>
 */
class OrganisationSignInRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrganisationSignIn::class);
    }

    /** @return list<OrganisationSignIn> */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['name' => 'ASC']);
    }

    public function findOneByName(string $name): ?OrganisationSignIn
    {
        return $this->createQueryBuilder('s')
            ->where('LOWER(s.name) = LOWER(:name)')
            ->setParameter('name', $name)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * How many accounts get their tokens from each sign-in, by its id.
     *
     * @return array<int, int>
     */
    public function accountCounts(): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(a.organisationSignIn) AS signIn', 'COUNT(a.id) AS n')
            ->from(Account::class, 'a')
            ->where('a.organisationSignIn IS NOT NULL')
            ->groupBy('a.organisationSignIn')
            ->getQuery()
            ->getArrayResult();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['signIn']] = (int) $row['n'];
        }

        return $counts;
    }
}
