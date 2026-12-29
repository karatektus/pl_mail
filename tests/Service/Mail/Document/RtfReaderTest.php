<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\RtfReader;
use App\Service\Mail\Document\UnreadableDocument;
use PHPUnit\Framework\TestCase;

/** An RTF file as its blocks. See SampleDocuments::rtf(). */
final class RtfReaderTest extends TestCase
{
    use ReadsSampleFiles;

    private static function text(Paragraph $paragraph): string
    {
        return implode('', array_map(static fn ($r) => $r->text, $paragraph->runs));
    }

    public function testFormattingCodePagesUnicodeAndTables(): void
    {
        $blocks = (new RtfReader(100))->read($this->file(SampleDocuments::rtf()))->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[0]);
        self::assertSame('Grüße aus München, kursiv und rot.', self::text($blocks[0]));

        $bold = array_values(array_filter($blocks[0]->runs, static fn ($r) => $r->bold));
        self::assertSame('München', $bold[0]->text);
        $red = array_values(array_filter($blocks[0]->runs, static fn ($r): bool => null !== $r->color));
        self::assertSame(['rot', '#c00000'], [$red[0]->text, $red[0]->color]);

        // \u8364 is the euro sign; the "?" after it is the stand-in for old
        // readers, and must not show.
        self::assertInstanceOf(Paragraph::class, $blocks[1]);
        self::assertSame('Euro: €.', self::text($blocks[1]));

        self::assertInstanceOf(Table::class, $blocks[2]);
        self::assertCount(2, $blocks[2]->rows);
        self::assertSame('Anna', self::text($blocks[2]->rows[1][0]->blocks[0]));
        self::assertSame('42', self::text($blocks[2]->rows[1][1]->blocks[0]));

        self::assertInstanceOf(Paragraph::class, $blocks[3]);
        self::assertSame('Ende.', self::text($blocks[3]));
    }

    public function testListTextBecomesTheMarker(): void
    {
        $rtf = '{\rtf1\ansi{\fonttbl{\f0 Arial;}{\f1\fcharset2 Symbol;}}'
            . '{\listtext\pard\plain\f1 \\\'b7\tab}\pard Milk\par'
            . '{\listtext\pard\plain 2.\tab}\pard Bread\par}';

        $blocks = (new RtfReader(100))->read($this->file($rtf))->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[0]);
        self::assertInstanceOf(Paragraph::class, $blocks[1]);
        self::assertSame(['•', 'Milk'], [$blocks[0]->marker, self::text($blocks[0])]);
        self::assertSame(['2.', 'Bread'], [$blocks[1]->marker, self::text($blocks[1])]);
    }

    public function testAPictureIsSkippedWithoutATrace(): void
    {
        $rtf = '{\rtf1\ansi Before{\pict\pngblip 89504e470d0a1a0a}After\par}';

        $blocks = (new RtfReader(100))->read($this->file($rtf))->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[0]);
        self::assertSame('BeforeAfter', self::text($blocks[0]));
    }

    public function testShiftJisByTheFontsCharset(): void
    {
        // 日本 in Shift_JIS is 93 fa 96 7b.
        $rtf = '{\rtf1\ansi\ansicpg1252{\fonttbl{\f0\fcharset128 MS Mincho;}}\f0 \\\'93\\\'fa\\\'96\\\'7b\par}';

        $blocks = (new RtfReader(100))->read($this->file($rtf))->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[0]);
        self::assertSame('日本', self::text($blocks[0]));
    }

    public function testNotRtfIsUnreadable(): void
    {
        $this->expectException(UnreadableDocument::class);

        (new RtfReader(100))->read($this->file('just text'));
    }

    // ── What real writers do (found in files from TextEdit) ─────────────────

    /**
     * Apple writes camel-case control words (`\clwWidth600`) that the
     * specification's lowercase-only grammar would read as a word and text;
     * and a horizontally merged cell as `\clmgf`/`\clmrg` with an empty
     * `\cell` for the merged part.
     */
    public function testAppleTablesReadCleanly(): void
    {
        $rtf = '{\\rtf1\\ansi\\trowd\\clwWidth600\\clftsWidth3 \\cellx2000\\clwWidth600\\clftsWidth3 \\cellx4000'
            . '\\pard\\intbl A\\cell B\\cell\\row'
            . '\\trowd\\clmgf\\cellx2000\\clmrg\\cellx4000\\pard\\intbl Sum\\cell \\cell\\lastrow\\row}';

        $blocks = (new RtfReader(100))->read($this->file($rtf))->blocks;

        self::assertInstanceOf(Table::class, $blocks[0]);
        self::assertSame('A', self::text($blocks[0]->rows[0][0]->blocks[0]));
        self::assertCount(1, $blocks[0]->rows[1]);
        self::assertSame(2, $blocks[0]->rows[1][0]->colspan);
        self::assertSame('Sum', self::text($blocks[0]->rows[1][0]->blocks[0]));
    }

    /**
     * A `\u` inside a skipped destination (Apple's list table has one)
     * left its stand-in count behind, and the first letter of the document's
     * text — the P of its title — was skipped as the stand-in.
     */
    public function testAUnicodeCharacterInASkippedGroupLeavesNoSkipBehind(): void
    {
        $rtf = '{\\rtf1\\ansi{\\*\\listtable{\\leveltext\\uc0\\u8226 ;}}{\\listtable{\\leveltext\\u8226 ;}}\\pard Projektplan\\par}';

        $blocks = (new RtfReader(100))->read($this->file($rtf))->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[0]);
        self::assertSame('Projektplan', self::text($blocks[0]));
    }

    public function testLargeTextIsAHeading(): void
    {
        $blocks = (new RtfReader(100))->read($this->file('{\\rtf1\\ansi\\pard\\fs48 Title\\par\\pard\\plain Body\\par}'))->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[0]);
        self::assertInstanceOf(Paragraph::class, $blocks[1]);
        self::assertSame([1, 0], [$blocks[0]->heading, $blocks[1]->heading]);
    }
}
