<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Entity\User\User;
use App\Repository\Mail\MailboxActivity\MailboxActivityRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One line of a shared mailbox's activity log (#1010): who did what, when.
 *
 * The actor is kept twice: as a reference, and by the name they had, so the
 * line still says who it was after their account is gone. It is separate from
 * the From address on purpose: a send from support@ by Alex says both.
 *
 * Written once and never changed; MailboxActivityRepository::deleteOlderThan()
 * takes lines out after the retention period.
 */
#[ORM\Entity(repositoryClass: MailboxActivityRepository::class)]
#[ORM\Table(name: 'mailbox_activity')]
#[ORM\Index(name: 'idx_mailbox_activity_account', columns: ['account_id', 'id'])]
#[ORM\Index(name: 'idx_mailbox_activity_created', columns: ['created_at'])]
class MailboxActivity
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public private(set) DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public private(set) Account $account,
        #[ORM\Column(length: 32, enumType: MailboxActivityAction::class)]
        public private(set) MailboxActivityAction $action,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public private(set) ?User $actor,
        #[ORM\Column(length: 255)]
        public private(set) string $actorName,
        #[ORM\Column(length: 255, nullable: true)]
        public private(set) ?string $subject = null,
        #[ORM\Column(length: 255, nullable: true)]
        public private(set) ?string $fromAddress = null,
        #[ORM\Column(length: 255, nullable: true)]
        public private(set) ?string $detail = null,
        #[ORM\Column(options: ['default' => 1])]
        public private(set) int $count = 1,
    ) {
        $this->createdAt = new DateTimeImmutable();
    }
}
