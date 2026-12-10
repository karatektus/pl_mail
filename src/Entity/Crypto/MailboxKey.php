<?php

declare(strict_types=1);

namespace App\Entity\Crypto;

use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Crypto\MailboxKeyStatus;
use App\Domain\Trait\TimestampableTrait;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Crypto\MailboxKey\MailboxKeyRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A shared mailbox's OpenPGP key (#1032): the account's, not a person's.
 *
 * The private half is locked under a random token, as an address key's is.
 * Nobody's user key wraps that token: each holder has a MailboxKeyCopy, the
 * token encrypted to their receiving key. The server holds the locked key and
 * the copies and can open neither.
 *
 * Usually the owner's own key for the mailbox's address, taken over
 * (MailboxKeyOrigin::Adopted), so the key correspondents already have and the
 * mail already encrypted to it go on working for every member.
 */
#[ORM\Entity(repositoryClass: MailboxKeyRepository::class)]
#[ORM\Table(name: 'mailbox_key')]
#[ORM\UniqueConstraint(name: 'uniq_mailbox_key_fingerprint', columns: ['account_id', 'fingerprint'])]
#[ORM\Index(name: 'idx_mailbox_key_account', columns: ['account_id'])]
#[ORM\HasLifecycleCallbacks]
class MailboxKey
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'account_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) Account $account;

    #[ORM\Column(length: 64)]
    public private(set) string $fingerprint;

    #[ORM\Column(type: 'text')]
    public private(set) string $publicKey;

    #[ORM\Column(type: 'text')]
    public private(set) string $privateKey;

    #[ORM\Column(length: 16, enumType: MailboxKeyOrigin::class)]
    public private(set) MailboxKeyOrigin $origin;

    #[ORM\Column(length: 16, enumType: MailboxKeyStatus::class)]
    public private(set) MailboxKeyStatus $status = MailboxKeyStatus::Active;

    #[ORM\Column(nullable: true)]
    public private(set) ?DateTimeImmutable $expiresAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public private(set) ?string $revocationCertificate = null;

    /** Who made, brought in or handed over the key; kept when they leave. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    public private(set) ?User $createdBy = null;

    public function __construct(
        Account $account,
        string $fingerprint,
        string $publicKey,
        string $privateKey,
        MailboxKeyOrigin $origin,
        ?DateTimeImmutable $expiresAt,
        ?string $revocationCertificate,
        ?User $createdBy,
    ) {
        $this->account               = $account;
        $this->fingerprint           = strtolower($fingerprint);
        $this->publicKey             = $publicKey;
        $this->privateKey            = $privateKey;
        $this->origin                = $origin;
        $this->expiresAt             = $expiresAt;
        $this->revocationCertificate = $revocationCertificate;
        $this->createdBy             = $createdBy;
    }

    public function markReplaced(): void
    {
        $this->status = MailboxKeyStatus::Replaced;
    }

    public function restoreStatus(MailboxKeyStatus $status): void
    {
        $this->status = $status;
    }
}
