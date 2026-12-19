<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * Why a send finally failed — what the warning on the draft and the toast say.
 *
 * Stored on the message (Message::$sendFailure) beside the moment it failed,
 * because the warning outlives the toast: a scheduled send fails with nobody
 * watching, and the Drafts list is where it is found afterwards (#125).
 *
 * Coarse on purpose. These are the distinctions the reader can act on — try
 * again, try later, look in Sent first — and not the provider's own status
 * codes, which say the same thing three different ways and are in the log.
 */
enum SendFailure: string
{
    /** The provider or server read the mail and refused it; sending it unchanged will not work. */
    case Refused = 'refused';

    /** The provider kept limiting sends for longer than a send waits (two minutes). */
    case RateLimited = 'rate_limited';

    /** The provider could not be reached, or kept failing on its side, for as long as the retries lasted. */
    case Unavailable = 'unavailable';

    /** The request went out and the answer was lost, and whether the mail arrived could not be checked. */
    case MayHaveSent = 'may_have_sent';

    /**
     * The account's sending was switched off before the message went out
     * (#575, #628): a scheduled send that came due afterwards, or a draft sent
     * from a client that had not heard. Switching sending back on and sending
     * again works. The value predates the send switch — it was "mail off" when
     * mail was one switch — and stays, because failures already stored carry it.
     */
    case MailOff = 'mail_off';

    /**
     * The person who wrote it may no longer send from this shared mailbox, or
     * from the address they picked (#1004): their access was taken away or
     * narrowed, or team features were switched off, before it went out.
     */
    case NoAccess = 'no_access';

    /**
     * Larger than the account's way out accepts (#1205): found when the built
     * message was measured against the account's limit, or said by the server
     * itself (SMTP 552). Sending it unchanged will not work; fewer or smaller
     * files will, and for Graph, Send over SMTP.
     */
    case TooLarge = 'too_large';

    /** Anything else that outlasted the retries — a token that would not refresh, say. */
    case Failed = 'failed';
}
