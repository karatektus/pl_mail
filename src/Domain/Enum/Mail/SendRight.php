<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * Whether a member may send from a shared mailbox, and how (#597).
 *
 * On behalf puts the person in `Sender:` and the mailbox in `From:`; As sends
 * as the mailbox alone. Ordered like MailRight, for the same adding-up.
 */
enum SendRight: string
{
    case None     = 'none';
    case OnBehalf = 'on_behalf';
    case As       = 'as';

    public function rank(): int
    {
        return match ($this) {
            self::None     => 0,
            self::OnBehalf => 1,
            self::As       => 2,
        };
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
