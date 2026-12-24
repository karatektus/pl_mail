<?php

declare(strict_types=1);

namespace App\Repository\Crypto\ReceivingKey;

use App\Domain\Enum\Crypto\UserKeyStatus;
use App\Entity\Crypto\ReceivingKey;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<ReceivingKey>
 */
class ReceivingKeyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ReceivingKey::class);
    }

    /** @return list<ReceivingKey> */
    public function findForUser(User $user): array
    {
        return $this->findBy(['usr' => $user], ['id' => 'ASC']);
    }

    public function findOneForUserByFingerprint(User $user, string $fingerprint): ?ReceivingKey
    {
        return $this->findOneBy(['usr' => $user, 'fingerprint' => strtolower($fingerprint)]);
    }

    /**
     * Each person's current receiving key — the one under their newest
     * active user key — keyed by user id. People with none are left out.
     *
     * @param list<int> $userIds
     *
     * @return array<int, ReceivingKey>
     */
    public function findCurrentFor(array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }

        /** @var list<ReceivingKey> $keys */
        $keys = $this->createQueryBuilder('receiving')
            ->addSelect('userKey')
            ->join('receiving.userKey', 'userKey')
            ->where('receiving.usr IN (:users)')
            ->andWhere('userKey.status = :active')
            ->setParameter('users', $userIds)
            ->setParameter('active', UserKeyStatus::Active)
            ->orderBy('userKey.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $current = [];

        foreach ($keys as $key) {
            $current[(int) $key->usr->id] = $key;
        }

        return $current;
    }
}
