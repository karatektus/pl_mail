<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Domain\Enum\User\UserTokenPurpose;
use App\Domain\Trait\TimestampableTrait;
use App\Repository\User\UserToken\UserTokenRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A one-time link to choose a password: an invitation or a reset (#97).
 *
 * Only the SHA-256 of the token is stored, as share links store theirs, so a
 * database dump is not a set of working links. The token itself is in the
 * link and nowhere else; SignInLinks mints it and checks it.
 *
 * Used once: setting the password deletes every link the person has.
 */
#[ORM\Entity(repositoryClass: UserTokenRepository::class)]
#[ORM\Table(name: 'user_token')]
#[ORM\Index(name: 'idx_user_token_usr', columns: ['usr_id'])]
#[ORM\UniqueConstraint(name: 'uniq_user_token_hash', columns: ['token_hash'])]
#[ORM\HasLifecycleCallbacks]
class UserToken
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public private(set) User $usr,
        #[ORM\Column(length: 32, enumType: UserTokenPurpose::class)]
        public private(set) UserTokenPurpose $purpose,
        #[ORM\Column(length: 64)]
        public private(set) string $tokenHash,
        #[ORM\Column]
        public private(set) DateTimeImmutable $expiresAt,
    ) {
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
