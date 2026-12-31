<?php

declare(strict_types=1);

namespace App\Domain\Helper;

/**
 * What a font file a user uploads (#1378) turns out to be: its format, and
 * whether it is a variable font, read from its own bytes and not its name.
 *
 * Only as far as the table directory. Drawing the glyphs is the browser's job,
 * and every browser runs a font through its own sanitiser (OTS in Chromium and
 * Firefox) before it draws a single one, which refuses a broken or hostile
 * file far more thoroughly than anything here could. What this decides is the
 * part that is ours: whether the upload is a font at all, which `format()` to
 * name it by in the @font-face, and whether that rule may declare a range of
 * weights.
 *
 * The last one matters for how bold looks. A variable font has its weights
 * inside, and a face declared for 100 to 900 lets the browser pick them. A
 * static file has one weight, and declaring a range for it would tell the
 * browser bold is already there, so headings would come out regular; declared
 * for its one weight, the browser synthesises bold instead, which is what the
 * person who uploaded a regular cut expects.
 *
 * A collection (`ttcf`) is refused: a stylesheet cannot say which of its
 * fonts it means.
 */
final readonly class FontFile
{
    /**
     * WOFF 2's table directory names the common tables by an index into this
     * list instead of spelling their tags (WOFF 2.0, 5.1). Only `cmap` and
     * `fvar` are asked about, but the index is the position, so the list is
     * whole.
     *
     * @var list<string>
     */
    private const array WOFF2_KNOWN_TAGS = [
        'cmap', 'head', 'hhea', 'hmtx', 'maxp', 'name', 'OS/2', 'post', 'cvt ', 'fpgm', 'glyf', 'loca', 'prep',
        'CFF ', 'VORG', 'EBDT', 'EBLC', 'gasp', 'hdmx', 'kern', 'LTSH', 'PCLT', 'VDMX', 'vhea', 'vmtx', 'BASE',
        'GDEF', 'GPOS', 'GSUB', 'EBSC', 'JSTF', 'MATH', 'CBDT', 'CBLC', 'COLR', 'CPAL', 'SVG ', 'sbix', 'acnt',
        'avar', 'bdat', 'bloc', 'bsln', 'cvar', 'fdsc', 'feat', 'fmtx', 'fvar', 'gvar', 'hsty', 'just', 'lcar',
        'mort', 'morx', 'opbd', 'prop', 'trak', 'Zapf', 'Silf', 'Glat', 'Gloc', 'Feat', 'Sill',
    ];

    /** More tables than any real font has; a count past it is not a font. */
    private const int MAX_TABLES = 128;

    /**
     * @param string $format the file's format, as the extension it is stored
     *                       under: woff2, woff, ttf or otf
     */
    private function __construct(
        public string $format,
        public bool   $variable,
    ) {}

    /** What $bytes are, or null when they are not a single font. */
    public static function inspect(string $bytes): ?self
    {
        $tags = match (substr($bytes, 0, 4)) {
            'wOF2'                           => self::woff2Tags($bytes),
            'wOFF'                           => self::tags($bytes, 12, 44, 20),
            "\x00\x01\x00\x00", 'true', 'OTTO' => self::tags($bytes, 4, 12, 16),
            default                          => null,
        };

        // Every font a browser will draw text with maps characters to glyphs;
        // a directory without that table is a file that only looks like one.
        if (null === $tags || false === in_array('cmap', $tags, true)) {
            return null;
        }

        $format = match (substr($bytes, 0, 4)) {
            'wOF2'  => 'woff2',
            'wOFF'  => 'woff',
            'OTTO'  => 'otf',
            default => 'ttf',
        };

        return new self($format, true === in_array('fvar', $tags, true));
    }

    /** The CSS `format()` a file of this format (its extension) is declared with. */
    public static function cssFormat(string $format): string
    {
        return match ($format) {
            'woff2' => 'woff2',
            'woff'  => 'woff',
            'otf'   => 'opentype',
            default => 'truetype',
        };
    }

    /**
     * The tags of a directory of fixed-size records whose tag comes first:
     * the plain sfnt layout and WOFF 1, which differ only in where the count
     * sits, where the records start and how long each is.
     *
     * @return list<string>|null
     */
    private static function tags(string $bytes, int $countAt, int $start, int $record): ?array
    {
        if (strlen($bytes) < $start) {
            return null;
        }

        $count = unpack('n', $bytes, $countAt)[1];

        if (0 === $count || $count > self::MAX_TABLES || strlen($bytes) < $start + $count * $record) {
            return null;
        }

        $tags = [];

        for ($i = 0; $i < $count; $i++) {
            $tags[] = substr($bytes, $start + $i * $record, 4);
        }

        return $tags;
    }

    /**
     * WOFF 2's directory, whose records are not a fixed size: a flags byte
     * naming a known tag (or saying four bytes of tag follow), then lengths in
     * a variable-length encoding, one or two of them depending on the table
     * and its transform (WOFF 2.0, 5.2).
     *
     * @return list<string>|null
     */
    private static function woff2Tags(string $bytes): ?array
    {
        // The header is 48 bytes; a collection's directory is laid out
        // differently and is refused above anyway.
        if (strlen($bytes) < 48 || 'ttcf' === substr($bytes, 4, 4)) {
            return null;
        }

        $count = unpack('n', $bytes, 12)[1];

        if (0 === $count || $count > self::MAX_TABLES) {
            return null;
        }

        $at   = 48;
        $tags = [];

        for ($i = 0; $i < $count; $i++) {
            if ($at >= strlen($bytes)) {
                return null;
            }

            $flags = ord($bytes[$at++]);
            $index = $flags & 0x3F;

            if (0x3F === $index) {
                $tag = substr($bytes, $at, 4);
                $at += 4;
            } else {
                // 0 to 62, and the list has 63: every index names a tag.
                $tag = self::WOFF2_KNOWN_TAGS[$index];
            }

            if (4 !== strlen($tag)) {
                return null;
            }

            $at = self::skipBase128($bytes, $at);

            // glyf and loca carry a transformLength unless their transform is
            // the null one (version 3); every other table only when it is not.
            $version = ($flags >> 6) & 0x03;
            $glyph   = 'glyf' === $tag || 'loca' === $tag;

            if (null !== $at && ((true === $glyph && 3 !== $version) || (false === $glyph && 0 !== $version))) {
                $at = self::skipBase128($bytes, $at);
            }

            if (null === $at) {
                return null;
            }

            $tags[] = $tag;
        }

        return $tags;
    }

    /** Past one UIntBase128 starting at $at, or null for a malformed one. */
    private static function skipBase128(string $bytes, int $at): ?int
    {
        // At most five bytes, each with its high bit set but the last's.
        for ($i = 0; $i < 5; $i++) {
            if ($at >= strlen($bytes)) {
                return null;
            }

            if (0 === (ord($bytes[$at++]) & 0x80)) {
                return $at;
            }
        }

        return null;
    }
}
