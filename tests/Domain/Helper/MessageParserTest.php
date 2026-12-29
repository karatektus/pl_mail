<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\DTO\Mail\ParsedPart;
use App\Domain\Helper\AddressHelper;
use App\Domain\Helper\MessageParser;
use App\Domain\Helper\PdfAttachment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What MessageParser makes of the mail that each needed a correction of its
 * own while webklex parsed (#82). Every case below was a bug report, and each
 * is read here through the real parser, so the parser can be upgraded or
 * replaced with this as the check. Every header below is invented.
 */
final class MessageParserTest extends TestCase
{
    private const string ENVELOPE = "From: NoReply@example.test\r\n"
        . "To: someone@example.test\r\n"
        . "Subject: Statement\r\n"
        . "Date: Tue, 17 Nov 2026 03:15:55 +0000\r\n"
        . "Message-ID: <statement-1@example.test>\r\n"
        . "MIME-Version: 1.0\r\n";

    /**
     * Two lines were joined into a date Carbon refused; three or more became
     * an array preg_match() refused. Either way webklex threw and the message
     * was never stored (#357).
     *
     * @return array<string, array{int}>
     */
    public static function repeats(): array
    {
        return ['twice' => [2], 'three times' => [3]];
    }

    #[DataProvider('repeats')]
    public function testARepeatedDateIsReadAsTheFirst(int $times): void
    {
        $header = "From: a@example.test\r\nSubject: Dated " . $times . " times\r\n";

        for ($hour = 10; $hour < 10 + $times; ++$hour) {
            $header .= 'Date: Mon, 19 Oct 2026 ' . $hour . ":00:00 +0000\r\n";
        }

        $blob    = $header . "\r\nBody.\r\n";
        $message = MessageParser::parse($blob);

        self::assertSame('Dated ' . $times . ' times', $message->subject);
        self::assertSame('2026-10-19 10:00:00', $message->date?->format('Y-m-d H:i:s'));
        self::assertSame(rtrim($header, "\r\n"), $message->rawHeader(), 'every line the message arrived with');
        self::assertSame($blob, $message->raw, 'the original is kept byte for byte');
        self::assertStringContainsString('Body.', $message->textBody);
    }

    /**
     * The name given only in Content-Type, with a bare disposition (#718).
     * webklex used its checksum of the part instead: the chip read "57d5c7cb",
     * the download had no extension, and a PDF sent as octet-stream had no
     * preview.
     */
    public function testANameGivenOnlyInContentTypeIsTheName(): void
    {
        $part = $this->onlyAttachment(
            "Content-Type: application/octet-stream; name=TNNTST02_10561121.PDF\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment\r\n",
        );

        self::assertSame('TNNTST02_10561121.PDF', $part->filename);
        self::assertTrue(PdfAttachment::matches($part->contentType, $part->filename), 'it previews as a PDF');
    }

    /**
     * Every way a name is written: RFC 2231, an RFC 2047 encoded word, and
     * the raw Latin-1 a Windows client sends, which Postgres refused (#81).
     * The disposition's name wins over the type's when both are given.
     *
     * @return iterable<string, array{string}>
     */
    public static function namings(): iterable
    {
        yield 'RFC 2231'        => ["Content-Type: application/pdf\r\nContent-Disposition: attachment; filename*=UTF-8''Erkl%C3%A4rung.pdf\r\n"];
        yield 'encoded word'    => ["Content-Type: application/pdf; name=\"=?UTF-8?B?RXJrbMOkcnVuZy5wZGY=?=\"\r\nContent-Disposition: attachment\r\n"];
        yield 'raw Latin-1'     => ["Content-Type: application/pdf\r\nContent-Disposition: attachment; filename=\"Erkl\xE4rung.pdf\"\r\n"];
        yield 'both, disposition first' => ["Content-Type: application/pdf; name=\"other.pdf\"\r\nContent-Disposition: attachment; filename=\"Erklärung.pdf\"\r\n"];
    }

    #[DataProvider('namings')]
    public function testANameIsReadHoweverItIsWritten(string $headers): void
    {
        self::assertSame('Erklärung.pdf', $this->onlyAttachment($headers . "Content-Transfer-Encoding: base64\r\n")->filename);
    }

    /** A part with no name anywhere has none, and the caller names it. */
    public function testANamelessPartHasNoName(): void
    {
        self::assertNull($this->onlyAttachment("Content-Type: application/octet-stream\r\nContent-Disposition: attachment\r\nContent-Transfer-Encoding: base64\r\n")->filename);
    }

    /**
     * The charset a body declares is the sender's claim, and three lies are
     * common. Each is read as the bytes are, not as the label says.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function charsetLies(): iterable
    {
        // A sender composing in UTF-8 and stamping Latin-1: "GrÃ¼ÃŸe" if believed.
        yield 'UTF-8 under ISO-8859-1'      => ['ISO-8859-1', "Gr\xC3\xBC\xC3\x9Fe", 'Grüße'];
        // Latin-1 under us-ascii: a raw 0xFC that Postgres refuses (#81).
        yield 'Latin-1 under us-ascii'      => ['us-ascii', "f\xFCr", 'für'];
        // One Windows-1252 euro in a part that says UTF-8.
        yield 'Windows-1252 under UTF-8'    => ['utf-8', "f\xC3\xBCr 5\x80", 'für 5€'];
    }

    #[DataProvider('charsetLies')]
    public function testABodyIsReadAsItsBytesAreNotAsItsLabelSays(string $declared, string $bytes, string $expected): void
    {
        $message = MessageParser::parse(
            self::ENVELOPE
            . "Content-Type: text/plain; charset={$declared}\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $bytes . "\r\n",
        );

        self::assertSame($expected, trim($message->textBody));
    }

    /**
     * Apple Mail splits an HTML body around each inline image. Every piece is
     * the letter, so every piece is kept, in order.
     */
    public function testAnHtmlBodySplitAroundAnImageIsKeptWhole(): void
    {
        $message = MessageParser::parse(
            self::ENVELOPE
            . "Content-Type: multipart/mixed; boundary=\"B\"\r\n\r\n"
            . "--B\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>one</p>\r\n"
            . "--B\r\nContent-Type: image/png\r\nContent-Disposition: inline; filename=a.png\r\nContent-ID: <img1@example.test>\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\niVBORw0KGgo=\r\n"
            . "--B\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>two</p>\r\n"
            . "--B--\r\n",
        );

        self::assertSame("<p>one</p>\n<p>two</p>", $message->htmlBody);
        self::assertCount(1, $message->attachments);
        self::assertSame('img1@example.test', $message->attachments[0]->contentId, 'without its angle brackets');
        self::assertSame('inline', $message->attachments[0]->disposition);
    }

    /** An attached message is one attachment, whole, not its parts. */
    public function testAnAttachedMessageIsKeptWhole(): void
    {
        $part = $this->onlyAttachment("Content-Type: message/rfc822\r\nContent-Disposition: attachment\r\n", "From: a@example.test\r\nSubject: inner\r\n\r\nInner body.");

        self::assertSame('message/rfc822', $part->contentType);
        self::assertStringContainsString('Subject: inner', $part->content);
    }

    /** A hand-written .eml with bare LF is split where its header ends. */
    public function testAMessageWithBareLineFeedsIsReadToo(): void
    {
        $message = MessageParser::parse("From: a@example.test\nSubject: Plain\nDate: Mon, 19 Oct 2026 10:00:00 +0000\n\nBody.\n");

        self::assertSame('Plain', $message->subject);
        self::assertSame("From: a@example.test\nSubject: Plain\nDate: Mon, 19 Oct 2026 10:00:00 +0000", $message->rawHeader());
        self::assertSame("Body.\n", $message->rawBody());
        self::assertStringContainsString('Body.', $message->textBody);
    }

    public function testSubjectFoldedInsideAUtf8Character(): void
    {
        $subject = '회의 일정';
        $word    = static fn (string $bytes): string => '=?UTF-8?B?' . base64_encode($bytes) . '?=';
        // The second syllable starts at byte 3. Its last two bytes are in the next word.
        $folded  = $word(substr($subject, 0, 4)) . "\r\n\t" . $word(substr($subject, 4));
        $message = MessageParser::parse("From: a@example.test\r\nSubject: Re: " . $folded . "\r\n\r\nBody.");

        self::assertSame('Re: ' . $subject, $message->subject);
        self::assertSame($message->subject, $message->headers['Subject']);
    }

    /**
     * Headers keep their parameters, which is what the crypto detector reads,
     * and a repeated header keeps every value.
     */
    public function testTheHeaderBagKeepsParametersAndRepeats(): void
    {
        $message = MessageParser::parse(
            "From: a@example.test\r\nReceived: one\r\nReceived: two\r\n"
            . "Content-Type: multipart/signed; protocol=\"application/pgp-signature\"; boundary=\"S\"\r\n\r\n"
            . "--S\r\nContent-Type: text/plain\r\n\r\nSigned.\r\n--S--\r\n",
        );

        self::assertSame(['one', 'two'], $message->headers['Received']);
        self::assertStringContainsString('protocol="application/pgp-signature"', (string) $message->header('content-type'));
        self::assertTrue($message->isMultipart());
    }

    /**
     * Hebrew as Outlook sends it: both parts, the subject and the sender's name
     * in ISO-8859-8-I, a label mbstring and iconv do not know. The body was
     * stored empty and the name as "éùøàì éùøàìé" (#714). The subject and the
     * name are zbateson's to decode, the bodies CharsetHelper's; asserted
     * together because a user sees them together.
     */
    public function testHebrewMailFromOutlookKeepsItsTextAndItsSenderName(): void
    {
        $message = MessageParser::parse(
            "From: =?iso-8859-8-i?B?6fn44Owg6fn44Ozp?= <sender@example.test>\r\n"
            . "To: reader@example.test\r\n"
            . "Subject: =?iso-8859-8-i?B?+ezl7Q==?=\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/alternative; boundary=\"b\"\r\n\r\n"
            . "--b\r\n"
            . "Content-Type: text/plain; charset=\"iso-8859-8-i\"\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . "=F9=EC=E5=ED, =E6=E4 =EE=EB=FA=E1 =F0=E9=F1=E9=E5=EF.\r\n"
            . "--b\r\n"
            . "Content-Type: text/html; charset=\"iso-8859-8-i\"\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . "<p dir=3D\"rtl\">=F9=EC=E5=ED</p>\r\n"
            . "--b--\r\n",
        );

        self::assertSame('שלום, זה מכתב ניסיון.', trim($message->textBody));
        self::assertStringContainsString('<p dir="rtl">שלום</p>', $message->htmlBody);
        self::assertSame('שלום', $message->subject);
        self::assertSame('ישראל ישראלי', AddressHelper::name($message->from->name ?? ''), 'as MessageSyncer stores from_name');
    }

    /**
     * The Arabic counterpart, in its explicit-direction variant and in base64:
     * the same family of labels through the other transfer encoding.
     */
    public function testArabicMailLabelledIso88596EKeepsItsText(): void
    {
        $message = MessageParser::parse(
            self::ENVELOPE
            . "Content-Type: text/plain; charset=ISO-8859-6-E\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . base64_encode("\xe5\xd1\xcd\xc8\xc7 \xc8\xe3\xe5") . "\r\n",
        );

        self::assertSame('مرحبا بكم', trim($message->textBody));
    }

    /**
     * Older Chinese mail clients (QQ/Tencent, Coremail) sometimes write raw
     * GBK/GB2312 bytes directly into Subject and From without RFC 2047 while
     * declaring `charset="gb2312"` on the body. Without falling back to the
     * body's declared legacy multi-byte charset, zbateson reads them as
     * ISO-8859-1 mojibake.
     */
    public function testRawLegacyChineseHeadersUseTheBodyCharset(): void
    {
        $rawSubject = mb_convert_encoding('好友生日提醒服务', 'GB18030', 'UTF-8');
        $rawName    = mb_convert_encoding('QQ邮箱管理员', 'GB18030', 'UTF-8');
        $rawBody    = mb_convert_encoding('<p>你好</p>', 'GB18030', 'UTF-8');

        $message = MessageParser::parse(
            "From: \"{$rawName}\" <admin@example.test>\r\n"
            . "To: reader@example.test\r\n"
            . "Subject: {$rawSubject}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=\"gb2312\"\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $rawBody . "\r\n",
        );

        self::assertSame('好友生日提醒服务', $message->subject);
        self::assertSame('好友生日提醒服务', $message->headers['Subject']);
        self::assertSame('QQ邮箱管理员', $message->from?->name);
        self::assertSame('<p>你好</p>', trim($message->htmlBody));
    }

    /**
     * Valid raw UTF-8 headers and raw Latin-1 headers on single-byte messages
     * must stay unchanged — the legacy fallback only applies when the body
     * explicitly declares a multi-byte CJK charset and the header bytes are
     * not valid UTF-8.
     */
    public function testRawLatin1AndUtf8HeadersAreLeftAlone(): void
    {
        $latin1Message = MessageParser::parse(
            "From: \"J\xF6rg\" <joerg@example.test>\r\n"
            . "Subject: Gr\xFC\xDFe\r\n"
            . "Content-Type: text/plain; charset=ISO-8859-1\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "Hallo\r\n",
        );

        self::assertSame('Grüße', $latin1Message->subject);
        self::assertSame('Jörg', $latin1Message->from?->name);

        $utf8InGbkMessage = MessageParser::parse(
            "From: \"微信团队\" <team@example.test>\r\n"
            . "Subject: 找回微信密码\r\n"
            . "Content-Type: text/html; charset=\"gb2312\"\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "<p>ok</p>\r\n",
        );

        self::assertSame('找回微信密码', $utf8InGbkMessage->subject);
        self::assertSame('微信团队', $utf8InGbkMessage->from?->name);
    }

    /**
     * RFC 2047 encoded words are left to the normal decoder even when the body
     * declares gb2312.
     */
    public function testEncodedWordHeadersAreNotReinterpretedAsRawBytes(): void
    {
        $message = MessageParser::parse(
            "From: =?UTF-8?B?5b6u5L+h5Zui6Zif?= <team@example.test>\r\n"
            . "Subject: =?UTF-8?B?5rWL6K+V?=\r\n"
            . "Content-Type: text/html; charset=\"gb2312\"\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "<p>ok</p>\r\n",
        );

        self::assertSame('测试', $message->subject);
        self::assertSame('微信团队', AddressHelper::name($message->from->name ?? ''));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function rawCjkNames(): iterable
    {
        yield 'GBK'                    => ['GB18030', 'gbk', '邮箱管理员'];
        // The second bytes of 乗 (GBK), 表 (Shift_JIS) and 許功蓋 (Big5) are
        // 0x5C, a backslash, which a quoted name read before decoding loses.
        yield 'GBK, a 0x5C byte'       => ['GB18030', 'gbk', '张乗明'];
        yield 'Shift_JIS, a 0x5C byte' => ['SJIS-win', 'shift_jis', '山田表示'];
        yield 'Big5, 0x5C bytes'       => ['BIG-5', 'big5', '許功蓋'];
    }

    /**
     * A raw CJK display name, quoted or not, reads whole, and the address
     * beside it stays what it was.
     */
    #[DataProvider('rawCjkNames')]
    public function testRawCjkDisplayNamesSurviveTheAddressParser(string $encoding, string $declared, string $name): void
    {
        $raw = mb_convert_encoding($name, $encoding, 'UTF-8');

        foreach (["\"{$raw}\"", $raw] as $written) {
            $message = MessageParser::parse(
                "From: {$written} <sender@example.test>\r\n"
                . "Subject: x\r\n"
                . "Content-Type: text/plain; charset={$declared}\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . "hi\r\n",
            );

            self::assertSame($name, $message->from?->name, $written);
            self::assertSame('sender@example.test', $message->from->address);
        }
    }

    /**
     * Several raw names in one header each keep their own address.
     */
    public function testSeveralRawGbkRecipientsAreReadApart(): void
    {
        $first  = mb_convert_encoding('张三', 'GB18030', 'UTF-8');
        $second = mb_convert_encoding('李四', 'GB18030', 'UTF-8');

        $message = MessageParser::parse(
            "From: sender@example.test\r\n"
            . "To: \"{$first}\" <zhang@example.test>, {$second} <li@example.test>\r\n"
            . "Subject: x\r\n"
            . "Content-Type: text/plain; charset=gbk\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "hi\r\n",
        );

        self::assertSame(
            [['张三', 'zhang@example.test'], ['李四', 'li@example.test']],
            array_map(static fn ($to): array => [$to->name, $to->address], $message->to),
        );
    }

    /**
     * A raw subject folded onto a second line comes back on one, as the
     * parser's own subjects do.
     */
    public function testAFoldedRawGbkSubjectIsUnfolded(): void
    {
        $first  = mb_convert_encoding('好友生日提醒服务', 'GB18030', 'UTF-8');
        $second = mb_convert_encoding('邮箱管理员', 'GB18030', 'UTF-8');

        $message = MessageParser::parse(
            "From: sender@example.test\r\n"
            . "Subject: {$first}\r\n {$second}\r\n"
            . "Content-Type: text/plain; charset=gbk\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "hi\r\n",
        );

        self::assertSame('好友生日提醒服务 邮箱管理员', $message->subject);
    }

    private function onlyAttachment(string $partHeaders, string $body = 'JVBERi0xLjcNCg=='): ParsedPart
    {
        $message = MessageParser::parse(
            self::ENVELOPE
            . "Content-Type: multipart/mixed; boundary=\"B\"\r\n\r\n"
            . "--B\r\nContent-Type: text/plain; charset=us-ascii\r\n\r\nPlease find it attached.\r\n"
            . "--B\r\n" . $partHeaders . "\r\n" . $body . "\r\n"
            . "--B--\r\n",
        );

        self::assertCount(1, $message->attachments);

        return $message->attachments[0];
    }
}
