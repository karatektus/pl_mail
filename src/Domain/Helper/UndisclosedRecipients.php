<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use Symfony\Component\Mime\Email;

/**
 * The To: line a mail with only Bcc recipients is written with:
 * `To: undisclosed-recipients:;`, the empty group of RFC 5322 §3.4 (#1235).
 *
 * Symfony writes no To: header for a mail that names nobody in To or Cc: the
 * blind recipients travel in the SMTP envelope, or for an HTTP send API in a
 * Bcc header the provider strips, so the message itself named nobody. RFC 5322
 * allows that, but it is not what mail software writes — Outlook, Gmail and
 * Thunderbird put the empty group there — and spam filters score its absence
 * (SpamAssassin's MISSING_HEADERS, Rspamd's MISSING_TO).
 *
 * A line to put among the serialised headers, not a header on the Email:
 * Symfony's Headers takes only a MailboxListHeader for To, which is final, and
 * an Address refuses a group. Written in two places from here: OutgoingEmail,
 * for everything that serialises the Email itself (SMTP, the Sent copy, the
 * raw message kept), and ApiMime, which joins headers and body on its own for
 * the HTTP send APIs — all but Gmail's, which refuses the line and writes it
 * itself (ApiMime::forGmail()). Reading the group back is
 * RecipientHeaderHelper's.
 */
final class UndisclosedRecipients
{
    public const string HEADER = "To: undisclosed-recipients:;\r\n";

    /** Whether the mail goes to Bcc recipients alone, and so needs the line. */
    public static function applies(Email $email): bool
    {
        return [] === $email->getTo() && [] === $email->getCc() && [] !== $email->getBcc();
    }

    /** The line, or nothing when the mail names somebody in To or Cc. */
    public static function line(Email $email): string
    {
        return true === self::applies($email) ? self::HEADER : '';
    }
}
