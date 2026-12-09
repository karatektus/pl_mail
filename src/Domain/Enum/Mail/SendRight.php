<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * Whether a member may send from a shared mailbox, and how (#597).
 *
 * Draft lets them write the mailbox's drafts — new ones, replies, and drafts
 * others started — but not send them (#1008): someone who may send does.
 * On behalf puts the person in `Sender:` and the mailbox in `From:`; As sends
 * as the mailbox alone. Ordered like MailRight, for the same adding-up.
 */
enum SendRight: string
{
    case None     = 'none';
    case Draft    = 'draft';
    case OnBehalf = 'on_behalf';
    case As       = 'as';

    public function rank(): int
    {
        return match ($this) {
            self::None     => 0,
            self::Draft    => 1,
            self::OnBehalf => 2,
            self::As       => 3,
        };
    }

    /** Whether this level sends, rather than only drafts or nothing. */
    public function sends(): bool
    {
        return self::OnBehalf === $this || self::As === $this;
    }

    public static function max(self $a, self $b): self
    {
        return $a->rank() >= $b->rank() ? $a : $b;
    }

    /** `mailbox.right.send.<value>` */
    public function labelKey(): string
    {
        return 'mailbox.right.send.' . $this->value;
    }
}
