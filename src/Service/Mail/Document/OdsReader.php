<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Sheet;
use App\Domain\DTO\Mail\Document\SheetCell;
use App\Domain\DTO\Mail\Document\Workbook;
use DOMElement;
use DOMNode;
use DOMText;
use XMLReader;

/**
 * An OpenDocument spreadsheet (.ods) read one sheet at a time — XlsxReader's
 * sibling, showing and leaving out the same things.
 *
 * Simpler in one way: ODF stores the text each cell displayed beside its
 * value, so there is no format code to apply and the cell reads exactly as
 * LibreOffice drew it. Harder in another: rows and cells compress by
 * repetition (`number-rows-repeated="1048000"` is how an empty sheet ends),
 * so repeats are expanded only while they hold something, and only up to the
 * row and column budget. Merged areas arrive already marked — the origin
 * cell carries its span, and the cells under it are `covered-table-cell`.
 */
final class OdsReader
{
    private const string OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
    private const string TEXT   = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
    private const string TABLE  = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    private const string STYLE  = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';

    /** Value types drawn as numbers: right-aligned unless the style says otherwise. */
    private const array NUMERIC = ['float', 'percentage', 'currency', 'date', 'time'];

    /** One centimetre in Excel-style character widths, for column widths given in cm. */
    private const float CHARS_PER_CM = 5.4;

    /** @var array<string, array<string, string>> style name → properties */
    private array $styles = [];

    /** @var array<string, string> style name → parent */
    private array $parents = [];

    public function __construct(
        private readonly int $maxRows,
        private readonly int $maxColumns,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path, int $sheetIndex): Workbook
    {
        $package = Package::open($path);
        $this->readStyles($package->optionalXml('styles.xml'));

        $reader  = $package->stream('content.xml');
        $names   = [];
        $sheet   = null;

        // next() already stands on the following node; reading again
        // would skip it, and with it every other row or string.
        $moved = false;

        while (true === $moved || true === @$reader->read()) {
            $moved = false;

            if (XMLReader::ELEMENT !== $reader->nodeType) {
                continue;
            }

            if (self::OFFICE === $reader->namespaceURI && 'automatic-styles' === $reader->localName) {
                $node = $reader->expand();

                if (false !== $node) {
                    $this->readStyleElements($node);
                }

                $moved = $reader->next();

                continue;
            }

            if (self::TABLE !== $reader->namespaceURI || 'table' !== $reader->localName) {
                continue;
            }

            $style = (string) $reader->getAttributeNs('style-name', self::TABLE);

            if ('false' === $this->prop($style, 'display')) {
                $moved = $reader->next();

                continue;
            }

            $name    = (string) $reader->getAttributeNs('name', self::TABLE);
            $names[] = $name;

            // Only the asked-for sheet is read; the rest give their names.
            // A request past the end gets the last sheet, read on a second
            // pass below once it is known which that is.
            if (count($names) - 1 === $sheetIndex) {
                $sheet = $this->sheet($reader, $name);
            } else {
                $moved = $reader->next();
            }
        }

        $reader->close();

        if ([] === $names) {
            throw new UnreadableDocument('A spreadsheet without a visible sheet.');
        }

        $current = max(0, min($sheetIndex, count($names) - 1));

        if (null === $sheet) {
            return $this->read($path, $current);
        }

        return new Workbook($names, $current, $sheet);
    }

    // ── Styles ──────────────────────────────────────────────────────────────

    private function readStyles(?\DOMDocument $xml): void
    {
        if (null !== $xml && null !== $xml->documentElement) {
            $this->readStyleElements($xml->documentElement);
        }
    }

    private function readStyleElements(DOMNode $root): void
    {
        if (false === $root instanceof DOMElement) {
            return;
        }

        foreach ($root->getElementsByTagNameNS(self::STYLE, 'style') as $style) {
            $name  = $style->getAttributeNS(self::STYLE, 'name');
            $props = [];

            foreach ($style->childNodes as $group) {
                foreach ($group instanceof DOMElement ? ($group->attributes ?? []) : [] as $attribute) {
                    $props[$attribute->localName] = $attribute->value;
                }
            }

            $this->styles[$name] = $props;

            $parent = $style->getAttributeNS(self::STYLE, 'parent-style-name');

            if ('' !== $parent) {
                $this->parents[$name] = $parent;
            }
        }
    }

    private function prop(?string $style, string $name): ?string
    {
        for ($depth = 0; null !== $style && '' !== $style && $depth < 10; ++$depth) {
            if (true === isset($this->styles[$style][$name])) {
                return $this->styles[$style][$name];
            }

            $style = $this->parents[$style] ?? null;
        }

        return null;
    }

    // ── The sheet ───────────────────────────────────────────────────────────

    /** Reads the table the reader stands on, leaving it at the table's end. */
    private function sheet(XMLReader $reader, string $name): Sheet
    {
        if (true === $reader->isEmptyElement) {
            return new Sheet($name, [], []);
        }

        $depth     = $reader->depth;
        $rows      = [];
        /** @var array<int, array{width: ?float, hidden: bool, style: string}> $columns */
        $columns   = [];
        $column    = 0;
        $rowNumber = 1;
        $first     = null;
        $truncated = false;

        // next() already stands on the following node; reading again
        // would skip it, and with it every other row or string.
        $moved = false;

        while ((true === $moved || true === @$reader->read()) && $reader->depth > $depth) {
            $moved = false;

            if (XMLReader::ELEMENT !== $reader->nodeType || self::TABLE !== $reader->namespaceURI) {
                continue;
            }

            if ('table-column' === $reader->localName) {
                $repeat = max(1, (int) ($reader->getAttributeNs('number-columns-repeated', self::TABLE) ?? 1));
                $width  = $this->width($this->prop((string) $reader->getAttributeNs('style-name', self::TABLE), 'column-width'));

                for ($i = 0; $i < $repeat && $column < $this->maxColumns; ++$i, ++$column) {
                    $columns[$column] = [
                        'width'  => $width,
                        'hidden' => 'collapse' === $reader->getAttributeNs('visibility', self::TABLE),
                        'style'  => (string) $reader->getAttributeNs('default-cell-style-name', self::TABLE),
                    ];
                }

                continue;
            }

            if ('table-row' !== $reader->localName) {
                continue;
            }

            $repeat = max(1, (int) ($reader->getAttributeNs('number-rows-repeated', self::TABLE) ?? 1));
            $hidden = in_array($reader->getAttributeNs('visibility', self::TABLE), ['collapse', 'filter'], true);

            if (null !== $first && $rowNumber - $first >= $this->maxRows) {
                $truncated = $truncated || false === $hidden && $this->rowHasContent($reader);
                $rowNumber += $repeat;
                $moved = $reader->next();

                continue;
            }

            $node = $reader->expand();
            $row  = false === $hidden && $node instanceof DOMElement ? $this->row($node, $columns, $truncated) : [];

            if ([] !== $row) {
                // A repeated row with content is the same row several times
                // over; it is drawn as many times as the budget has room for.
                for ($i = 0; $i < $repeat && (null === $first || $rowNumber + $i - $first < $this->maxRows); ++$i) {
                    $rows[$rowNumber + $i] = $row;
                    $first ??= $rowNumber;
                }
            }

            $rowNumber += $repeat;
            $moved = $reader->next();
        }

        $width = 0;

        foreach ($rows as $row) {
            $width = max($width, (int) max(array_keys($row)) + 1);
        }

        $drawn = [];

        for ($c = 0; $c < $width; ++$c) {
            if (false === ($columns[$c]['hidden'] ?? false)) {
                $drawn[$c] = $columns[$c]['width'] ?? null;
            }
        }

        return new Sheet($name, $rows, $drawn, $truncated);
    }

    /** Whether a row past the budget has anything in it, so "showing the start" is only said when true. */
    private function rowHasContent(XMLReader $reader): bool
    {
        $node = $reader->expand();

        return false !== $node && '' !== trim($node->textContent);
    }

    /**
     * @param array<int, array{width: ?float, hidden: bool, style: string}> $columns
     *
     * @return array<int, SheetCell>
     */
    private function row(DOMElement $row, array $columns, bool &$truncated): array
    {
        $cells   = [];
        $column  = 0;
        $content = false;

        foreach ($row->childNodes as $cell) {
            if (false === $cell instanceof DOMElement || self::TABLE !== $cell->namespaceURI) {
                continue;
            }

            $repeat = max(1, (int) ($cell->getAttributeNS(self::TABLE, 'number-columns-repeated') ?: 1));

            if ($column >= $this->maxColumns) {
                $truncated = $truncated || '' !== trim($cell->textContent);

                break;
            }

            if ('covered-table-cell' === $cell->localName) {
                for ($i = 0; $i < $repeat && $column < $this->maxColumns; ++$i) {
                    $cells[$column++] = SheetCell::covered();
                }

                continue;
            }

            if ('table-cell' !== $cell->localName) {
                continue;
            }

            $text = $this->cellText($cell);

            if ('' === $text) {
                $column += $repeat;

                continue;
            }

            $content = true;
            $style   = $cell->getAttributeNS(self::TABLE, 'style-name');
            $style   = '' === $style ? ($columns[$column]['style'] ?? '') : $style;
            $weight  = $this->prop($style, 'font-weight');
            $italic  = $this->prop($style, 'font-style');
            $fill    = $this->prop($style, 'background-color');
            $colspan = max(1, (int) ($cell->getAttributeNS(self::TABLE, 'number-columns-spanned') ?: 1));
            $rowspan = max(1, (int) ($cell->getAttributeNS(self::TABLE, 'number-rows-spanned') ?: 1));

            $value = new SheetCell(
                $text,
                in_array($cell->getAttributeNS(self::OFFICE, 'value-type'), self::NUMERIC, true),
                'bold' === $weight || (is_numeric($weight) && (int) $weight >= 600),
                'italic' === $italic,
                $this->prop($style, 'color'),
                'transparent' === $fill ? null : $fill,
                match ($this->prop($style, 'text-align')) {
                    'center'       => 'center',
                    'end', 'right' => 'right',
                    'start', 'left' => 'left',
                    default        => null,
                },
                $colspan,
                $rowspan,
            );

            for ($i = 0; $i < $repeat && $column < $this->maxColumns; ++$i) {
                $cells[$column++] = $value;
            }
        }

        return true === $content || [] !== $cells ? $cells : [];
    }

    /** A cell's paragraphs as text, one line each, with ODF's space rules (see OdtReader). */
    private function cellText(DOMElement $cell): string
    {
        $lines = [];

        foreach ($cell->childNodes as $p) {
            if ($p instanceof DOMElement && self::TEXT === $p->namespaceURI && 'p' === $p->localName) {
                $lines[] = trim($this->inlineText($p), ' ');
            }
        }

        return implode("\n", $lines);
    }

    private function inlineText(DOMNode $parent): string
    {
        $text = '';

        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                $text .= (string) preg_replace('/[ \t\r\n]+/', ' ', $node->data);
            } elseif ($node instanceof DOMElement && self::TEXT === $node->namespaceURI) {
                $text .= match ($node->localName) {
                    's'          => str_repeat(' ', max(1, min(200, (int) ($node->getAttributeNS(self::TEXT, 'c') ?: 1)))),
                    'tab'        => "\t",
                    'line-break' => "\n",
                    'note', 'annotation' => '',
                    default      => $this->inlineText($node),
                };
            }
        }

        return $text;
    }

    /** "2.258cm", "0.889in", "64pt" → character widths, or null. */
    private function width(?string $value): ?float
    {
        if (null === $value || 1 !== preg_match('/^([\d.]+)(cm|mm|in|pt)$/', trim($value), $m)) {
            return null;
        }

        $cm = match ($m[2]) {
            'mm'    => (float) $m[1] / 10,
            'in'    => (float) $m[1] * 2.54,
            'pt'    => (float) $m[1] * 2.54 / 72,
            default => (float) $m[1],
        };

        return round($cm * self::CHARS_PER_CM, 1);
    }
}
