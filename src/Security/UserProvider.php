<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Exception;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Throwable;

class UserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    private UserRepository $userRepository;

    public function __construct(UserRepository $userRepository)
    {
        $this->userRepository = $userRepository;
    }

    /**
     * Symfony calls this method if you use features like switch_user
     * or remember_me.
     *
     * If you're not using these features, you do not need to implement
     * this method.
     *
     * @throws Throwable
     */
    public function loadUserByIdentifier($identifier): UserInterface
    {
        $user = $this->userRepository->findOneByEmail($identifier);
        if (null === $user) {
            throw new UserNotFoundException();
        }

        return $user;
    }

    /**
     * Refreshes the user after being reloaded from the session.
     *
     * When a user is logged in, at the beginning of each request, the
     * User object is loaded from the session and then this method is
     * called. Your job is to make sure the user's data is still fresh by,
     * for example, re-querying for fresh User data.
     *
     * If your firewall is "stateless: true" (for a pure API), this
     * method is not called.
     *
     * @param UserInterface $user
     *
     * @return UserInterface
     * @throws Exception
     */
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (false === $user instanceof User) {
            throw new UnsupportedUserException(sprintf('Invalid user class "%s".', get_class($user)));
        }

        $user = $this->userRepository->find($user->id);
        if (null === $user) {
            throw new UserNotFoundException();
        }

        // Suspended or removed while signed in: the session ends on the next
        // request rather than whenever it would have expired anyway.
        //
        // This has to be here and cannot be App\Security\UserChecker, which
        // states the same two rules for the way IN. Symfony runs user checkers
        // during authentication only — ContextListener rehydrates a session
        // token straight through this method and consults no checker — so an
        // administrator suspending somebody who is currently reading their mail
        // would have changed nothing they could observe. A remember-me cookie
        // goes through here too, so the sixty-day one the login form issues
        // stops working at the same moment.
        //
        // UserNotFoundException rather than an AccountStatusException, because
        // that is the vocabulary a provider has: ContextListener catches it and
        // clears the token, which is what "you are signed out now" means here.
        // What the person is TOLD happens on their next sign-in attempt, where
        // the checker has a message and a form to put it on.
        if (true === $user->isDeleted() || true === $user->isDeactivated || true === $user->mailboxHolder) {
            throw new UserNotFoundException();
        }

        return $user;
    }

    /**
     * Tells Symfony to use this provider for this User class.
     */
    public function supportsClass($class): bool
    {
        return User::class === $class || is_subclass_of($class, User::class);
    }

    /**
     * Upgrades the hashed password of a user, typically for using a better hash algorithm.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if ($user instanceof User) {
            $user->password = $newHashedPassword;
        }
    }
}
