<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\ProviderAcceptTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The moment a provider took delivery, read out of the header it wrote. The
 * shapes below are copied from real mail, because the format is "whatever the
 * server felt like" inside a grammar that allows most things.
 */
final class ProviderAcceptTimeTest extends TestCase
{
    /**
     * @param string|list<string> $received
     */
    #[DataProvider('headers')]
    public function testTheNewestReceivedHeaderGivesTheTime(string|array $received, string $expectedUtc): void
    {
        $accepted = new ProviderAcceptTime()->fromHeaders(['received' => $received]);

        self::assertNotNull($accepted);
        self::assertSame($expectedUtc, gmdate('Y-m-d H:i:s', $accepted->getTimestamp()));
    }

    /**
     * @return iterable<string, array{string|list<string>, string}>
     */
    public static function headers(): iterable
    {
        yield 'Gmail, with a zone comment' => [
            'by 2002:a05:7208:a58f:b0:10d:f003:3eb3 with SMTP id iq15csp261064rbb;        Wed, 7 Oct 2026 05:15:46 -0700 (PDT)',
            '2026-10-07 12:15:46',
        ];

        yield 'several hops: the first is the newest' => [
            [
                'from www313.your-server.de by www313.your-server.de with LMTP id zw/zCkxoxmpNywAAUfZx5Q (envelope-from <job@example.test>); Wed, 07 Oct 2026 17:42:04 +0200',
                'from dd26934.kasserver.com ([85.13.145.212]) by www313.your-server.de with esmtps; Wed, 07 Oct 2026 17:31:00 +0200',
            ],
            '2026-10-07 15:42:04',
        ];

        yield 'a semicolon earlier in the route' => [
            'from a.example.test (a.example.test; helo=a) by mx.example.test with ESMTPS; Tue, 06 Oct 2026 19:53:02 -0700 (PDT)',
            '2026-10-07 02:53:02',
        ];

        // RFC 5322 §2.2.3: the CRLF of a fold is not part of the value. A
        // server that folded inside the date made the header unreadable.
        yield 'a date folded across lines after the semicolon' => [
            "from a.example.test ([192.0.2.10])\r\n by smtp.provider.example with ESMTPS id 1a2b3c\r\n for <list@example.test>; Mon, 14 Dec 2026\r\n 14:58:35 +0000",
            '2026-12-14 14:58:35',
        ];

        yield 'a fold before the semicolon and one after it' => [
            "from a.example.test (a.example.test)\r\n by mx.example.test with ESMTPS;\r\n\tMon, 14 Dec 2026 14:58:35 +0000",
            '2026-12-14 14:58:35',
        ];

        yield 'the newest hop names no date, the next one does' => [
            [
                'from a.example.test by mx.example.test with ESMTPS id 1a2b3c',
                'from prev.example.test ([192.0.2.11]) by mx.example.test with esmtps; Mon, 14 Dec 2026 14:55:01 +0000',
            ],
            '2026-12-14 14:55:01',
        ];

        yield 'the newest hop has an unreadable date, the next one does not' => [
            [
                'from a.example.test by mx.example.test with ESMTPS; some time last week, probably',
                'from prev.example.test ([192.0.2.11]) by mx.example.test with esmtps; Mon, 14 Dec 2026 14:55:01 +0000',
            ],
            '2026-12-14 14:55:01',
        ];

        yield 'the newest hop is folded and readable, so it beats the older one' => [
            [
                "from a.example.test by smtp.provider.example with ESMTPS;\r\n\tMon, 14 Dec 2026\r\n 14:58:35 +0000",
                'from prev.example.test by smtp.provider.example with esmtps; Mon, 14 Dec 2026 14:57:00 +0000',
            ],
            '2026-12-14 14:58:35',
        ];
    }

    public function testTheTimeIsInThisProcessesZoneLikeEveryOtherDateOnTheRow(): void
    {
        $accepted = new ProviderAcceptTime()->fromHeaders(['received' => 'by mx.example.test; Wed, 7 Oct 2026 05:15:46 -0700']);

        self::assertNotNull($accepted);
        self::assertSame(date_default_timezone_get(), $accepted->getTimezone()->getName());
    }

    /**
     * @param array<string, string|list<string>>|null $headers
     */
    #[DataProvider('unusable')]
    public function testMailThatDidNotArriveHasNoAcceptTime(?array $headers): void
    {
        self::assertNull(new ProviderAcceptTime()->fromHeaders($headers));
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>|null}>
     */
    public static function unusable(): iterable
    {
        yield 'no headers at all'      => [null];
        yield 'a draft: no Received'   => [['subject' => 'Hello']];
        yield 'no date part'           => [['received' => 'by mx.example.test with SMTP']];
        yield 'a date that is not one' => [['received' => 'by mx.example.test; some time last week, probably']];
        yield 'an empty list'          => [['received' => []]];
        yield 'several hops, none with a date' => [['received' => [
            'by mx.example.test with SMTP id 1a2b3c',
            'by prev.example.test; some time last week, probably',
        ]]];
    }
}
