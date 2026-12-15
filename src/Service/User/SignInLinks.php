<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Domain\Enum\User\UserTokenPurpose;
use App\Entity\User\User;
use App\Entity\User\UserToken;
use App\Repository\User\UserToken\UserTokenRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * One-time links to choose a password: invitations and resets (#97).
 *
 * 32 bytes of CSPRNG, base64url, in the link; only its SHA-256 is kept. A new
 * link of one kind replaces the person's earlier one of that kind, so the last
 * mail sent or link copied is the one that works. Choosing the password ends
 * every link the person has, and signs them out of the devices that kept
 * them signed in (finish()).
 */
final readonly class SignInLinks
{
    public function __construct(
        private UserTokenRepository    $tokens,
        private EntityManagerInterface $em,
        private UrlGeneratorInterface  $urls,
        private ClockInterface         $clock,
    ) {
    }

    /** Mints a link, replacing the person's earlier one of that kind. */
    public function issue(User $user, UserTokenPurpose $purpose): IssuedLink
    {
        $now = DateTimeImmutable::createFromInterface($this->clock->now());

        $this->tokens->deleteExpired($now);
        $this->tokens->deleteFor($user, $purpose);

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $expiresAt = $now->add($purpose->lifetime());

        $this->em->persist(new UserToken($user, $purpose, self::hash($token), $expiresAt));
        $this->em->flush();

        return new IssuedLink(
            $this->urls->generate('app_password_set', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
            $purpose,
            $expiresAt,
        );
    }

    /** The live link behind a token from an address, or null for one that is unknown, used or run out. */
    public function find(string $token): ?UserToken
    {
        if ('' === $token || strlen($token) > 128) {
            return null;
        }

        $found = $this->tokens->findLive(self::hash($token), DateTimeImmutable::createFromInterface($this->clock->now()));

        // A person who was deleted or switched off since does not get in by a link.
        if (null === $found || true === $found->usr->isDeleted() || null !== $found->usr->deactivatedAt) {
            return null;
        }

        return $found;
    }

    /** The password is chosen: every link the person has is done. */
    public function finish(User $user): void
    {
        $this->tokens->deleteFor($user);
        $this->tokens->deleteRememberMeFor($user);
    }

    /** The person's live link of one kind, for the admin page. */
    public function liveFor(User $user, UserTokenPurpose $purpose): ?UserToken
    {
        return $this->tokens->findLiveFor($user, $purpose, DateTimeImmutable::createFromInterface($this->clock->now()));
    }

    /**
     * Which kind of link somebody needs: an invitation while they have never
     * had a password of their own to sign in with, a reset after.
     */
    public static function purposeFor(User $user): UserTokenPurpose
    {
        return true === $user->hasUsablePassword ? UserTokenPurpose::PasswordReset : UserTokenPurpose::Invitation;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
