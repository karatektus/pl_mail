<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * What a member may do with the mail of a shared mailbox (#597).
 *
 * Read sees it; Organize also flags, moves, archives, deletes and labels it.
 * Ordered: a person's rights add up across their own row and their groups,
 * and the higher one wins.
 */
enum MailRight: string
{
    case Read     = 'read';
    case Organize = 'organize';

    public function rank(): int
    {
        return match ($this) {
            self::Read     => 1,
            self::Organize => 2,
        };
    }

    /** The higher of two, either of which may be missing. */
    public static function max(?self $a, ?self $b): ?self
    {
        if (null === $a || null === $b) {
            return $a ?? $b;
        }

        return $a->rank() >= $b->rank() ? $a : $b;
    }

    /** `mailbox.right.mail.<value>` */
    public function labelKey(): string
    {
        return 'mailbox.right.mail.' . $this->value;
    }
}
