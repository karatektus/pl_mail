<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\User\User;
use App\Repository\System\AdvisoryLock\AdvisoryLockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creates what a user gets on first need — their default calendar, an account's
 * calendar, their default task list — once, however many callers find it missing
 * at the same moment (#1273).
 *
 * It is created under a lock on the user, after looking again, and the lock is
 * held until the row is committed. That is why creating flushes the caller's
 * unit of work: a row left for the caller to flush is one the next caller cannot
 * see. Finding it, which is every call but the first, takes no lock and flushes
 * nothing.
 */
final readonly class OncePerUser
{
    /** The first key of the pair, so these locks cannot collide with another feature's. */
    private const int LOCK_NAMESPACE = 0x4F505500;

    public function __construct(
        private AdvisoryLockRepository $locks,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @template T of object
     *
     * @param callable(): (T|null) $find
     * @param callable(): T        $create not persisted by it
     *
     * @return array{T, bool} what was found or created, and whether it was created
     */
    public function findOrCreate(User $user, callable $find, callable $create): array
    {
        $existing = $find();

        if (null !== $existing) {
            return [$existing, false];
        }

        return $this->em->wrapInTransaction(function () use ($user, $find, $create): array {
            // A user nobody has saved yet has no id to lock on, and no second
            // caller either.
            if (null !== $user->id) {
                $this->locks->lockInTransaction(self::LOCK_NAMESPACE, $user->id);
            }

            $existing = $find();

            if (null !== $existing) {
                return [$existing, false];
            }

            $created = $create();
            $this->em->persist($created);

            return [$created, true];
        });
    }
}
