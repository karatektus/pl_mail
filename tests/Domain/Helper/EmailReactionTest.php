<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\EmailReaction;
use App\Domain\Helper\MessageParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Gmail's reaction format (#1151): what counts as a reaction, and the parser
 * taking the reaction's part out of the attachments.
 *
 * The valid and invalid emoji are Google's own examples from the format page,
 * plus the ones a regex is most likely to get wrong: a family joined by ZWJ is
 * one emoji, a flag is two regional indicators, a keycap starts with a digit.
 */
final class EmailReactionTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function emoji(): iterable
    {
        yield 'heart with variation selector' => ['❤️'];
        yield 'thumbs up'                     => ['👍'];
        yield 'skin tone'                     => ['👍🏽'];
        yield 'zwj family'                    => ['👨‍👩‍👧‍👦'];
        yield 'flag'                          => ['🇩🇪'];
        yield 'keycap'                        => ['1️⃣'];
    }

    /** @return iterable<string, array{string}> */
    public static function notEmoji(): iterable
    {
        yield 'empty'        => [''];
        yield 'text'         => ['ok'];
        yield 'two emoji'    => ['👍👍'];
        yield 'emoji + text' => ['👍 yes'];
        yield 'digit alone'  => ['1'];
        yield 'one indicator' => ["\u{1F1E9}"];
        yield 'invalid utf8' => ["\xF0\x9F"];
    }

    #[DataProvider('emoji')]
    public function testAcceptsOneEmoji(string $emoji): void
    {
        self::assertSame($emoji, EmailReaction::emojiOf(EmailReaction::json($emoji)));
    }

    #[DataProvider('notEmoji')]
    public function testRefusesAnythingElse(string $text): void
    {
        self::assertNull(EmailReaction::emojiOf(json_encode(['emoji' => $text, 'version' => 1], JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}'));
    }

    /** Version must be the integer 1: "1" and 2 are both other formats. */
    public function testRefusesOtherVersions(): void
    {
        self::assertNull(EmailReaction::emojiOf('{"emoji":"👍","version":"1"}'));
        self::assertNull(EmailReaction::emojiOf('{"emoji":"👍","version":2}'));
        self::assertNull(EmailReaction::emojiOf('{"emoji":"👍"}'));
        self::assertNull(EmailReaction::emojiOf('not json'));
    }

    /**
     * The shape Gmail sends: text, reaction, html in one alternative. The
     * part used to be listed as an attachment called "attachment" — the chip
     * in the bug report.
     */
    public function testTheParserTakesTheReactionOutOfTheAttachments(): void
    {
        $parsed = MessageParser::parse(self::mail(<<<'MIME'
            Content-Type: multipart/alternative; boundary="b"

            --b
            Content-Type: text/plain; charset="UTF-8"

            Elena reacted via Gmail
            --b
            Content-Type: text/vnd.google.email-reaction+json; charset="UTF-8"

            {"emoji":"❤️","version":1}
            --b
            Content-Type: text/html; charset="UTF-8"

            <p>Elena reacted via Gmail</p>
            --b--
            MIME));

        self::assertSame('❤️', $parsed->reaction);
        self::assertSame([], $parsed->attachments);
        self::assertStringContainsString('reacted via Gmail', $parsed->textBody);
    }

    /** "Either the top-level part" — a reaction with nothing but itself. */
    public function testATopLevelReactionIsRead(): void
    {
        $parsed = MessageParser::parse(self::mail(<<<'MIME'
            Content-Type: text/vnd.google.email-reaction+json; charset="UTF-8"

            {"emoji":"🎉","version":1}
            MIME));

        self::assertSame('🎉', $parsed->reaction);
        self::assertSame([], $parsed->attachments);
    }

    /**
     * A part marked as an attachment is not a reaction, by Google's rules,
     * and neither is one with something that is not an emoji: both stay what
     * they were, a file somebody can open.
     */
    public function testAnAttachedOrInvalidPartIsNotAReaction(): void
    {
        foreach (['Content-Disposition: attachment; filename="r.json"' . "\n" . '{"emoji":"👍","version":1}', "\n" . '{"emoji":"hello","version":1}'] as $part) {
            $parsed = MessageParser::parse(self::mail("Content-Type: multipart/mixed; boundary=\"b\"\n\n--b\nContent-Type: text/plain\n\nHi\n--b\nContent-Type: text/vnd.google.email-reaction+json\n{$part}\n--b--\n"));

            self::assertNull($parsed->reaction);
            self::assertCount(1, $parsed->attachments);
        }
    }

    private static function mail(string $body): string
    {
        $head = "From: Elena <elena@example.test>\r\nTo: me@example.test\r\nSubject: Re: Plans\r\n"
            . "Message-ID: <r1@example.test>\r\nIn-Reply-To: <m1@example.test>\r\nMIME-Version: 1.0\r\n";

        return $head . str_replace("\n", "\r\n", $body) . "\r\n";
    }
}
