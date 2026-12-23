<?php

declare(strict_types=1);

namespace App\Repository\User\UserToken;

use App\Domain\Enum\User\UserTokenPurpose;
use App\Entity\User\User;
use App\Entity\User\UserToken;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<UserToken>
 */
final class UserTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserToken::class);
    }

    /** The link behind a token's hash, if it has not run out; its person comes with it. */
    public function findLive(string $tokenHash, DateTimeImmutable $now): ?UserToken
    {
        return $this->createQueryBuilder('t')
            ->addSelect('u')
            ->join('t.usr', 'u')
            ->where('t.tokenHash = :hash')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('hash', $tokenHash)
            ->setParameter('now', $now)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** A person's live link of one kind, for the admin page to say there is one. */
    public function findLiveFor(User $user, UserTokenPurpose $purpose, DateTimeImmutable $now): ?UserToken
    {
        return $this->createQueryBuilder('t')
            ->where('t.usr = :user')
            ->andWhere('t.purpose = :purpose')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('purpose', $purpose)
            ->setParameter('now', $now)
            ->orderBy('t.expiresAt', SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Ends a person's links, of one kind or all of them. */
    public function deleteFor(User $user, ?UserTokenPurpose $purpose = null): void
    {
        $qb = $this->createQueryBuilder('t')
            ->delete()
            ->where('t.usr = :user')
            ->setParameter('user', $user);

        if (null !== $purpose) {
            $qb->andWhere('t.purpose = :purpose')->setParameter('purpose', $purpose);
        }

        $qb->getQuery()->execute();
    }

    /** Clears out links that ran out unused, whoever's they were. */
    public function deleteExpired(DateTimeImmutable $now): void
    {
        $this->createQueryBuilder('t')
            ->delete()
            ->where('t.expiresAt <= :now')
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();
    }

    /**
     * Signs a person out of every device that kept them signed in: the
     * remember-me rows (see security.yaml). A password chosen through a link
     * is often chosen because somebody else may know the old one, and a
     * device of theirs must not stay in. The table has no entity; Symfony's
     * DoctrineTokenProvider owns it.
     */
    public function deleteRememberMeFor(User $user): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM rememberme_token WHERE username = :username',
            ['username' => $user->getUserIdentifier()],
        );
    }
}
