<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\MimeHeaderHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MimeHeaderHelperTest extends TestCase
{
    public function testRecoverOnlyAProvenSplitAcrossUtf8Words(): void
    {
        // A euro sign split over Q and B words. Raw text around the run stays put.
        $raw = 'Re: =?utf8?Q?=E2?= =?UTF-8?B?gqw=?= (2)';
        self::assertSame('Re: € (2)', MimeHeaderHelper::recoverSplitUtf8($raw));
        self::assertSame('Re: € (2)', MimeHeaderHelper::decode($raw));

        self::assertNull(MimeHeaderHelper::recoverSplitUtf8('=?UTF-8?Q?one?= =?UTF-8?Q?_two?='));
        self::assertNull(MimeHeaderHelper::recoverSplitUtf8('=?UTF-8?Q?=E2?= =?UTF-8?Q?=82?='));
        self::assertNull(MimeHeaderHelper::recoverSplitUtf8('=?UTF-8?Q?=E2?= =?ISO-8859-1?Q?=82=AC?='));
        self::assertNull(MimeHeaderHelper::recoverSplitUtf8('=?UTF-8?Q?=E2?= =?UTF-8?B?!!?='));
        self::assertNull(MimeHeaderHelper::recoverSplitUtf8('=?UTF-8?Q?=E2?= / =?UTF-8?Q?=82=AC?='));
    }

    #[DataProvider('continuationCases')]
    public function testJoinContinuations(string $raw, string $expected): void
    {
        self::assertSame($expected, MimeHeaderHelper::joinContinuations($raw));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function continuationCases(): iterable
    {
        yield 'a plain name is left alone' => ['Rechnung.pdf', 'Rechnung.pdf'];
        yield 'a semicolon alone is no continuation' => ['Notes; draft 2.pdf', 'Notes; draft 2.pdf'];

        // #674, the shape Gmail hands over: the first piece's value, then the
        // rest of the header, ending inside the last piece's quotes.
        yield 'as Gmail leaves it' => [
            "Regulamin \";\n    filename*1=\" swiadczony\";\n    filename*2=\" przez.pdf",
            'Regulamin  swiadczony przez.pdf',
        ];

        yield 'with the closing quote' => ['A";filename*1="B";filename*2="C.pdf"', 'ABC.pdf'];
        yield 'in the order the numbers give' => ['A"; filename*2="C.pdf"; filename*1="B', 'ABC.pdf'];

        yield 'percent-encoded pieces in the charset the first names' => [
            "UTF-8''%C3%9Cbersicht%20; filename*1*=der%20Geb%C3%BChren.pdf",
            'Übersicht der Gebühren.pdf',
        ];

        yield 'latin-1 pieces converted' => [
            "ISO-8859-1''Gr%FC%DFe; filename*1*=.txt",
            'Grüße.txt',
        ];

        yield 'apostrophes in a plain quoted name are not a charset' => [
            "Paul's 'notes'\"; filename*1=\".pdf",
            "Paul's 'notes'.pdf",
        ];
    }

    #[DataProvider('headerCases')]
    public function testDecode(string $raw, string $expected): void
    {
        self::assertSame($expected, MimeHeaderHelper::decode($raw));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function headerCases(): iterable
    {
        yield 'plain ascii'  => ['Project update', 'Project update'];
        yield 'empty'        => ['', ''];

        // The regression: servers send raw UTF-8 headers, and webklex decodes
        // encoded words before we see them. iconv_mime_decode() over a whole
        // header deletes every 8-bit byte, so these arrived as "Gre ber hren"
        // and "Jrg Mller" — every umlaut gone from every synced subject.
        yield 'raw utf-8 subject' => ['Grüße über Ähren', 'Grüße über Ähren'];
        yield 'raw utf-8 name'    => ['Jörg Müller', 'Jörg Müller'];

        yield 'quoted-printable' => ['=?UTF-8?Q?Gr=C3=BC=C3=9Fe?=', 'Grüße'];
        yield 'base64'           => ['=?UTF-8?B?R3LDvMOfZQ==?=', 'Grüße'];
        yield 'iso-8859-1'       => ['=?ISO-8859-1?Q?J=F6rg?=', 'Jörg'];

        // A Hebrew sender's name from Outlook. mbstring does not know
        // ISO-8859-8-I, and the name was read as cp1252: "éùøàì éùøàìé" (#714).
        yield 'hebrew, iso-8859-8-i' => ['=?iso-8859-8-i?B?6fn44Owg6fn44Ozp?=', 'ישראל ישראלי'];

        // Adjacent encoded words: the whitespace between them is a separator
        // (RFC 2047 §6.2), so decoding them as one run is what joins the word.
        yield 'split word' => ['=?UTF-8?Q?Gr=C3=BC?= =?UTF-8?Q?=C3=9Fe?=', 'Grüße'];

        // Mislabelled: the word says latin-1 and carries UTF-8, which is what
        // a client that composes in UTF-8 and stamps ISO-8859-1 on everything
        // sends. Believing the label makes this "GrÃ¼ÃŸe"; the bytes are valid
        // UTF-8 with multi-byte sequences, so latin-1 is not what they are.
        yield 'mislabelled word, qp'     => ['=?ISO-8859-1?Q?Gr=C3=BC=C3=9Fe?=', 'Grüße'];
        yield 'mislabelled word, base64' => ['=?ISO-8859-1?B?R3LDvMOfZQ==?=', 'Grüße'];

        // Real headers mix the two shapes; the raw half has to survive.
        yield 'mixed' => ['=?UTF-8?Q?Gr=C3=BC=C3=9Fe?= von Jörg', 'Grüße von Jörg'];

        yield 'ascii around encoded word' => ['Re: =?UTF-8?Q?Gr=C3=BC=C3=9Fe?= (2)', 'Re: Grüße (2)'];

        // Not an encoded word — must not be mangled or decoded.
        yield 'question marks' => ['What? =? Really?', 'What? =? Really?'];

        // The second regression: a header that never did RFC 2047 at all.
        // Older German mail systems and mailing list software send raw 8-bit
        // bytes with no charset stated anywhere, webklex passes them through,
        // and this helper used to as well — so invalid UTF-8 reached
        // $subject and Postgres rejected the INSERT. The message did not
        // arrive mangled, it did not arrive.
        yield 'raw latin-1 subject' => ["Gr\xfc\xdfe von J\xf6rg", 'Grüße von Jörg'];
        yield 'raw latin-1 name'    => ["J\xf6rg M\xfcller", 'Jörg Müller'];

        // Read as cp1252 rather than as true latin-1, because the bytes in
        // 0x80–0x9F are Windows punctuation in practice and control characters
        // only on paper.
        yield 'raw cp1252 punctuation' => ["Ihr \x93Angebot\x94 \x96 heute", 'Ihr “Angebot” – heute'];

        // Both shapes in one header, which is what pins the order of the two
        // steps. The guard runs first, over a string whose encoded word is
        // still ASCII and therefore untouchable; run last it would find the
        // decoded "Jörg" already valid UTF-8 beside a raw 0xFC and re-read the
        // lot as cp1252, mangling the half that was right.
        yield 'encoded word beside raw 8-bit' => [
            "=?ISO-8859-1?Q?J=F6rg?= schickt Gr\xfc\xdfe",
            'Jörg schickt Grüße',
        ];
    }

    /**
     * Headers that decode to something unhelpful, but must never decode to
     * something Postgres refuses. The value is not asserted — only that it can
     * be stored, which is the property the whole guard exists for.
     */
    #[DataProvider('hostileHeaders')]
    public function testHostileHeadersAreStillValidUtf8(string $raw): void
    {
        self::assertTrue(mb_check_encoding(MimeHeaderHelper::decode($raw), 'UTF-8'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileHeaders(): iterable
    {
        yield 'unknown charset'    => ['=?X-NOT-A-CHARSET?Q?Gr=FC=DFe?='];
        yield 'mislabelled utf-8'  => ['=?UTF-8?B?R3L832U=?='];
        yield 'truncated utf-8'    => ['=?UTF-8?B?R3LD?='];
        yield 'lone opener'        => ["=? Gr\xfc\xdfe"];
        yield 'koi8-r'             => ['=?KOI8-R?Q?=F0=D2=C9=D7=C5=D4?='];
        yield 'raw bytes only'     => ["\x80\x81\x8d\x90\x9d\xfc"];
    }
}
