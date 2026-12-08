<?php

declare(strict_types=1);

namespace App\Service\Policy;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Policy\PolicySetting;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Policy\PolicySetting\PolicySettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * Writes policy values (#596): the Policies page and the config backup both
 * come through here, so a value is checked against its key in one place.
 *
 * Setting the value everyone already gets by default removes the row instead
 * of storing it, so "nothing chosen" stays one state rather than two that
 * look alike on the page and differ in the backup.
 */
final readonly class PolicyEditor
{
    public function __construct(
        private PolicySettingRepository $repository,
        private PolicyResolver          $resolver,
        private EntityManagerInterface  $entityManager,
    ) {
    }

    /**
     * @throws InvalidArgumentException for a value the key does not take, or
     *                                  an override of a key that has none
     */
    public function set(PolicyKey $key, string $value, ?Group $group = null, ?User $user = null): void
    {
        if (null !== $group && null !== $user) {
            throw new InvalidArgumentException('A policy value is for a group or a person, not both.');
        }

        if ((null !== $group || null !== $user) && false === $key->isOverridable()) {
            throw new InvalidArgumentException(sprintf('"%s" is only set for everyone.', $key->value));
        }

        $normalised = $key->normalise($value);

        if (null === $normalised) {
            throw new InvalidArgumentException(sprintf('"%s" is not a value of "%s".', $value, $key->value));
        }

        $existing = $this->repository->findOneFor($key, $group, $user);
        $isForEveryone = null === $group && null === $user;

        if (true === $isForEveryone && $normalised === $key->defaultValue()) {
            if (null !== $existing) {
                $this->entityManager->remove($existing);
            }
        } elseif (null !== $existing) {
            $existing->value = $normalised;
        } else {
            $this->entityManager->persist(match (true) {
                null !== $group => PolicySetting::forGroup($key, $normalised, $group),
                null !== $user  => PolicySetting::forUser($key, $normalised, $user),
                default         => PolicySetting::forEveryone($key, $normalised),
            });
        }

        $this->entityManager->flush();
        $this->resolver->reset();
    }

    /** Take a group's or a person's own value away, so they get the one above again. */
    public function clear(PolicyKey $key, ?Group $group = null, ?User $user = null): void
    {
        $existing = $this->repository->findOneFor($key, $group, $user);

        if (null !== $existing) {
            $this->entityManager->remove($existing);
            $this->entityManager->flush();
        }

        $this->resolver->reset();
    }
}
