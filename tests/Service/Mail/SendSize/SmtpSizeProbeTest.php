<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\SendSize;

use App\Service\Mail\SendSize\SmtpSizeProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Reading SIZE (RFC 1870) from an EHLO answer (#1205).
 *
 * The answers are as the servers give them. "SIZE" with no number, or SIZE 0,
 * says there is no fixed limit — Dovecot's submission service answers so by
 * default — and is no limit to hold anyone to.
 */
final class SmtpSizeProbeTest extends TestCase
{
    /** @return iterable<string, array{string, ?int}> */
    public static function answers(): iterable
    {
        yield 'Gmail' => ["250-smtp.gmail.com at your service, [192.0.2.1]\r\n250-SIZE 35882577\r\n250-8BITMIME\r\n250-AUTH LOGIN PLAIN XOAUTH2\r\n250 SMTPUTF8\r\n", 35882577];
        yield 'last line'          => ["250-mx.example.test\r\n250-PIPELINING\r\n250 SIZE 52428800\r\n", 52428800];
        yield 'lower case'         => ["250-mx.example.test\r\n250-size 10240000\r\n250 OK\r\n", 10240000];
        yield 'no number'          => ["250-6487a3aaea26\r\n250-8BITMIME\r\n250-SIZE\r\n250 PIPELINING\r\n", null];
        yield 'zero'               => ["250-mx.example.test\r\n250-SIZE 0\r\n250 OK\r\n", null];
        yield 'no SIZE'            => ["250-mx.example.test\r\n250 PIPELINING\r\n", null];
        yield 'a word that starts so' => ["250-mx.example.test\r\n250-SIZEABLE 5\r\n250 OK\r\n", null];
    }

    #[DataProvider('answers')]
    public function testSizeIsReadFromTheEhloAnswer(string $answer, ?int $expected): void
    {
        self::assertSame($expected, SmtpSizeProbe::sizeIn($answer));
    }

    public function testAServerThatCannotBeReachedIsNoLimit(): void
    {
        // Nothing listens on port 1 here: refused at once, not timed out.
        self::assertNull(new SmtpSizeProbe(new NullLogger())->probe('127.0.0.1', 1, null));
    }
}
