<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * The kinds of place plMail can open on (#1403): see StartMailbox.
 *
 * Three are one place each and are written as their own word. Two name one
 * place among several — a unified inbox by its id, a label row by its path —
 * and are written as a prefix and that name.
 */
enum StartMailboxKind: string
{
    /** The Inbox, or the first unified inbox: what plMail opened on before. */
    case Inbox = 'inbox';

    /** Every conversation outside Spam and the bin (LabelRole::AllMail). */
    case AllMail = 'all';

    case Starred = 'starred';

    /** One of several unified inboxes (#265), by id. */
    case UnifiedInbox = 'inbox:';

    /**
     * A label row (#1347), by its path. The path rather than a label's id,
     * because a row is a path: it is the same string on the web
     * (/mail/label/path/…) and in JMAP (LabelGroup.path), and one label's id
     * would name one mailbox's copy of it.
     */
    case Label = 'label:';

    /** Whether the value carries a name after the kind. */
    public function takesTarget(): bool
    {
        return match ($this) {
            self::Inbox, self::AllMail, self::Starred => false,
            self::UnifiedInbox, self::Label           => true,
        };
    }
}
