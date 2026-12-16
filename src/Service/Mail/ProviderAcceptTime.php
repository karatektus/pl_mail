<?php

declare(strict_types=1);

namespace App\Service\Mail;

use DateTimeImmutable;
use Throwable;

/**
 * When the user's own mail provider took delivery of a message.
 *
 * Read from the newest `Received:` header that yields a date. This is a
 * best-effort timestamp: the newest hop was normally written by the receiving
 * server with its own clock, but if its date cannot be read, falling back to
 * an older parseable hop may use an intermediate relay's clock, not the final
 * provider's. A date recovered from a folded header or an older hop is stored
 * as providerAcceptedAt; when no hop yields a date, the field stays NULL. A
 * header we cannot read is no verdict on the ones below it: the next hop may
 * well name a time we can parse.
 *
 * WHY NOT THE DATE THE MESSAGE ALREADY CARRIES. Message::$receivedAt is the
 * right date to show and to sort by, and the wrong one to measure from. On
 * IMAP it is the `Date:` header: the sender's clock, set when the mail was
 * written. On Gmail it is `internalDate`, which is documented as the moment
 * Google accepted the message and in practice follows the `Date:` header too.
 * A newsletter stamped when its batch was built, a first-time sender held back
 * by greylisting, an application answered by a queue that runs every ten
 * minutes — each was reported by Admin → Performance as plMail being that late,
 * when plMail had stored it within seconds of it existing anywhere plMail
 * could see.
 *
 * The header's last `;` separates the route from the date (RFC 5322 §3.6.7);
 * what follows may end in a comment — "(PDT)" — which is dropped. The header
 * may also be folded over several lines (RFC 5322 §2.2.3); the CRLF is not
 * part of the value and has to come out before the date is read, or a fold
 * that lands inside the date leaves DateTimeImmutable with a "\r\n" it will
 * not parse.
 */
final class ProviderAcceptTime
{
    /**
     * @param array<string, string|list<string>>|null $headers as HeaderNormalizer leaves them
     */
    public function fromHeaders(?array $headers): ?DateTimeImmutable
    {
        $received = $headers['received'] ?? null;

        if (true === is_string($received)) {
            $received = [$received];
        }

        if (false === is_array($received)) {
            return null;
        }

        // Several hops is the normal case, newest first. Returning the first
        // parseable hop is best-effort: a fallback may be an intermediate
        // relay's clock, not necessarily the final mail provider's.
        foreach ($received as $hop) {
            $parsed = self::fromHop($hop);

            if (null !== $parsed) {
                return $parsed;
            }
        }

        return null;
    }

    private static function fromHop(mixed $hop): ?DateTimeImmutable
    {
        if (false === is_string($hop)) {
            return null;
        }

        // RFC 5322 §2.2.3: the CRLF of a fold is not part of the value.
        $hop = (string) preg_replace('/\r?\n[ \t]+/', ' ', $hop);

        $semicolon = strrpos($hop, ';');

        if (false === $semicolon) {
            return null;
        }

        $date = trim((string) preg_replace('/\([^()]*\)/', '', substr($hop, $semicolon + 1)));

        if ('' === $date) {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($date);
        } catch (Throwable) {
            return null;
        }

        // In the process's own zone, like every other date on the row: the
        // column has no zone of its own, so "05:15 -0700" stored as it stands
        // would be read back as a quarter past five here.
        return new DateTimeImmutable()->setTimestamp($parsed->getTimestamp());
    }
}
