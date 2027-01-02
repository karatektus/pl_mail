<?php

declare(strict_types=1);

namespace App\Service\Mail\Mime;

use App\Domain\Helper\UndisclosedRecipients;
use Symfony\Component\Mime\Email;

/**
 * The mail plMail sends for a person: an Email that, sent to Bcc recipients
 * alone, is written with `To: undisclosed-recipients:;` (see
 * UndisclosedRecipients for why).
 *
 * Without it such a mail left with no To: header at all (#1235). One landed in
 * Outlook's Junk folder, and the way around it, sending it to oneself with the
 * group in Bcc, got it PGP-signed because the person's own address has a key.
 *
 * The line goes in where the Email becomes bytes: Symfony's SMTP transport
 * writes it through toIterable() (SentMessage), the Sent copy and the raw
 * message plMail keeps through toString(). So SmtpMailSender,
 * GmailSmtpDelivery and OutlookSmtpDelivery send it unchanged and none of them
 * needs to know. The HTTP send APIs do not serialise the Email but join its
 * headers and body in ApiMime, which adds the same line there — except for
 * Gmail's, which refuses it and writes it itself (ApiMime::forGmail()).
 *
 * Built by MessageSendService::buildEmail(), the one place an outgoing mail
 * is made, rather than the rule repeated in each sender.
 */
class OutgoingEmail extends Email
{
    public function toString(): string
    {
        return implode('', iterator_to_array($this->toIterable(), false));
    }

    /**
     * Message::toIterable(), with the line after the prepared headers. The
     * body's own headers (Content-Type and the rest) follow, so it sits inside
     * the header block. Email::getBody() is never null, unlike Message's, so
     * the TextPart fallback there is not needed here.
     */
    public function toIterable(): iterable
    {
        yield $this->getPreparedHeaders()->toString() . UndisclosedRecipients::line($this);
        yield from $this->getBody()->toIterable();
    }
}
