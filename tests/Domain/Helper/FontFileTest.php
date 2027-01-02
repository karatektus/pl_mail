<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\FontFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An uploaded font is known by its bytes (#1378): which format it is, and
 * whether it carries its own weights.
 *
 * The second answer decides whether the layout's @font-face declares a range
 * of weights, and getting it wrong is visible on every page: a static font
 * declared for 100 to 900 draws every heading in its regular cut. So the
 * variable case is checked against a real variable font, the Google Sans the
 * app ships, and the WOFF 2 directory's two odd records (a tag spelled out,
 * and glyf with its extra length) are put in front of `fvar` in a directory
 * built here, where misreading either one loses `fvar` behind it.
 */
final class FontFileTest extends TestCase
{
    public function testTheShippedGoogleSansIsAVariableWoff2(): void
    {
        $font = FontFile::inspect((string) file_get_contents(dirname(__DIR__, 3) . '/assets/fonts/google-sans.latin.woff2'));

        self::assertNotNull($font);
        self::assertSame('woff2', $font->format);
        self::assertTrue($font->variable);
    }

    /** A static TrueType file, with no fvar, is static rather than variable. */
    public function testAStaticTrueTypeFontIsNotVariable(): void
    {
        $font = FontFile::inspect(self::sfnt("\x00\x01\x00\x00", ['cmap', 'glyf', 'head', 'name']));

        self::assertNotNull($font);
        self::assertSame('ttf', $font->format);
        self::assertFalse($font->variable);
    }

    public function testAnOpenTypeFontWithFvarIsVariable(): void
    {
        $font = FontFile::inspect(self::sfnt('OTTO', ['CFF2', 'cmap', 'fvar', 'head']));

        self::assertNotNull($font);
        self::assertSame('otf', $font->format);
        self::assertTrue($font->variable);
    }

    public function testAWoffFontIsReadFromItsOwnDirectory(): void
    {
        $font = FontFile::inspect(self::woff(['cmap', 'fvar', 'glyf']));

        self::assertNotNull($font);
        self::assertSame('woff', $font->format);
        self::assertTrue($font->variable);
    }

    /**
     * glyf (index 10) with transform version 0 carries a second length, and
     * an arbitrary tag spells out four bytes; either misread, and the index
     * that follows is read from the wrong byte.
     */
    public function testAWoff2DirectoryIsWalkedPastItsLongerRecords(): void
    {
        $directory = "\x00\x05"            // cmap, origLength 5
            . "\x0A\x81\x00\x20"            // glyf, version 0: origLength 128, transformLength 32
            . "\x3Fzzzz\x04"                // an unknown tag, origLength 4
            . "\x2F\x10";                   // fvar (47), origLength 16

        $font = FontFile::inspect(self::woff2Header(4) . $directory);

        self::assertNotNull($font);
        self::assertTrue($font->variable);
    }

    #[DataProvider('notAFont')]
    public function testWhatIsNotASingleFontIsRefused(string $bytes): void
    {
        self::assertNull(FontFile::inspect($bytes));
    }

    /** @return iterable<string, array{string}> */
    public static function notAFont(): iterable
    {
        yield 'a picture'           => ["\x89PNG\r\n\x1a\n" . str_repeat("\x00", 40)];
        yield 'text named .ttf'     => ['this is not a font at all, only its name is'];
        yield 'a collection'        => ['ttcf' . str_repeat("\x00", 40)];
        yield 'a WOFF 2 collection' => ['wOF2ttcf' . str_repeat("\x00", 60)];
        yield 'no tables'           => [self::sfnt("\x00\x01\x00\x00", [])];
        yield 'no cmap'             => [self::sfnt("\x00\x01\x00\x00", ['glyf', 'head'])];
        yield 'cut short'           => [substr(self::sfnt("\x00\x01\x00\x00", ['cmap', 'head', 'name']), 0, 30)];
        yield 'WOFF 2 cut short'    => [self::woff2Header(3) . "\x00\x05\x0A\x81"];
    }

    public function testEachFormatIsDeclaredByItsCssName(): void
    {
        self::assertSame('woff2', FontFile::cssFormat('woff2'));
        self::assertSame('woff', FontFile::cssFormat('woff'));
        self::assertSame('opentype', FontFile::cssFormat('otf'));
        self::assertSame('truetype', FontFile::cssFormat('ttf'));
    }

    /**
     * An sfnt header and a table record per tag; the tables themselves are
     * not read, so they are not there.
     *
     * @param list<string> $tags
     */
    private static function sfnt(string $version, array $tags): string
    {
        $bytes = $version . pack('nnnn', count($tags), 0, 0, 0);

        foreach ($tags as $tag) {
            $bytes .= $tag . pack('NNN', 0, 0, 0);
        }

        return $bytes;
    }

    /** @param list<string> $tags */
    private static function woff(array $tags): string
    {
        $bytes = 'wOFF' . "\x00\x01\x00\x00" . pack('NnnNnnNNNNN', 0, count($tags), 0, 0, 1, 0, 0, 0, 0, 0, 0);

        foreach ($tags as $tag) {
            $bytes .= $tag . pack('NNNN', 0, 0, 0, 0);
        }

        return $bytes;
    }

    private static function woff2Header(int $tables): string
    {
        // signature, flavor, length, numTables, reserved, totalSfntSize,
        // totalCompressedSize, version, then the metadata and private blocks.
        return 'wOF2' . "\x00\x01\x00\x00" . pack('NnnNNnnNNNNN', 0, $tables, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0);
    }
}
