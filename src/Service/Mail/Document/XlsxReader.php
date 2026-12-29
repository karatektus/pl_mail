<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Sheet;
use App\Domain\DTO\Mail\Document\SheetCell;
use App\Domain\DTO\Mail\Document\Workbook;
use DOMElement;
use XMLReader;

/**
 * An Excel workbook (.xlsx) read one sheet at a time.
 *
 * WHAT IT SHOWS
 * ─────────────
 * Every visible sheet's name, and the asked-for sheet's cells as Excel
 * displayed them: numbers through their format codes (ExcelNumberFormat),
 * shared and inline strings, booleans, error values, and the cached result
 * of a formula — never the formula, which is what Excel shows in the grid
 * too, and the only thing a reader without a calculation engine can show
 * honestly. Bold, italic, font colour, fill and horizontal alignment come
 * from the cell's style; merged cells span; hidden rows, columns and sheets
 * stay hidden.
 *
 * WHAT IT LEAVES OUT
 * ──────────────────
 * Charts, pictures, comments, conditional formatting and borders. Fonts and
 * sizes, for the reason DocxReader gives.
 *
 * SIZE
 * ────
 * The sheet XML is streamed (XMLReader), a row at a time, and reading stops
 * after $maxRows rows or past $maxColumns columns; the viewer then says it
 * shows the start of the sheet. The shared-string table is read whole —
 * cells refer into it by index from anywhere — under Package's part limit.
 */
final class XlsxReader
{
    private const string MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const string R    = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const string A    = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    /** The officeDocument relationship, transitional and strict. */
    private const array MAIN_DOCUMENT = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument',
        'http://purl.oclc.org/ooxml/officeDocument/relationships/officeDocument',
    ];

    /** Excel's legacy indexed palette, 8–63. */
    private const array INDEXED = [
        8 => '000000', 'ffffff', 'ff0000', '00ff00', '0000ff', 'ffff00', 'ff00ff', '00ffff',
        '800000', '008000', '000080', '808000', '800080', '008080', 'c0c0c0', '808080',
        '9999ff', '993366', 'ffffcc', 'ccffff', '660066', 'ff8080', '0066cc', 'ccccff',
        '000080', 'ff00ff', 'ffff00', '00ffff', '800080', '800000', '008080', '0000ff',
        '00ccff', 'ccffff', 'ccffcc', 'ffff99', '99ccff', 'ff99cc', 'cc99ff', 'ffcc99',
        '3366ff', '33cccc', '99cc00', 'ffcc00', 'ff9900', 'ff6600', '666699', '969696',
        '003366', '339966', '003300', '333300', '993300', '993366', '333399', '333333',
    ];

    /** The theme's colour slots, in the order a `theme="n"` counts them. */
    private const array THEME_SLOTS = ['lt1', 'dk1', 'lt2', 'dk2', 'accent1', 'accent2', 'accent3', 'accent4', 'accent5', 'accent6', 'hlink', 'folHlink'];

    /** @var list<string> */
    private array $strings = [];

    /** @var list<array{format: ?string, formatId: int, bold: bool, italic: bool, color: ?string, fill: ?string, align: ?string}> */
    private array $xfs = [];

    /** @var list<string> theme colours by THEME_SLOTS index */
    private array $theme = [];

    public function __construct(
        private readonly int $maxRows,
        private readonly int $maxColumns,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path, int $sheetIndex, string $locale): Workbook
    {
        $package  = Package::open($path);
        $workbook = $this->workbookPart($package);
        $rels     = $package->relationships($workbook);
        $xml      = $package->xml($workbook);

        $date1904 = false;

        foreach ($xml->getElementsByTagNameNS(self::MAIN, 'workbookPr') as $pr) {
            $date1904 = in_array($pr->getAttribute('date1904'), ['1', 'true'], true);
        }

        $sheets = [];

        foreach ($xml->getElementsByTagNameNS(self::MAIN, 'sheet') as $sheet) {
            $target = $rels[$sheet->getAttributeNS(self::R, 'id')]['target'] ?? null;

            if (null === $target || true === in_array($sheet->getAttribute('state'), ['hidden', 'veryHidden'], true)) {
                continue;
            }

            $sheets[] = ['name' => $sheet->getAttribute('name'), 'target' => $target];
        }

        if ([] === $sheets) {
            throw new UnreadableDocument('A workbook without a visible sheet.');
        }

        foreach ($rels as $relationship) {
            $type = basename($relationship['type']);

            match ($type) {
                'sharedStrings' => $this->readStrings($package, $relationship['target']),
                'theme'         => $this->readTheme($package->optionalXml($relationship['target'])),
                default         => null,
            };
        }

        foreach ($rels as $relationship) {
            if ('styles' === basename($relationship['type'])) {
                $this->readStyles($package->optionalXml($relationship['target']));
            }
        }

        $current = max(0, min($sheetIndex, count($sheets) - 1));
        $format  = new ExcelNumberFormat($locale, $date1904);

        return new Workbook(
            array_column($sheets, 'name'),
            $current,
            $this->sheet($package, $sheets[$current]['name'], $sheets[$current]['target'], $format),
        );
    }

    private function workbookPart(Package $package): string
    {
        $rels = $package->optionalXml('_rels/.rels');

        if (null !== $rels) {
            foreach ($rels->getElementsByTagName('Relationship') as $relationship) {
                if (true === in_array($relationship->getAttribute('Type'), self::MAIN_DOCUMENT, true)) {
                    return Package::resolve('', $relationship->getAttribute('Target'));
                }
            }
        }

        if (true === $package->has('xl/workbook.xml')) {
            return 'xl/workbook.xml';
        }

        throw new UnreadableDocument('No workbook part.');
    }

    // ── Shared parts ────────────────────────────────────────────────────────

    private function readStrings(Package $package, string $part): bool
    {
        if (false === $package->has($part)) {
            return false;
        }

        $reader = $package->stream($part);

        // next() already stands on the following node; reading again
        // would skip it, and with it every other row or string.
        $moved = false;

        while (true === $moved || true === @$reader->read()) {
            $moved = false;

            if (XMLReader::ELEMENT === $reader->nodeType && 'si' === $reader->localName) {
                $node = $reader->expand();
                $this->strings[] = $node instanceof DOMElement ? $this->stringItem($node) : '';
                $moved = $reader->next();
            }
        }

        $reader->close();

        return true;
    }

    /** A string item's text, without its phonetic (furigana) runs. */
    private function stringItem(DOMElement $item): string
    {
        $text = '';

        foreach ($item->getElementsByTagNameNS(self::MAIN, 't') as $t) {
            if ('rPh' !== $t->parentNode?->localName) {
                $text .= $t->textContent;
            }
        }

        return self::unescape($text);
    }

    private function readTheme(?\DOMDocument $xml): bool
    {
        if (null === $xml) {
            return false;
        }

        $scheme = $xml->getElementsByTagNameNS(self::A, 'clrScheme')->item(0);

        if (null === $scheme) {
            return false;
        }

        foreach (self::THEME_SLOTS as $index => $slot) {
            $element = $scheme->getElementsByTagNameNS(self::A, $slot)->item(0);
            $color   = null;

            foreach ($element->childNodes ?? [] as $child) {
                if ($child instanceof DOMElement) {
                    $color = 'sysClr' === $child->localName ? $child->getAttribute('lastClr') : $child->getAttribute('val');

                    break;
                }
            }

            $this->theme[$index] = strtolower((string) $color);
        }

        return true;
    }

    private function readStyles(?\DOMDocument $xml): void
    {
        if (null === $xml) {
            return;
        }

        $formats = [];

        foreach ($xml->getElementsByTagNameNS(self::MAIN, 'numFmt') as $numFmt) {
            $formats[(int) $numFmt->getAttribute('numFmtId')] = $numFmt->getAttribute('formatCode');
        }

        $fonts = [];
        $fontList = $xml->getElementsByTagNameNS(self::MAIN, 'fonts')->item(0);

        foreach ($this->children($fontList, 'font') as $font) {
            $fonts[] = [
                'bold'   => $this->flag($font, 'b'),
                'italic' => $this->flag($font, 'i'),
                'color'  => $this->color($this->children($font, 'color')[0] ?? null),
            ];
        }

        $fills = [];
        $fillList = $xml->getElementsByTagNameNS(self::MAIN, 'fills')->item(0);

        foreach ($this->children($fillList, 'fill') as $fill) {
            $pattern = $this->children($fill, 'patternFill')[0] ?? null;
            $fills[] = null !== $pattern && 'solid' === $pattern->getAttribute('patternType')
                ? $this->color($this->children($pattern, 'fgColor')[0] ?? null)
                : null;
        }

        $xfList = $xml->getElementsByTagNameNS(self::MAIN, 'cellXfs')->item(0);

        foreach ($this->children($xfList, 'xf') as $xf) {
            $formatId  = (int) $xf->getAttribute('numFmtId');
            $font      = $fonts[(int) $xf->getAttribute('fontId')] ?? ['bold' => false, 'italic' => false, 'color' => null];
            $alignment = $this->children($xf, 'alignment')[0] ?? null;

            $this->xfs[] = [
                'format'   => $formats[$formatId] ?? ExcelNumberFormat::builtIn($formatId),
                'formatId' => $formatId,
                'bold'     => $font['bold'],
                'italic'   => $font['italic'],
                'color'    => $font['color'],
                'fill'     => $fills[(int) $xf->getAttribute('fillId')] ?? null,
                'align'    => match ($alignment?->getAttribute('horizontal')) {
                    'center', 'centerContinuous' => 'center',
                    'right'                      => 'right',
                    'left'                       => 'left',
                    default                      => null,
                },
            ];
        }
    }

    /**
     * A colour element as `rrggbb`: an `rgb`, an index into the legacy
     * palette, or a theme slot lightened or darkened by its `tint`. Black
     * and white from the theme slots that mean "text" and "background" are
     * dropped, so a sheet with no colours of its own takes the page's.
     */
    private function color(?DOMElement $element): ?string
    {
        if (null === $element || 'auto' === $element->getAttribute('auto') || '1' === $element->getAttribute('auto')) {
            return null;
        }

        $rgb = $element->getAttribute('rgb');

        if ('' !== $rgb) {
            return substr(strtolower($rgb), -6);
        }

        if ($element->hasAttribute('indexed')) {
            return self::INDEXED[(int) $element->getAttribute('indexed')] ?? null;
        }

        if ($element->hasAttribute('theme')) {
            $slot = (int) $element->getAttribute('theme');
            $base = $this->theme[$slot] ?? null;

            if (null === $base || 6 !== strlen($base) || ($slot <= 1 && '' === $element->getAttribute('tint'))) {
                return null;
            }

            return self::tint($base, (float) $element->getAttribute('tint'));
        }

        return null;
    }

    /** Excel's tint: towards white for a positive value, towards black for a negative one, in HSL lightness. */
    private static function tint(string $rgb, float $tint): string
    {
        if (0.0 === $tint) {
            return $rgb;
        }

        [$r, $g, $b] = array_map(static fn (string $h): float => hexdec($h) / 255, str_split($rgb, 2));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l   = ($max + $min) / 2;
        $d   = $max - $min;
        $s   = 0.0 === $d ? 0.0 : $d / (1 - abs(2 * $l - 1));
        $h   = match (true) {
            0.0 === $d => 0.0,
            $max === $r => fmod(($g - $b) / $d, 6),
            $max === $g => ($b - $r) / $d + 2,
            default     => ($r - $g) / $d + 4,
        } * 60;

        $l = $tint < 0 ? $l * (1 + $tint) : $l * (1 - $tint) + $tint;

        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (true) {
            $h < 60  => [$c, $x, 0],
            $h < 120 => [$x, $c, 0],
            $h < 180 => [0, $c, $x],
            $h < 240 => [0, $x, $c],
            $h < 300 => [$x, 0, $c],
            default  => [$c, 0, $x],
        };

        return sprintf('%02x%02x%02x', (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }

    // ── The sheet ───────────────────────────────────────────────────────────

    private function sheet(Package $package, string $name, string $part, ExcelNumberFormat $format): Sheet
    {
        $reader    = $package->stream($part);
        /** @var array<int, array<int, SheetCell>> $rows */
        $rows      = [];
        /** @var array<int, array{width: ?float, hidden: bool}> $columns */
        $columns   = [];
        $merges    = [];
        $first     = null;
        $truncated = false;
        $nextRow   = 1;

        // next() already stands on the following node; reading again
        // would skip it, and with it every other row or string.
        $moved = false;

        while (true === $moved || true === @$reader->read()) {
            $moved = false;

            if (XMLReader::ELEMENT !== $reader->nodeType) {
                continue;
            }

            switch ($reader->localName) {
                case 'col':
                    $min = max(1, (int) $reader->getAttribute('min'));
                    $max = min($this->maxColumns, (int) $reader->getAttribute('max'));

                    for ($c = $min; $c <= $max; ++$c) {
                        $columns[$c - 1] = [
                            'width'  => is_numeric($reader->getAttribute('width')) ? (float) $reader->getAttribute('width') : null,
                            'hidden' => '1' === $reader->getAttribute('hidden') || 'true' === $reader->getAttribute('hidden'),
                        ];
                    }

                    break;

                case 'row':
                    $number  = is_numeric($reader->getAttribute('r')) ? (int) $reader->getAttribute('r') : $nextRow;
                    $nextRow = $number + 1;
                    $hidden  = '1' === $reader->getAttribute('hidden') || 'true' === $reader->getAttribute('hidden');

                    if (true === $hidden || (null !== $first && $number - $first >= $this->maxRows)) {
                        $truncated = $truncated || false === $hidden;
                        $moved = $reader->next();

                        break;
                    }

                    $node = $reader->expand();
                    $row  = $node instanceof DOMElement ? $this->row($node, $format, $truncated) : [];

                    if ([] !== $row) {
                        $rows[$number] = $row;
                        $first ??= $number;
                    }

                    $moved = $reader->next();

                    break;

                case 'mergeCell':
                    $merges[] = (string) $reader->getAttribute('ref');

                    break;
            }
        }

        $reader->close();

        $hiddenColumns = array_keys(array_filter($columns, static fn (array $c): bool => $c['hidden']));
        $rows          = $this->merge($rows, $merges, $hiddenColumns);
        $width         = 0;

        foreach ($rows as $row) {
            $width = max($width, (int) max(array_keys($row)) + 1);
        }

        $drawn = [];

        for ($c = 0; $c < $width; ++$c) {
            if (false === ($columns[$c]['hidden'] ?? false)) {
                $drawn[$c] = $columns[$c]['width'] ?? null;
            }
        }

        ksort($rows);

        return new Sheet($name, $rows, $drawn, $truncated);
    }

    /** @return array<int, SheetCell> */
    private function row(DOMElement $row, ExcelNumberFormat $format, bool &$truncated): array
    {
        $cells   = [];
        $next    = 0;
        $hasText = false;

        foreach ($row->childNodes as $c) {
            if (false === $c instanceof DOMElement || 'c' !== $c->localName) {
                continue;
            }

            $column = '' !== $c->getAttribute('r') ? self::columnIndex($c->getAttribute('r')) : $next;
            $next   = $column + 1;

            if ($column >= $this->maxColumns) {
                $truncated = true;

                continue;
            }

            $style = $this->xfs[(int) $c->getAttribute('s')] ?? null;
            [$text, $numeric] = $this->value($c, $style, $format);

            if ('' === $text && null === ($style['fill'] ?? null)) {
                continue;
            }

            $hasText = $hasText || '' !== $text;

            $cells[$column] = new SheetCell(
                $text,
                $numeric,
                $style['bold'] ?? false,
                $style['italic'] ?? false,
                $style['color'] ?? null,
                $style['fill'] ?? null,
                $style['align'] ?? null,
            );
        }

        // A row of coloured but empty cells is formatting someone applied to
        // a whole range, not content.
        return true === $hasText ? $cells : [];
    }

    /**
     * @param array{format: ?string, formatId: int}|null $style
     *
     * @return array{string, bool} the text shown, and whether it is a number
     */
    private function value(DOMElement $c, ?array $style, ExcelNumberFormat $format): array
    {
        $type = $c->getAttribute('t');
        $v    = null;

        foreach ($c->childNodes as $child) {
            if ($child instanceof DOMElement && 'v' === $child->localName) {
                $v = $child->textContent;
            }

            if ($child instanceof DOMElement && 'is' === $child->localName) {
                return [$this->stringItem($child), false];
            }
        }

        if (null === $v) {
            return ['', false];
        }

        return match ($type) {
            's'         => [$this->strings[(int) $v] ?? '', false],
            'str', 'e'  => [self::unescape($v), false],
            'b'         => ['1' === $v ? 'TRUE' : 'FALSE', false],
            'd'         => [$v, true],
            default     => is_numeric($v)
                ? [$this->number((float) $v, $style, $format), true]
                : [$v, false],
        };
    }

    /** @param array{format: ?string, formatId: int}|null $style */
    private function number(float $value, ?array $style, ExcelNumberFormat $format): string
    {
        if (null === $style) {
            return $format->general($value);
        }

        $id = $style['formatId'];

        // 14 and 22 are the locale's date, unless the file spelled them out.
        if ((14 === $id || 22 === $id) && null === $style['format']) {
            return $format->format($value, null, $id);
        }

        return $format->format($value, $style['format']);
    }

    /**
     * Merged ranges as spans: the top-left cell grows, the rest become
     * covered cells nobody draws. Rows inside a range that held nothing are
     * added (empty), so the span has rows to cover; a hidden column inside
     * it does not count towards its width.
     *
     * @param array<int, array<int, SheetCell>> $rows
     * @param list<string>                      $merges
     * @param list<int>                         $hiddenColumns
     *
     * @return array<int, array<int, SheetCell>>
     */
    private function merge(array $rows, array $merges, array $hiddenColumns): array
    {
        foreach ($merges as $ref) {
            if (1 !== preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', $ref, $m)) {
                continue;
            }

            $top    = (int) $m[2];
            $bottom = min((int) $m[4], $top + 200);
            $left   = self::columnIndex($m[1]);
            $right  = min(self::columnIndex($m[3]), $this->maxColumns - 1);

            if (false === isset($rows[$top]) || ($left === $right && $top === $bottom)) {
                continue;
            }

            $colspan = 0;

            for ($c = $left; $c <= $right; ++$c) {
                $colspan += true === in_array($c, $hiddenColumns, true) ? 0 : 1;
            }

            $origin = $rows[$top][$left] ?? new SheetCell('');

            for ($r = $top; $r <= $bottom; ++$r) {
                $rows[$r] ??= [];

                for ($c = $left; $c <= $right; ++$c) {
                    $rows[$r][$c] = SheetCell::covered();
                }
            }

            $rows[$top][$left] = $origin->withSpan(max(1, $colspan), $bottom - $top + 1);
        }

        return $rows;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** "C7" → 2. */
    private static function columnIndex(string $reference): int
    {
        $index = 0;

        foreach (str_split(strtoupper((string) preg_replace('/[^A-Za-z]/', '', $reference))) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    /** `_x000D_` and friends: how OOXML writes characters XML cannot hold. */
    private static function unescape(string $text): string
    {
        return (string) preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', static fn (array $m): string => (string) mb_chr((int) hexdec($m[1])), $text);
    }

    private function flag(DOMElement $parent, string $name): bool
    {
        $element = $this->children($parent, $name)[0] ?? null;

        return null !== $element && false === in_array($element->getAttribute('val'), ['0', 'false'], true);
    }

    /** @return list<DOMElement> */
    private function children(?\DOMNode $parent, string $name): array
    {
        $found = [];

        foreach ($parent->childNodes ?? [] as $child) {
            if ($child instanceof DOMElement && $name === $child->localName) {
                $found[] = $child;
            }
        }

        return $found;
    }
}
