<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * The tabs every reader starts with: one row each, seeded together.
 *
 * WHY THIS IS NOT THE MIGRATION'S LIST. Version20261206223000 seeded these for
 * the readers who existed when it ran, and a reader created afterwards got
 * none: no Primary row, so the settings page threw on a null id, and no row to
 * file mail into, so the assistant's answer pointed at nothing. The list lives
 * here, once, and BOTH read it — the migration through a literal copy it must
 * keep (a migration is a record of that day, not a reader of today's code),
 * and the seeding for everybody since.
 *
 * A TAB IS A ROW, so this is not a second catalogue: every entry carries the
 * MessageCategory it stands for. The name here is the English shipped name —
 * the UI translates `tabs.<key>` — and the description is the text the reader
 * may rewrite, which is what the assistant chooses by.
 */
enum DefaultTab: string
{
    case Primary    = 'primary';
    case Social     = 'social';
    case Promotions = 'promotions';
    case Updates    = 'updates';
    case Forums     = 'forums';

    public function category(): MessageCategory
    {
        return MessageCategory::from($this->value);
    }

    /** The English shipped name; see the enum's own note. */
    public function shippedName(): string
    {
        return match ($this) {
            self::Primary    => 'Primary',
            self::Social     => 'Social',
            self::Promotions => 'Promotions',
            self::Updates    => 'Updates',
            self::Forums     => 'Forums',
        };
    }

    public function shippedDescription(): string
    {
        return match ($this) {
            self::Primary    => 'A message one person wrote to this reader and would notice a reply to. Everything that matches no other tab.',
            self::Social     => 'A social network: follows, likes, mentions, new posts.',
            self::Promotions => 'Bulk mail that is selling, offering or recommending: adverts, deals, newsletters, product news, job matches.',
            self::Updates    => 'A system reporting on something the reader started or owns: bookings, applications, account activation, password resets, security alerts.',
            self::Forums     => 'A mailing list or group, where replies reach many people.',
        };
    }

    public function isPrimary(): bool
    {
        return self::Primary === $this;
    }
}
