<?php

declare(strict_types=1);

namespace App\Jmap\Account;

use App\Domain\DTO\Mail\MailboxRights;

/**
 * What a JMAP method needs of the mail account it names (#1068): for the
 * user's own accounts, nothing — they may do everything — and for a shared
 * mailbox, one of its rights (MailboxRights), the same ones the web checks.
 */
enum AccountNeed
{
    /** Read its mail: every get, query and changes. */
    case Read;
    /** Write its drafts, attach to them. */
    case Draft;
    /** File, move, delete, label; import. */
    case Organize;
    /** Send from it. */
    case Send;
    /** Change the mailbox itself: its identities and signatures. */
    case Manage;

    public function isMetBy(MailboxRights $rights): bool
    {
        return match ($this) {
            self::Read     => $rights->mayRead(),
            self::Draft    => $rights->mayDraft(),
            self::Organize => $rights->mayOrganize(),
            self::Send     => $rights->maySend(),
            self::Manage   => $rights->mayManage(),
        };
    }
}
