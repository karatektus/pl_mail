<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\DTO\Mail\ParsedMessage;
use App\Domain\Helper\MailDateHelper;
use App\Domain\Helper\MessageParser;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A message is dated by what it says about itself, and the moment of the
 * fetch is the last resort rather than the second (#1320).
 *
 * An import of 41,700 messages from an Infomaniak mailbox filed eleven old
 * messages under the day of the import and six under the current year: seven
 * had no Date header, four had one zbateson could not read, and six were in
 * C's asctime shape, which zbateson reads as this year at +20:11. The shapes
 * of the report are the cases here, read through MessageParser as a sync
 * reads them, and the order of the fallbacks is pinned on its own, since a
 * wrong order is silent: every message still gets a date.
 *
 * A plain TestCase: nothing here touches the container or a database.
 */
final class MailDateHelperTest extends TestCase
{
    /**
     * Date headers from the report, and the neighbours of each shape.
     *
     * @return iterable<string, array{string, ?string}>
     */
    public static function dateHeaders(): iterable
    {
        yield 'Windows zone, daylight' => ['Fri, 25 Jul 2008 12:34:08 Pacific Daylight Time', '2008-07-25 19:34:08'];
        yield 'Windows zone, second'   => ['Wed, 01 Oct 2008 11:38:49 Pacific Daylight Time', '2008-10-01 18:38:49'];
        yield 'Windows zone, standard' => ['Mon, 12 Jan 2009 09:00:00 W. Europe Standard Time', '2009-01-12 08:00:00'];
        // Not in the table: hours out at worst, which beats a year out.
        yield 'Windows zone, unknown'  => ['Mon, 12 Jan 2009 09:00:00 Martian Standard Time', '2009-01-12 09:00:00'];
        yield 'offset without sign'    => ['Wed, 26 Nov 2008 15:00:00 0', '2008-11-26 15:00:00'];
        // The one zbateson reads wrong rather than not at all.
        yield 'asctime'                => ['Tue Dec  6 07:13:28 2011', '2011-12-06 07:13:28'];
        yield 'asctime with a zone'    => ['Tue Dec 6 07:13:28 PST 2011', '2011-12-06 15:13:28'];
        // Still zbateson's, and must stay as it reads them.
        yield 'RFC 5322 with comment'  => ['Fri, 25 Jul 2025 15:58:46 +0200 (CEST)', '2025-07-25 13:58:46'];
        yield 'zone abbreviation'      => ['Fri, 25 Jul 2025 15:58:46 EDT', '2025-07-25 19:58:46'];
        // Left to the fallbacks: a table of month names per language is a
        // long tail, and the message's delivery dates it anyway.
        yield 'French month'           => ['20 juil. 2011 15:48:35 +0000', null];
        yield 'prose'                  => ['sometime last tuesday-ish', null];
    }

    #[DataProvider('dateHeaders')]
    public function testTheParserReadsTheShapesOldMailersWrote(string $header, ?string $expected): void
    {
        $date = MessageParser::parse("Date: {$header}\r\nSubject: Test\r\n\r\n")->date;

        self::assertSame($expected, $date?->format('Y-m-d H:i:s'));
        self::assertSame(null === $date ? null : 'UTC', $date?->getTimezone()->getName());
    }

    /** A date PHP would have to bend to read is no date. */
    public function testAnImpossibleDateIsNoDateRatherThanTheNextMonth(): void
    {
        self::assertNull(MailDateHelper::parse('31 Feb 2011 10:00:00 +0000'));
    }

    public function testTheDateHeaderComesFirst(): void
    {
        $parsed = MessageParser::parse(self::message(date: 'Mon, 07 Apr 2025 10:00:00 +0000'))
            ->withArrival(new DateTimeImmutable('2025-04-09 18:23:37 UTC'));

        self::assertSame('2025-04-07 10:00:00', self::dated($parsed));
    }

    /**
     * Received before the server's arrival time: a mailbox moved from another
     * provider carries the day of the move as every INTERNALDATE.
     */
    public function testWithoutADateTheReceivedHeaderComesBeforeTheServersArrivalTime(): void
    {
        $parsed = MessageParser::parse(self::message(received: [
            'from relay.example.test by mx.example.test; Tue, 08 Apr 2025 12:00:00 +0200',
            'from client.example.test by relay.example.test; Tue, 08 Apr 2025 11:59:00 +0200',
        ]))->withArrival(new DateTimeImmutable('2026-12-28 14:00:00 UTC'));

        self::assertSame('2025-04-08 10:00:00', self::dated($parsed), 'the topmost Received, which the last server wrote');
    }

    /** The report's sent copy: no Date, no Received, an INTERNALDATE. */
    public function testASentCopyWithoutADateIsDatedByTheServersArrivalTimeRatherThanTheFetch(): void
    {
        $parsed = MessageParser::parse(self::message())
            ->withArrival(MailDateHelper::ofInternalDate('09-Apr-2025 20:23:37 +0200'));

        self::assertSame('2025-04-09 18:23:37', self::dated($parsed));
    }

    public function testAnUnreadableReceivedHeaderFallsThroughToTheArrivalTime(): void
    {
        $parsed = MessageParser::parse(self::message(received: ['from somewhere by somewhere else']))
            ->withArrival(new DateTimeImmutable('2025-04-09 18:23:37 UTC'));

        self::assertSame('2025-04-09 18:23:37', self::dated($parsed));
    }

    public function testAMessageThatSaysNothingIsDatedByTheFallback(): void
    {
        self::assertSame('2026-12-28 12:00:00', self::dated(MessageParser::parse(self::message())));
        self::assertNull(MailDateHelper::writtenAt(MessageParser::parse(self::message())));
    }

    /** A mailer's zero is not a date, in whichever place it is written. */
    public function testAnArrivalAtTheEpochIsNoDate(): void
    {
        $parsed = MessageParser::parse(self::message(date: 'Thu, 01 Jan 1970 00:00:00 +0000'))
            ->withArrival(new DateTimeImmutable('@0'));

        self::assertSame('2026-12-28 12:00:00', self::dated($parsed));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function internalDates(): iterable
    {
        yield 'two-digit day'   => ['09-Apr-2025 20:23:37 +0200', '2025-04-09 18:23:37'];
        yield 'space-padded'    => [' 9-Apr-2025 20:23:37 +0200', '2025-04-09 18:23:37'];
        yield 'not a date'      => ['yesterday', null];
        yield 'nothing sent'    => [null, null];
    }

    #[DataProvider('internalDates')]
    public function testAnInternalDateIsReadInUtc(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, MailDateHelper::ofInternalDate($value)?->format('Y-m-d H:i:s'));
    }

    // ---------------------------------------------------------------- helpers

    private static function dated(ParsedMessage $parsed): string
    {
        return MailDateHelper::dateOf($parsed, new DateTimeImmutable('2026-12-28 12:00:00 UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @param list<string> $received topmost first, as servers prepend them
     */
    private static function message(?string $date = null, array $received = []): string
    {
        $headers = '';

        foreach ($received as $line) {
            $headers .= "Received: {$line}\r\n";
        }

        if (null !== $date) {
            $headers .= "Date: {$date}\r\n";
        }

        return $headers
            . "From: Sender <sender@example.test>\r\n"
            . "Message-ID: <dated@example.test>\r\n"
            . "Subject: Test\r\n\r\nHello.\r\n";
    }
}
