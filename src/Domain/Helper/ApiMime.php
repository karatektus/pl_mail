<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use Symfony\Component\Mime\Email;

/**
 * The raw MIME an HTTP send API is handed, Bcc header included.
 *
 * Email::toString() is the wrong serialisation for these senders, and the
 * reason is one line in Symfony: Message::getPreparedHeaders() removes Bcc,
 * because on SMTP the blind recipients travel in the envelope (RCPT TO) and
 * must never be written into the message itself. Gmail messages.send and
 * Graph sendMail have no envelope — both read the recipients out of the MIME
 * they are given — so the Bcc addresses were simply dropped: the mail left
 * without them and nothing said so.
 *
 * Both providers document the Bcc header as the way to address blind
 * recipients in a raw send, and both strip it before delivery, so writing it
 * here does not disclose anything to the visible recipients.
 *
 * A mail to Bcc recipients alone gets `To: undisclosed-recipients:;` (see
 * UndisclosedRecipients), except on Gmail: see forGmail().
 */
final class ApiMime
{
    public static function toString(Email $email): string
    {
        return self::serialise($email, UndisclosedRecipients::line($email));
    }

    /**
     * The same, without the empty group, because Gmail writes it itself.
     *
     * messages.send refuses a To: that is an empty group with 400 "Invalid To
     * header" — `undisclosed-recipients:;` and `undisclosed-recipients: ;`
     * alike — so since #1235 every mail to Bcc recipients alone from a Google
     * account failed to send (#1287). Handed the same mail with no To: at all, Gmail
     * delivers it with `To: undisclosed-recipients:;` of its own: measured on
     * 2026-12-25, a mail sent this way arrived at a server outside Google
     * with exactly that line. So the mail still leaves the way #1235 wants.
     *
     * Not by sending such a mail over Gmail's SMTP instead, as a sealed one
     * is (GmailSmtpDelivery): the outcome is the same line, and the API path
     * keeps what SMTP would lose — the thread id, the quota pacing.
     */
    public static function forGmail(Email $email): string
    {
        return self::serialise($email, '');
    }

    private static function serialise(Email $email, string $toLine): string
    {
        $headers = $email->getPreparedHeaders();
        $bcc     = $email->getBcc();

        if ([] !== $bcc) {
            $headers->addMailboxListHeader('Bcc', $bcc);
        }

        return $headers->toString() . $toLine . $email->getBody()->toString();
    }
}
