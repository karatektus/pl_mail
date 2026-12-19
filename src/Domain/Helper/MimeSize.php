<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use App\Entity\Mail\Message;
use Symfony\Component\Mime\Email;

/**
 * How large a message is as a mail server counts it: the MIME, encoded (#1205).
 *
 * The number a send limit is compared with. A 25 MB file is about 34 MB once
 * base64 has written it out in 76-character lines, and that is what a server's
 * SIZE limit measures — the sum of the files said 25 and was wrong by a third.
 *
 * Two answers. measure() is exact, for a message already built, and is what the
 * send itself is held to. estimate() is for a draft that has not been built
 * yet — the compose window, the send button — and errs on the large side, by a
 * few kilobytes of headers, rather than wave through a mail the server then
 * refuses. assets/controllers/compose/compose_controller.js
 * (#estimatedMimeBytes) repeats the attachment half of it; the two are kept in
 * step by hand.
 */
final class MimeSize
{
    /** Headers, boundaries and the empty lines between parts, rounded up. */
    private const int ENVELOPE = 4 * 1024;

    /** One part's own headers: type, disposition, filename, encoding. */
    private const int PART_HEADERS = 512;

    /** Per recipient, as it is written into To, Cc or Bcc. */
    private const int PER_ADDRESS = 96;

    /** Exact: the bytes of the built message. */
    public static function measure(Email $email): int
    {
        return strlen(ApiMime::toString($email));
    }

    /** Large-side estimate for a draft, from what is stored on it. */
    public static function estimate(Message $draft): int
    {
        $addresses = count($draft->toAddresses ?? []) + count($draft->ccAddresses ?? []) + count($draft->bccAddresses ?? []);
        $bytes     = self::ENVELOPE + $addresses * self::PER_ADDRESS + strlen((string) $draft->subject) * 3;

        $bytes += self::quotedPrintable((string) $draft->bodyHtml);
        $bytes += self::quotedPrintable((string) $draft->bodyText);

        foreach ($draft->messageParts as $part) {
            $bytes += self::PART_HEADERS + strlen((string) $part->filename) + self::base64((int) $part->size);
        }

        return $bytes;
    }

    /** A file of $bytes, as base64 in 76-character lines with CRLF after each. */
    public static function base64(int $bytes): int
    {
        if ($bytes <= 0) {
            return 0;
        }

        $encoded = 4 * intdiv($bytes + 2, 3);

        return $encoded + 2 * intdiv($encoded + 75, 76);
    }

    /**
     * Text as quoted-printable, which is how a UTF-8 body goes out: three
     * bytes for every byte outside printable ASCII and for "=", one for the
     * rest, and a soft line break every 75.
     */
    private static function quotedPrintable(string $text): int
    {
        if ('' === $text) {
            return 0;
        }

        $escaped = preg_match_all('/[^\x20-\x3C\x3E-\x7E\r\n\t]/', $text);
        $bytes   = strlen($text) + 2 * (int) $escaped;

        return $bytes + 3 * intdiv($bytes, 75);
    }
}
