<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * What the reading pane shows after the open conversation leaves the list
 * (#856) — archived, deleted, moved, snoozed or reported as spam from the
 * pane's own toolbar.
 *
 * `List` is the one everybody starts on, because it is what plMail always did:
 * the pane closes and the list is back. `Next` and `Previous` open the row that
 * stood below or above the one that left, which is how a full inbox is worked
 * through without going back to the list for every mail. Below is `j`'s
 * direction in the shortcuts, and in a list sorted newest first it is the
 * older conversation; the names say where in the list, not which is older,
 * because a list sorted the other way or with pinned rows on top would make an
 * age-based name a lie.
 *
 * Marking a conversation unread is deliberately not one of the actions this
 * applies to. The row stays in the list, and "mark it unread and show me the
 * list" is what somebody who just did that wants.
 */
enum AutoAdvance: string
{
    /** The pane closes and the list is shown, as before this setting existed. */
    case List = 'list';

    /** The conversation below the one that left opens in its place. */
    case Next = 'next';

    /** The conversation above the one that left opens in its place. */
    case Previous = 'previous';

    /**
     * Whatever was stored, read charitably — the settings bag is untyped and
     * may hold a value written by an older version, or nothing at all.
     */
    public static function fromSetting(mixed $value): self
    {
        return true === is_string($value) ? self::tryFrom($value) ?? self::List : self::List;
    }
}
