<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Entity\User\User;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * How one member keeps a mailbox shared with them (#1000): its name, colour
 * and place in their sidebar, whether they hide it, and which of their own
 * unified inboxes lists its mail.
 *
 * A row per person and mailbox rather than columns on AccountAccess, because a
 * person reached through a group has no access row of their own, and their
 * choices are still theirs. Nothing here grants anything: a row outlives a
 * share that is taken away, and reads nothing until the share is back.
 *
 * No row is the default: shown, under the owner's name and colour, in the
 * Shared mailboxes section only.
 */
#[ORM\Entity(repositoryClass: SharedMailboxPreferenceRepository::class)]
#[ORM\Table(name: 'shared_mailbox_preference')]
#[ORM\UniqueConstraint(name: 'uniq_shared_mailbox_preference', columns: ['account_id', 'usr_id'])]
#[ORM\Index(name: 'idx_shared_mailbox_preference_account', columns: ['account_id'])]
#[ORM\Index(name: 'idx_shared_mailbox_preference_user', columns: ['usr_id'])]
#[ORM\Index(name: 'idx_shared_mailbox_preference_inbox', columns: ['inbox_id'])]
class SharedMailboxPreference
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public private(set) Account $account;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) User $usr;

    /** Out of the member's sidebar, counts and search; ignored while the mailbox is always visible. */
    #[ORM\Column(options: ['default' => false])]
    public bool $hidden = false;

    /** What the member calls it; null is the owner's name for it. */
    #[ORM\Column(length: 40, nullable: true)]
    public ?string $nickname = null;

    /** A palette entry; null, with no custom colour, is the owner's colour. */
    #[ORM\Column(nullable: true)]
    public ?int $colorIndex = null;

    /** `#rrggbb`, as Account::$customColor. */
    #[ORM\Column(length: 7, nullable: true)]
    public ?string $customColor = null;

    #[ORM\Column(options: ['default' => 0])]
    public int $sortOrder = 0;

    /** The member's unified inbox that lists this mailbox's mail as well, if any. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?UnifiedInbox $inbox = null;

    /**
     * Whether the mailbox's labels join the member's merged label list while
     * its mail is in one of their inboxes (#1347). On by default: a mailbox in
     * the inbox brings its labels, as the issue asks. Off keeps the mail and
     * leaves the labels under the mailbox in the sidebar.
     */
    #[ORM\Column(options: ['default' => true])]
    public bool $showLabels = true;

    /**
     * The name this member sends under from the mailbox (#1004); null is the
     * mailbox's own sender name.
     */
    #[ORM\Column(length: 100, nullable: true)]
    public ?string $senderName = null;

    /**
     * The signature this member signs with from the mailbox, as sanitised
     * HTML (#1004); null is the mailbox's own signature.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $signature = null;

    public function __construct(Account $account, User $usr)
    {
        $this->account = $account;
        $this->usr     = $usr;
    }

    /** Whether it still says nothing the default does not, and can go. */
    public function isDefault(): bool
    {
        return false === $this->hidden && null === $this->nickname && null === $this->colorIndex
            && null === $this->customColor && null === $this->inbox
            && null === $this->senderName && null === $this->signature;
    }
}
