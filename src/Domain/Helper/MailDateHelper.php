<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use App\Domain\DTO\Mail\ParsedMessage;
use DateTimeImmutable;
use DateTimeZone;

/**
 * When a message was written, read from whatever the message and its server
 * say about it (#1320).
 *
 * Two jobs, both for mail whose `Date:` header does not give a usable answer:
 *
 * ── Reading the dates RFC 5322 does not allow ────────────────────────────────
 * zbateson reads a well-formed Date and the common obsolete forms, and
 * MessageParser asks it first. What it cannot read it reads as nothing, and a
 * few shapes real mailers wrote are common enough in old mailboxes to be worth
 * reading here instead:
 *
 *   asctime        `Tue Dec  6 07:13:28 2011` — C's ctime(), month first and
 *                  year last. zbateson does not refuse this one: it takes the
 *                  year for a zone offset that lost its sign and dates the mail
 *                  in the current year at +20:11, so it is recognised BEFORE
 *                  the parser is asked, not after.
 *   Windows zones  `… 12:34:08 Pacific Daylight Time`, the long names Outlook
 *                  versions wrote, read through a short table; a name that is
 *                  not in it is dropped and the time read as UTC, which is
 *                  hours out at worst rather than years.
 *   unsigned zone  `… 15:00:00 0`, an offset without its sign.
 *
 * A month in another language (`20 juil. 2011`) is not read: a table per
 * language is a long tail, and the fallbacks below date such a message from
 * the same delivery anyway.
 *
 * ── Dating a message whose Date says nothing ─────────────────────────────────
 * dateOf() is the order every protocol uses: the Date header; then the topmost
 * `Received:` header, which the receiving server stamped on delivery; then
 * when the server says the message arrived (IMAP INTERNALDATE, JMAP
 * receivedAt); and only then the fallback the caller gives, which is the
 * moment of the fetch. Received comes before the server's arrival time
 * because a mailbox migrated from another provider has every message's
 * INTERNALDATE set to the day of the migration, while its Received headers
 * still say when it was delivered. A copy of sent mail has no Received
 * header, and that is the mail INTERNALDATE is for.
 *
 * Before this the fallback came straight after the Date header, so a sent copy
 * without a Date or a 2008 message with a Windows zone name was dated the day
 * it was imported and sorted to the top of the inbox.
 */
final class MailDateHelper
{
    /**
     * Windows' long zone names, by what comes before "Standard Time" or
     * "Daylight Time", as minutes east of UTC in standard time. Daylight
     * (or "Summer") time is an hour on. The ones mail from that era carries in
     * practice, not Windows' whole list: an unknown name is read as UTC.
     *
     * @var array<string, int>
     */
    private const array WINDOWS_ZONES = [
        'hawaiian'         => -600,
        'alaskan'          => -540,
        'pacific'          => -480,
        'mountain'         => -420,
        'central'          => -360,
        'eastern'          => -300,
        'atlantic'         => -240,
        'gmt'              => 0,
        'greenwich'        => 0,
        'w. europe'        => 60,
        'central europe'   => 60,
        'central european' => 60,
        'romance'          => 60,
        'e. europe'        => 120,
        'aus eastern'      => 600,
    ];

    /**
     * The shapes a date is read in once it has been brought to "day month
     * year time zone". `!` so a field a format does not name is zero rather
     * than now's; a zone that is not there leaves UTC, which createFromFormat
     * is given.
     *
     * @var list<string>
     */
    private const array FORMATS = [
        '!j M Y H:i:s O',
        '!j M Y H:i O',
        '!j M Y H:i:s T',
        '!j M Y H:i T',
        '!j M Y H:i:s',
        '!j M Y H:i',
    ];

    /**
     * The asctime shape: optional weekday, month, day, time, an optional zone
     * some writers put in, and the year last.
     */
    private const string ASCTIME = '~^(?:[A-Za-z]{3},?\s+)?([A-Za-z]{3})\s+(\d{1,2})\s+(\d{1,2}:\d{2}(?::\d{2})?)\s+(?:([A-Za-z]{1,5}|[+-]\d{4})\s+)?(\d{4})$~';

    /**
     * The date a message is filed under — see the class docblock for the
     * order, and dateFromHeader() in MessageSyncer for the caller's half.
     *
     * Every candidate passes the same test, usable(): a date at or before the
     * epoch is a mailer's zero, whichever header it is in.
     */
    public static function dateOf(ParsedMessage $parsed, DateTimeImmutable $fallback): DateTimeImmutable
    {
        return self::writtenAt($parsed) ?? $fallback;
    }

    /**
     * The same, with null where dateOf() would fall back: what
     * MessageDateBackfillTask needs, since for a stored row "nothing in the
     * message says" means asking the server, not writing now.
     */
    public static function writtenAt(ParsedMessage $parsed): ?DateTimeImmutable
    {
        $received = $parsed->header('Received');

        return self::usable($parsed->date)
            ?? self::usable(null === $received ? null : self::ofReceived($received))
            ?? self::usable($parsed->arrivedAt);
    }

    /**
     * The instant, in UTC, or null when it is no date at all: absent, or at or
     * before the epoch — a mailer's zero, not when the mail was written.
     */
    public static function usable(?\DateTimeInterface $date): ?DateTimeImmutable
    {
        if (null === $date || $date->getTimestamp() <= 0) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * A date in one of the shapes the class docblock lists, or in plain RFC
     * 5322; null when it is in none of them.
     *
     * MessageParser calls this only after zbateson has read nothing, except
     * for asctime(), which it has to ask first.
     */
    public static function parse(string $value): ?DateTimeImmutable
    {
        $value = self::tidy($value);

        if ('' === $value) {
            return null;
        }

        $asctime = self::asctime($value);

        if (null !== $asctime) {
            return $asctime;
        }

        // The weekday says nothing the date does not, and is sometimes in
        // another language or spelled out in full.
        $value = (string) preg_replace('~^[A-Za-z]+\.?,?\s+(?=\d)~', '', $value);

        if (1 === preg_match('~^(.*\d{1,2}:\d{2}(?::\d{2})?)\s+([A-Za-z. ]+?)\s+(Standard|Daylight|Summer)\s+Time$~i', $value, $match)) {
            $value = sprintf('%s %s', $match[1], self::windowsOffset($match[2], $match[3]));
        }

        if (1 === preg_match('~^(.*\d{1,2}:\d{2}(?::\d{2})?)\s+(\d{1,4})$~', $value, $match)) {
            $value = sprintf('%s +%04d', $match[1], (int) $match[2]);
        }

        return self::fromParts($value);
    }

    /**
     * A date in C's asctime shape, or null when the value is not one.
     *
     * Public because MessageParser has to ask it before zbateson, which reads
     * this shape wrong rather than not at all (see the class docblock).
     */
    public static function asctime(string $value): ?DateTimeImmutable
    {
        if (1 !== preg_match(self::ASCTIME, self::tidy($value), $match)) {
            return null;
        }

        return self::fromParts(trim(sprintf(
            '%s %s %s %s %s',
            $match[2],
            $match[1],
            $match[5],
            $match[3],
            $match[4],
        )));
    }

    /**
     * When the server that wrote a `Received:` header took the message: the
     * date after its last semicolon, as RFC 5321 places it.
     */
    public static function ofReceived(string $received): ?DateTimeImmutable
    {
        $semicolon = strrpos($received, ';');

        if (false === $semicolon) {
            return null;
        }

        return self::parse(substr($received, $semicolon + 1));
    }

    /**
     * An IMAP INTERNALDATE, `09-Apr-2025 20:23:37 +0200`, in UTC; null when
     * the server sent something else. The day may be padded with a space.
     */
    public static function ofInternalDate(mixed $value): ?DateTimeImmutable
    {
        if (false === is_string($value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!j-M-Y H:i:s O', trim($value));

        if (false === $date || false !== DateTimeImmutable::getLastErrors()) {
            return null;
        }

        return self::usable($date);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Comments out, whitespace folded. `(CEST)` after an offset is a
     * comment, and folded headers arrive with line breaks inside.
     */
    private static function tidy(string $value): string
    {
        $value = (string) preg_replace('~\([^()]*\)~', ' ', $value);

        return trim((string) preg_replace('~\s+~', ' ', $value));
    }

    private static function windowsOffset(string $name, string $season): string
    {
        $minutes = self::WINDOWS_ZONES[strtolower(trim($name))] ?? null;

        if (null === $minutes) {
            return '+0000';
        }

        if (0 !== strcasecmp($season, 'Standard')) {
            $minutes += 60;
        }

        return sprintf('%s%02d%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
    }

    /**
     * "day month year time [zone]" as an instant, or null. A date PHP had to
     * bend to read — 31 Feb, 25:00 — is no date: getLastErrors() is false
     * only when it read the value as written.
     */
    private static function fromParts(string $value): ?DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');

        foreach (self::FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, $utc);

            if (false !== $date && false === DateTimeImmutable::getLastErrors()) {
                return $date->setTimezone($utc);
            }
        }

        return null;
    }
}
