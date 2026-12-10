<?php

declare(strict_types=1);

namespace App\Entity\Crypto;

use App\Domain\Trait\TimestampableTrait;
use App\Entity\User\User;
use App\Repository\Crypto\MailboxKeyCopy\MailboxKeyCopyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One holder's copy of a shared mailbox's key (#1032): the key's token,
 * encrypted to the holder's receiving key in the browser that handed it over.
 *
 * One per key and person. A copy made for a receiving key that is no longer
 * the person's current one (their password was lost since) is replaced by the
 * next handover rather than kept beside it.
 */
#[ORM\Entity(repositoryClass: MailboxKeyCopyRepository::class)]
#[ORM\Table(name: 'mailbox_key_copy')]
#[ORM\UniqueConstraint(name: 'uniq_mailbox_key_copy_holder', columns: ['mailbox_key_id', 'usr_id'])]
#[ORM\Index(name: 'idx_mailbox_key_copy_usr', columns: ['usr_id'])]
#[ORM\HasLifecycleCallbacks]
class MailboxKeyCopy
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'mailbox_key_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) MailboxKey $mailboxKey;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) User $usr;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'receiving_key_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) ReceivingKey $receivingKey;

    /** An armored OpenPGP message: the key's token, encrypted to the receiving key. */
    #[ORM\Column(type: 'text')]
    public private(set) string $wrapped;

    /** Whose browser handed it over; kept when they leave. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'handed_over_by_id', nullable: true, onDelete: 'SET NULL')]
    public private(set) ?User $handedOverBy = null;

    public function __construct(MailboxKey $mailboxKey, ReceivingKey $receivingKey, string $wrapped, ?User $handedOverBy)
    {
        $this->mailboxKey   = $mailboxKey;
        $this->usr          = $receivingKey->usr;
        $this->receivingKey = $receivingKey;
        $this->wrapped      = $wrapped;
        $this->handedOverBy = $handedOverBy;
    }

    public function rewrap(ReceivingKey $receivingKey, string $wrapped, ?User $handedOverBy): void
    {
        $this->receivingKey = $receivingKey;
        $this->wrapped      = $wrapped;
        $this->handedOverBy = $handedOverBy;
    }
}
