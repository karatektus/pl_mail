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
 *
 * `$addresses` are the mailbox's addresses this person may send from (#1004),
 * lowercased; null is all of them. Rows add up like the rights do: one row
 * that allows every address allows every address.
 */
final readonly class MailboxRights
{
    public function __construct(
        public ?MailRight $mail = null,
        public SendRight  $send = SendRight::None,
        public bool       $manage = false,
        public bool       $alwaysVisible = false,
        public bool       $owner = false,
        /** @var list<string>|null */
        public ?array     $addresses = null,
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
            self::addressesAdded($this, $other),
        );
    }

    /** Whether this person may send from this one address of the mailbox. */
    public function maySendFrom(string $address): bool
    {
        return $this->maySend() && $this->allows($address);
    }

    /** Whether this person may write drafts from this one address of the mailbox. */
    public function mayDraftFrom(string $address): bool
    {
        return $this->mayDraft() && $this->allows($address);
    }

    private function allows(string $address): bool
    {
        return null === $this->addresses || in_array(strtolower(trim($address)), $this->addresses, true);
    }

    /**
     * How this person writes from the mailbox: as it, on behalf of it with
     * the person in `Sender:`, drafts only, or None.
     */
    public function sendMode(): SendRight
    {
        return $this->manage ? SendRight::As : $this->send;
    }

    /** @return list<string>|null */
    private static function addressesAdded(self $a, self $b): ?array
    {
        $first  = $a->mayDraft() ? $a->addresses : [];
        $second = $b->mayDraft() ? $b->addresses : [];

        if (null === $first || null === $second) {
            return null;
        }

        return array_values(array_unique([...$first, ...$second]));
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
        return $this->manage || $this->send->sends();
    }

    /**
     * Whether this person may write the mailbox's drafts: new ones, replies
     * to its mail, and drafts somebody else started (#1008). Every send right
     * includes it; Draft is it alone.
     */
    public function mayDraft(): bool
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
