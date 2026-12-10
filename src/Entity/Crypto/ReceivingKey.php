<?php

declare(strict_types=1);

namespace App\Entity\Crypto;

use App\Domain\Trait\TimestampableTrait;
use App\Entity\User\User;
use App\Repository\Crypto\ReceivingKey\ReceivingKeyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The key a person receives shared keys with (#1032): an OpenPGP key pair
 * with no address, which a shared mailbox's key is encrypted to when it is
 * handed to them.
 *
 * Made in their browser the first time it opens their keyring, and locked the
 * way an address key is: the private half under a random token, the token
 * wrapped under the user key. So the password, the recovery phrase and device
 * copies cover it like everything else, and the server can open none of it.
 *
 * One per user key. After a lost password the old user key is locked, and with
 * it this key; the new keyring makes a new one, and copies made for the old
 * one have to be handed over again (MailboxKeys::pending()).
 */
#[ORM\Entity(repositoryClass: ReceivingKeyRepository::class)]
#[ORM\Table(name: 'receiving_key')]
#[ORM\UniqueConstraint(name: 'uniq_receiving_key_user_key', columns: ['user_key_id'])]
#[ORM\Index(name: 'idx_receiving_key_usr', columns: ['usr_id'])]
#[ORM\HasLifecycleCallbacks]
class ReceivingKey
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) User $usr;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_key_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) UserKey $userKey;

    #[ORM\Column(length: 64)]
    public private(set) string $fingerprint;

    #[ORM\Column(type: 'text')]
    public private(set) string $publicKey;

    #[ORM\Column(type: 'text')]
    public private(set) string $privateKey;

    #[ORM\Column(type: 'text')]
    public private(set) string $token;

    public function __construct(UserKey $userKey, string $fingerprint, string $publicKey, string $privateKey, string $token)
    {
        $this->usr         = $userKey->usr;
        $this->userKey     = $userKey;
        $this->fingerprint = strtolower($fingerprint);
        $this->publicKey   = $publicKey;
        $this->privateKey  = $privateKey;
        $this->token       = $token;
    }
}
