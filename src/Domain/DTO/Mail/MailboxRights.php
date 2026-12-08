<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail;

use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;

/**
 * What one person may do with one mailbox right now (#597): the sum of their
 * own access row and their groups' rows, or everything for the owner.
 *
 * Manage includes everything. Anyone who may send may also flag (mark read or
 * answered), because answering a message is what marks it answered.
 */
final readonly class MailboxRights
{
    public function __construct(
        public ?MailRight $mail = null,
        public SendRight  $send = SendRight::None,
        public bool       $manage = false,
        public bool       $alwaysVisible = false,
        public bool       $owner = false,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    public static function owner(): self
    {
        return new self(MailRight::Organize, SendRight::As, true, false, true);
    }

    /** These rights and another row's, added up. */
    public function with(self $other): self
    {
        return new self(
            MailRight::max($this->mail, $other->mail),
            SendRight::max($this->send, $other->send),
            $this->manage || $other->manage,
            $this->alwaysVisible || $other->alwaysVisible,
            $this->owner || $other->owner,
        );
    }

    public function mayRead(): bool
    {
        return $this->manage || null !== $this->mail;
    }

    public function mayOrganize(): bool
    {
        return $this->manage || MailRight::Organize === $this->mail;
    }

    public function mayFlag(): bool
    {
        return $this->mayOrganize() || $this->maySend();
    }

    public function maySend(): bool
    {
        return $this->manage || SendRight::None !== $this->send;
    }

    public function mayManage(): bool
    {
        return $this->manage;
    }

    /** Reachable through access rows rather than by owning it. */
    public function isShared(): bool
    {
        return false === $this->owner && $this->mayRead();
    }
}
