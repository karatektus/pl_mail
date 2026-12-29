<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Run;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\DTO\Mail\Document\TableCell;
use App\Domain\DTO\Mail\Document\TextDocument;

/**
 * A Rich Text Format file read into the viewer's blocks.
 *
 * RTF is a stream of groups (`{…}`), control words (`\b`, `\par`, `\u8364`)
 * and text; formatting is state that a group saves and restores. This reader
 * walks the stream once, keeping that state on a stack, and does what the
 * other readers do: paragraphs with bold, italic, underline, strike, colour,
 * highlight, super- and subscript, alignment and headings (by outline
 * level), tables, page breaks, and the bullets and numbers Word writes as
 * `\listtext` for any reader that does not understand its list tables.
 *
 * TEXT ENCODING
 * ─────────────
 * Bytes outside ASCII come as `\'hh` in the code page of the current font
 * (its `\fcharset`), else the document's `\ansicpg`, else windows-1252, and a
 * Chinese or Japanese character is two of those in a row — so bytes are
 * gathered and only decoded when something other than another byte comes
 * along. `\uN` carries a UTF-16 unit directly and is followed by `\ucN`
 * stand-in characters for old readers, which are skipped; a pair of
 * surrogates is joined into the one character it encodes.
 *
 * WHAT IS SKIPPED
 * ───────────────
 * Every destination that is not page text: the font, colour and style tables
 * once read, document info, headers and footers, footnotes, comments, field
 * instructions (a field's result is kept), pictures, embedded objects, and
 * any `{\*\…}` group, which RTF itself defines as safe to ignore. Pictures
 * are left out because they arrive as hex inside the text and would need a
 * route of their own; a picture-heavy RTF is rare enough to download.
 */
final class RtfReader
{
    /** Destinations whose content is never page text. */
    private const array SKIPPED = [
        'fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'header', 'headerl', 'headerr', 'headerf',
        'footer', 'footerl', 'footerr', 'footerf', 'footnote', 'annotation', 'object', 'fldinst',
        'listtable', 'listoverridetable', 'rsidtbl', 'xmlnstbl', 'themedata', 'colorschememapping',
        'datastore', 'latentstyles', 'pgdsctbl', 'generator', 'filetbl', 'revtbl', 'atnid', 'atnauthor',
        'bkmkstart', 'bkmkend', 'shppict', 'nonshppict', 'xe', 'tc', 'template', 'docvar', 'pntxta', 'pntxtb',
    ];

    /**
     * `\fcharset` → code page. 0 (ANSI) is not here: it means the
     * document's own `\ansicpg`. 2 (Symbol) is 0, see flushBytes().
     */
    private const array CHARSETS = [
        2 => 0, 128 => 932, 129 => 949, 130 => 1361, 134 => 936, 136 => 950, 161 => 1253, 162 => 1254,
        163 => 1258, 177 => 1255, 178 => 1256, 186 => 1257, 204 => 1251, 222 => 874, 238 => 1250,
    ];

    /** @var array<string, mixed> the current group's state */
    private array $state;

    /** @var list<array<string, mixed>> */
    private array $stack = [];

    /** @var array<int, int> font number → code page */
    private array $fontPages = [];

    /** @var list<?string> colour table, index 0 is "auto" */
    private array $colors = [];

    private int $documentPage = 1252;

    private string $bytes = '';

    private ?int $highSurrogate = null;

    private int $skipChars = 0;

    private Runs $runs;

    /** @var list<Paragraph|Table|null> */
    private array $blocks = [];

    /** @var list<TableCell> */
    private array $row = [];

    /**
     * The row definition's horizontal merges, one per `\cellx`: null, 'first'
     * (`\clmgf`, a merge starts here) or 'merged' (`\clmrg`, part of the one
     * before). A merged cell still gets its own `\cell`, empty, and is folded
     * into its neighbour's colspan when the row ends.
     *
     * @var list<?string>
     */
    private array $cellMerges = [];

    private ?string $nextMerge = null;

    /** @var list<list<TableCell>> */
    private array $tableRows = [];

    /** @var list<Paragraph> */
    private array $cell = [];

    /** @var array<string, mixed> paragraph properties, reset by \pard */
    private array $para;

    private bool $truncated = false;

    /** The smallest type size in the paragraph being read, in points; see ListNumbering::headingBySize(). */
    private ?float $smallest = null;

    public function __construct(
        private readonly int $maxBlocks,
    ) {
        $this->runs  = new Runs();
        $this->state = self::plainState() + ['skip' => false, 'font' => null, 'uc' => 1, 'mode' => null, 'listtext' => false];
        $this->para  = self::plainPara();
    }

    /** @throws UnreadableDocument */
    public function read(string $path): TextDocument
    {
        $rtf = (string) @file_get_contents($path);

        if (false === str_starts_with(ltrim($rtf), '{\rtf')) {
            throw new UnreadableDocument('Not RTF.');
        }

        $this->parse($rtf);
        $this->endParagraph();
        $this->flushTable();

        return new TextDocument($this->blocks, $this->truncated);
    }

    private function parse(string $rtf): void
    {
        $length = strlen($rtf);

        for ($i = 0; $i < $length && false === $this->truncated;) {
            $char = $rtf[$i];

            if ('{' === $char) {
                $this->flushBytes();
                // A \u's stand-ins never reach past its group.
                $this->skipChars = 0;
                $this->stack[] = $this->state;
                ++$i;

                // `{\*\word …}`: a destination RTF says may be ignored.
                if ('\\*' === substr($rtf, $i, 2)) {
                    $this->state['skip'] = true;
                    $i += 2;
                }

                continue;
            }

            if ('}' === $char) {
                $this->flushBytes();
                $this->skipChars = 0;
                $this->state = array_pop($this->stack) ?? $this->state;
                ++$i;

                continue;
            }

            if ("\r" === $char || "\n" === $char) {
                ++$i;

                continue;
            }

            if ('\\' !== $char) {
                $run = strcspn($rtf, "\\{}\r\n", $i);
                $this->text(substr($rtf, $i, $run));
                $i += $run;

                continue;
            }

            // A control word: letters, an optional signed number, and one
            // optional space that belongs to it. The specification says
            // lowercase; Apple writes `\clwWidth600` and `\expnd0` alike, and
            // read as lowercase-only the "Width600" would come out as text.
            if (1 === preg_match('/\G\\\\([a-zA-Z]{1,32})(-?\d{1,10})? ?/', $rtf, $match, 0, $i)) {
                $i += strlen($match[0]);
                $this->word($match[1], true === isset($match[2]) ? (int) $match[2] : null);

                continue;
            }

            $symbol = $rtf[$i + 1] ?? '';
            $i     += 2;

            if ("'" === $symbol) {
                $this->byte((int) hexdec(substr($rtf, $i, 2)));
                $i += 2;

                continue;
            }

            $this->flushBytes();

            if ('\\' === $symbol || '{' === $symbol || '}' === $symbol) {
                $this->literal($symbol);
            } elseif ('~' === $symbol) {
                $this->literal("\u{00A0}");
            } elseif ('_' === $symbol) {
                $this->literal('‑');
            } elseif ("\n" === $symbol || "\r" === $symbol) {
                $this->word('par', null);
            }
        }
    }

    // ── Control words ───────────────────────────────────────────────────────

    private function word(string $word, ?int $value): void
    {
        if ('u' === $word && null !== $value) {
            $this->flushBytes();
            $this->unicode($value < 0 ? $value + 65536 : $value);
            // Only text that is shown has stand-ins worth skipping; in a
            // skipped destination they would be carried out of it.
            $this->skipChars = true === $this->state['skip'] ? 0 : (int) $this->state['uc'];

            return;
        }

        // Read everywhere, skipped destinations included: it is group state
        // like any other, and the group restores it.
        if ('uc' === $word) {
            $this->state['uc'] = max(0, (int) $value);

            return;
        }

        $this->flushBytes();

        if (true === in_array($word, self::SKIPPED, true)) {
            $this->state['skip'] = true;
            $this->state['mode'] = 'fonttbl' === $word || 'colortbl' === $word ? $word : null;

            if ('colortbl' === $word) {
                $this->colors = [];
                $this->state['color'] = [];
            }

            return;
        }

        // The tables are read while skipped; nothing else is.
        if (true === $this->state['skip']) {
            $this->tableWord($word, $value);

            return;
        }

        $on = null === $value || 0 !== $value;

        switch ($word) {
            case 'ansicpg': $this->documentPage = (int) $value; break;
            case 'f':       $this->state['font'] = $value; break;
            case 'plain':   $this->state = self::plainState() + $this->state; break;
            case 'b':       $this->state['bold'] = $on; break;
            case 'i':       $this->state['italic'] = $on; break;
            case 'ul':      $this->state['underline'] = $on; break;
            case 'uld': case 'uldb': case 'ulw': case 'ulwave': case 'uldash': case 'ulth':
                            $this->state['underline'] = $on; break;
            case 'ulnone':  $this->state['underline'] = false; break;
            case 'strike': case 'striked':
                            $this->state['strike'] = $on; break;
            case 'super':   $this->state['position'] = 'super'; break;
            case 'sub':     $this->state['position'] = 'sub'; break;
            case 'nosupersub': $this->state['position'] = null; break;
            case 'cf':      $this->state['colorIndex'] = (int) $value; break;
            case 'highlight': case 'cb': case 'chcbpat':
                            $this->state['highlightIndex'] = (int) $value; break;
            case 'v':       $this->state['hidden'] = $on; break;
            case 'fs':      $this->state['size'] = max(1, (int) $value) / 2; break;
            // Word writes a list item's `{\listtext …}` with a \pard of its
            // own inside, before the paragraph's real properties; obeyed, it
            // would forget that the paragraph is in a table.
            case 'pard':    if (false === $this->state['listtext']) { $this->para = self::plainPara(); } break;
            case 'listtext': case 'pntext':
                            $this->state['listtext'] = true; break;
            case 'ql':      $this->para['align'] = null; break;
            case 'qc':      $this->para['align'] = 'center'; break;
            case 'qr':      $this->para['align'] = 'right'; break;
            case 'qj': case 'qd':
                            $this->para['align'] = 'justify'; break;
            case 'outlinelevel': $this->para['heading'] = null !== $value && $value < 6 ? $value + 1 : 0; break;
            case 'ilvl':    $this->para['level'] = max(0, (int) $value); break;
            case 'intbl':   $this->para['intbl'] = true; break;
            case 'par':     $this->endParagraph(); break;
            case 'line':    $this->literal("\n"); break;
            case 'tab':     $this->literal("\t"); break;
            case 'emdash':  $this->literal('—'); break;
            case 'endash':  $this->literal('–'); break;
            case 'bullet':  $this->literal('•'); break;
            case 'lquote':  $this->literal('‘'); break;
            case 'rquote':  $this->literal('’'); break;
            case 'ldblquote': $this->literal('“'); break;
            case 'rdblquote': $this->literal('”'); break;
            case 'page':    $this->endParagraph(); $this->block(null); break;
            case 'cell': case 'nestcell':
                            $this->endCell(); break;
            case 'trowd':   $this->cellMerges = []; $this->nextMerge = null; break;
            case 'clmgf':   $this->nextMerge = 'first'; break;
            case 'clmrg':   $this->nextMerge = 'merged'; break;
            case 'cellx':   $this->cellMerges[] = $this->nextMerge; $this->nextMerge = null; break;
            case 'row': case 'nestrow':
                            $this->endRow(); break;
            default:        break;
        }
    }

    /** Control words inside the font and colour tables. */
    private function tableWord(string $word, ?int $value): void
    {
        if ('fonttbl' === $this->state['mode']) {
            if ('f' === $word) {
                $this->state['font'] = $value;
            } elseif ('fcharset' === $word && null !== $this->state['font']) {
                $page = self::CHARSETS[(int) $value] ?? null;

                if (null !== $page) {
                    $this->fontPages[(int) $this->state['font']] = $page;
                }
            }

            return;
        }

        if ('colortbl' === $this->state['mode'] && true === in_array($word, ['red', 'green', 'blue'], true)) {
            $this->state['color'][$word] = max(0, min(255, (int) $value));
        }
    }

    // ── Text ────────────────────────────────────────────────────────────────

    private function text(string $text): void
    {
        // A skipped destination's text — a picture's hex above all, which
        // can be most of the file — is dropped without a look.
        if (true === $this->state['skip'] && 'colortbl' !== $this->state['mode']) {
            return;
        }

        if ('colortbl' === $this->state['mode']) {
            // Each `;` closes one entry; an entry with no components is "auto".
            foreach (str_split($text) as $char) {
                if (';' === $char) {
                    $c = $this->state['color'];
                    $this->colors[] = [] === $c ? null : sprintf('%02x%02x%02x', $c['red'] ?? 0, $c['green'] ?? 0, $c['blue'] ?? 0);
                    $this->state['color'] = [];
                }
            }

            return;
        }

        foreach (str_split($text) as $char) {
            $this->byte(ord($char));
        }
    }

    private function byte(int $byte): void
    {
        if (0 < $this->skipChars) {
            --$this->skipChars;

            return;
        }

        if (true === $this->state['skip']) {
            return;
        }

        $this->bytes .= chr($byte);
    }

    private function literal(string $utf8): void
    {
        if (0 < $this->skipChars) {
            --$this->skipChars;

            return;
        }

        $this->emit($utf8);
    }

    private function unicode(int $unit): void
    {
        if ($unit >= 0xD800 && $unit <= 0xDBFF) {
            $this->highSurrogate = $unit;

            return;
        }

        if ($unit >= 0xDC00 && $unit <= 0xDFFF && null !== $this->highSurrogate) {
            $unit = 0x10000 + (($this->highSurrogate - 0xD800) << 10) + ($unit - 0xDC00);
        }

        $this->highSurrogate = null;
        $this->emit((string) mb_chr($unit, 'UTF-8'));
    }

    /** The gathered `\'hh` and plain bytes, decoded in the font's code page. */
    private function flushBytes(): void
    {
        if ('' === $this->bytes) {
            return;
        }

        $bytes       = $this->bytes;
        $this->bytes = '';
        $page        = null !== $this->state['font'] ? ($this->fontPages[(int) $this->state['font']] ?? $this->documentPage) : $this->documentPage;

        if (0 === $page) {
            // The Symbol font (charset 2): its bullet is the one character
            // in it that turns up in ordinary text.
            $this->emit(str_repeat('•', strlen((string) preg_replace('/[\x00-\x7f]/', '', $bytes))) . (string) preg_replace('/[\x80-\xff]/', '', $bytes));

            return;
        }

        $decoded = @iconv('CP' . $page, 'UTF-8//IGNORE', $bytes);

        if (false === $decoded) {
            $decoded = (string) @iconv('CP1252', 'UTF-8//IGNORE', $bytes);
        }

        $this->emit($decoded);
    }

    private function emit(string $utf8): void
    {
        if (true === $this->state['skip'] || true === $this->state['hidden'] || '' === $utf8) {
            return;
        }

        if ('' !== trim($utf8)) {
            $this->smallest = null === $this->smallest ? (float) $this->state['size'] : min($this->smallest, (float) $this->state['size']);
        }

        $this->runs->add(new Run(
            $utf8,
            (bool) $this->state['bold'],
            (bool) $this->state['italic'],
            (bool) $this->state['underline'],
            (bool) $this->state['strike'],
            $this->state['position'],
            $this->colors[(int) $this->state['colorIndex']] ?? null,
            0 === $this->state['highlightIndex'] ? null : ($this->colors[(int) $this->state['highlightIndex']] ?? null),
        ));
    }

    // ── Blocks ──────────────────────────────────────────────────────────────

    private function endParagraph(): void
    {
        $this->flushBytes();

        [$marker, $runs] = ListNumbering::split($this->runs->all());
        $heading         = (int) $this->para['heading'];

        if (0 === $heading && null === $marker && false === $this->para['intbl']) {
            $heading = ListNumbering::headingBySize($this->smallest, mb_strlen(trim(implode('', array_map(static fn (Run $r): string => $r->text, $runs)))));
        }

        $paragraph       = new Paragraph($runs, $heading, $marker, (int) $this->para['level'], $this->para['align']);
        $this->runs      = new Runs();
        $this->smallest  = null;

        if (true === $this->para['intbl']) {
            $this->cell[] = $paragraph;

            return;
        }

        $this->flushTable();
        $this->block($paragraph);
    }

    private function endCell(): void
    {
        $this->flushBytes();

        if (false === $this->runs->isEmpty()) {
            $this->para['intbl'] = true;
            $this->endParagraph();
        }

        $this->row[] = new TableCell($this->cell);
        $this->cell  = [];
    }

    private function endRow(): void
    {
        if ([] !== $this->cell || false === $this->runs->isEmpty()) {
            $this->endCell();
        }

        $this->tableRows[] = $this->merged($this->row);
        $this->row         = [];
    }

    /**
     * @param list<TableCell> $cells
     *
     * @return list<TableCell>
     */
    private function merged(array $cells): array
    {
        $out = [];

        foreach ($cells as $index => $cell) {
            if ('merged' === ($this->cellMerges[$index] ?? null) && [] !== $out) {
                $last = array_pop($out);
                $out[] = new TableCell($last->blocks, $last->colspan + 1, $last->rowspan, $last->fill);

                continue;
            }

            $out[] = $cell;
        }

        return $out;
    }

    private function flushTable(): void
    {
        if ([] !== $this->row) {
            $this->tableRows[] = $this->row;
            $this->row         = [];
        }

        if ([] === $this->tableRows) {
            return;
        }

        $this->block(new Table($this->tableRows));
        $this->tableRows = [];
    }

    private function block(Paragraph|Table|null $block): void
    {
        if (count($this->blocks) >= $this->maxBlocks) {
            $this->truncated = true;

            return;
        }

        $this->blocks[] = $block;
    }

    /** @return array<string, mixed> */
    private static function plainState(): array
    {
        return [
            'bold' => false, 'italic' => false, 'underline' => false, 'strike' => false, 'position' => null,
            'colorIndex' => 0, 'highlightIndex' => 0, 'hidden' => false, 'size' => 12.0,
        ];
    }

    /** @return array<string, mixed> */
    private static function plainPara(): array
    {
        return ['align' => null, 'heading' => 0, 'level' => 0, 'intbl' => false];
    }
}
