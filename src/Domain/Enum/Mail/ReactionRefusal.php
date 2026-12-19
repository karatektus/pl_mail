<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * Why a message cannot be reacted to (#1151) — see ReactionPolicy.
 *
 * Most of these are Google's: its format page asks clients not to offer
 * reactions on mailing-list mail, on mail to more than twenty people, on mail
 * the reader got as a blind copy, or once the reader has reacted twenty times
 * to the message. Gmail does the same, so a reaction plMail sent where Gmail
 * would not have let one be sent is one that lands in somebody's inbox as an
 * odd little mail. The rest are plMail's own: the user's setting, and the
 * messages that cannot be answered at all.
 */
enum ReactionRefusal: string
{
    /** The user has not switched sending reactions on (Settings → Reading). */
    case SettingOff = 'settingOff';

    /** Sending is switched off for the account the message is in (#628). */
    case SendingOff = 'sendingOff';

    /** A draft, or anything else that has not been sent: there is nobody to tell. */
    case NotSent = 'notSent';

    /** A reaction itself. Gmail offers no reaction to a reaction either. */
    case IsReaction = 'isReaction';

    /** No Message-ID, so a reaction could name nothing in In-Reply-To. */
    case NoMessageId = 'noMessageId';

    /** Encrypted mail: a reaction would go out in the clear, about a message that did not. */
    case Encrypted = 'encrypted';

    /** Mail from a mailing list (List-Id): every member would get the reaction. */
    case MailingList = 'mailingList';

    /** More than ReactionPolicy::MAX_RECIPIENTS people in To and Cc. */
    case TooManyRecipients = 'tooManyRecipients';

    /** None of the user's addresses is in To or Cc: they were a blind copy, and a reaction would say so. */
    case NotAddressed = 'notAddressed';

    /** The user has reacted ReactionPolicy::MAX_OWN times already. */
    case TooManyReactions = 'tooManyReactions';

    /** What Email/react says when it refuses, in English as JMAP errors are. */
    public function description(): string
    {
        return match ($this) {
            self::SettingOff        => 'Sending reactions is switched off in the user\'s settings.',
            self::SendingOff        => 'Sending is switched off for this account.',
            self::NotSent           => 'Only mail that was sent or received can be reacted to.',
            self::IsReaction        => 'A reaction cannot be reacted to.',
            self::NoMessageId       => 'The email has no Message-ID to react to.',
            self::Encrypted         => 'Encrypted mail cannot be reacted to.',
            self::MailingList       => 'Mailing-list mail cannot be reacted to.',
            self::TooManyRecipients => 'The email has too many recipients to react to.',
            self::NotAddressed      => 'The email was not addressed to the user in To or Cc.',
            self::TooManyReactions  => 'The user has reacted to this email as often as allowed.',
        };
    }
}
