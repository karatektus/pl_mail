<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Run;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\DTO\Mail\Document\TableCell;
use App\Domain\DTO\Mail\Document\TextDocument;
use DOMElement;
use DOMNode;

/**
 * A Word document (.docx) read into the viewer's blocks.
 *
 * WHAT IT SHOWS
 * ─────────────
 * The body as written: paragraphs with bold, italic, underline, strike,
 * colour, highlight, super- and subscript; headings, by style name or outline
 * level; numbered and bulleted lists with the numbers worked out
 * (ListNumbering); tables with merged cells; links; pictures in a format a
 * browser draws; page breaks; and the text of text boxes, after the
 * paragraph that anchors them.
 *
 * WHAT IT LEAVES OUT, ON PURPOSE
 * ──────────────────────────────
 * Headers, footers, footnotes and comments are separate parts of the package,
 * and a preview that answers "what does this say" reads fine without them.
 * Fonts and sizes are not carried: the page is drawn in plMail's own type, so
 * a document reads the same whatever fonts its author had. Tracked deletions
 * are dropped and insertions kept, which is the document as it will read
 * once the changes are accepted. EMF and WMF pictures — Office's vector
 * formats — are left out because no browser draws them.
 *
 * Fields show their last result (a date, a page number) and never their code,
 * which is what Word shows too.
 */
final class DocxReader
{
    private const string W  = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const string R  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const string A  = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const string V  = 'urn:schemas-microsoft-com:vml';
    private const string MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** The office-document relationship, in the strict and the transitional spelling. */
    private const array MAIN_DOCUMENT = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument',
        'http://purl.oclc.org/ooxml/officeDocument/relationships/officeDocument',
    ];

    /** Word's named highlight colours. */
    private const array HIGHLIGHTS = [
        'yellow' => 'ffff00', 'green' => '00ff00', 'cyan' => '00ffff', 'magenta' => 'ff00ff',
        'blue' => '0000ff', 'red' => 'ff0000', 'darkBlue' => '000080', 'darkCyan' => '008080',
        'darkGreen' => '008000', 'darkMagenta' => '800080', 'darkRed' => '800000',
        'darkYellow' => '808000', 'darkGray' => '808080', 'lightGray' => 'c0c0c0', 'black' => '000000',
    ];

    /** Elements that only wrap content, read through as if absent. */
    private const array WRAPPERS = ['sdt', 'sdtContent', 'customXml', 'smartTag', 'ins', 'fldSimple', 'dir', 'bdo'];

    /** @var array<string, array{target: string, external: bool, type: string}> */
    private array $relationships = [];

    /** @var array<string, array{heading: int, bold: ?bool, italic: ?bool, numId: ?string, ilvl: ?int, basedOn: ?string}> */
    private array $styles = [];

    /** @var array<string, array{abstract: string, starts: array<int, int>}> */
    private array $nums = [];

    /** @var array<string, array<int, array{format: string, text: string, start: int}>> */
    private array $abstracts = [];

    /** @var array<string, array<int, int>> numId → level → current count */
    private array $counters = [];

    /** @var list<Paragraph|Table|null> */
    private array $blocks = [];

    /**
     * Complex fields open at this point of the text, innermost last: their
     * instruction so far, and whether their result has begun. A field's
     * instruction is never shown; its result is, and a HYPERLINK field's
     * result is a link (fieldHref()). Fields can span paragraphs, so this
     * lives on the reader, not on one paragraph.
     *
     * @var list<array{instr: string, result: bool}>
     */
    private array $fields = [];

    private bool $truncated = false;

    /** The smallest type size in the paragraph being read, in points; see ListNumbering::headingBySize(). */
    private ?float $smallest = null;

    public function __construct(
        private readonly int $maxBlocks,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path): TextDocument
    {
        $package  = Package::open($path);
        $mainPart = $this->mainPart($package);

        $this->relationships = $package->relationships($mainPart);
        $folder              = dirname($mainPart);
        $this->readStyles($this->related($package, $folder, 'styles'));
        $this->readNumbering($this->related($package, $folder, 'numbering'));

        $body = $package->xml($mainPart)->getElementsByTagNameNS(self::W, 'body')->item(0);

        if (null === $body) {
            throw new UnreadableDocument('No document body.');
        }

        foreach ($this->blocksOf($body) as $block) {
            if (count($this->blocks) >= $this->maxBlocks) {
                $this->truncated = true;

                break;
            }

            $this->blocks[] = $block;
        }

        return new TextDocument($this->blocks, $this->truncated);
    }

    // ── Package structure ───────────────────────────────────────────────────

    private function mainPart(Package $package): string
    {
        $rels = $package->optionalXml('_rels/.rels');

        if (null !== $rels) {
            foreach ($rels->getElementsByTagName('Relationship') as $relationship) {
                if (true === in_array($relationship->getAttribute('Type'), self::MAIN_DOCUMENT, true)) {
                    return Package::resolve('', $relationship->getAttribute('Target'));
                }
            }
        }

        if (true === $package->has('word/document.xml')) {
            return 'word/document.xml';
        }

        throw new UnreadableDocument('No main document part.');
    }

    /**
     * The main part's related part of a type ("styles", "numbering"), or the
     * name Word always gives it when the relationship is missing.
     */
    private function related(Package $package, string $folder, string $type): ?\DOMDocument
    {
        foreach ($this->relationships as $relationship) {
            if (false === $relationship['external'] && str_ends_with($relationship['type'], '/' . $type)) {
                return $package->optionalXml($relationship['target']);
            }
        }

        return $package->optionalXml(Package::resolve($folder, $type . '.xml'));
    }

    private function readStyles(?\DOMDocument $xml): void
    {
        if (null === $xml) {
            return;
        }

        foreach ($xml->getElementsByTagNameNS(self::W, 'style') as $style) {
            $id   = $style->getAttributeNS(self::W, 'styleId');
            $name = strtolower((string) $this->child($style, 'name')?->getAttributeNS(self::W, 'val'));
            $pPr  = $this->child($style, 'pPr');
            $rPr  = $this->child($style, 'rPr');

            $heading = match (true) {
                1 === preg_match('/^heading ([1-6])$/', $name, $match) => (int) $match[1],
                'title' === $name => 1,
                default => 0,
            };
            $outline = null !== $pPr ? $this->child($pPr, 'outlineLvl')?->getAttributeNS(self::W, 'val') : null;

            if (0 === $heading && null !== $outline && is_numeric($outline) && (int) $outline < 6) {
                $heading = (int) $outline + 1;
            }

            $numPr = null !== $pPr ? $this->child($pPr, 'numPr') : null;
            $ilvl  = null !== $numPr ? $this->child($numPr, 'ilvl')?->getAttributeNS(self::W, 'val') : null;

            $this->styles[$id] = [
                'heading' => $heading,
                'bold'    => null !== $rPr ? $this->toggle($rPr, 'b') : null,
                'italic'  => null !== $rPr ? $this->toggle($rPr, 'i') : null,
                'numId'   => null !== $numPr ? $this->child($numPr, 'numId')?->getAttributeNS(self::W, 'val') : null,
                'ilvl'    => null !== $ilvl ? (int) $ilvl : null,
                'basedOn' => $this->child($style, 'basedOn')?->getAttributeNS(self::W, 'val'),
            ];
        }
    }

    /**
     * A style's value for one property, following `basedOn` until a style
     * says something. Ten steps at most: a chain that loops is a broken file,
     * and the property is then simply unset.
     */
    private function styleValue(?string $id, string $property): mixed
    {
        for ($depth = 0; null !== $id && $depth < 10; ++$depth) {
            $style = $this->styles[$id] ?? null;

            if (null === $style) {
                return null;
            }

            $value = $style[$property];

            if (null !== $value && 0 !== $value) {
                return $value;
            }

            $id = $style['basedOn'];
        }

        return null;
    }

    private function readNumbering(?\DOMDocument $xml): void
    {
        if (null === $xml) {
            return;
        }

        $styleLinks = [];
        $numStyles  = [];

        foreach ($xml->getElementsByTagNameNS(self::W, 'abstractNum') as $abstract) {
            $levels = [];
            $id     = $abstract->getAttributeNS(self::W, 'abstractNumId');
            $link   = $this->child($abstract, 'styleLink')?->getAttributeNS(self::W, 'val');
            $uses   = $this->child($abstract, 'numStyleLink')?->getAttributeNS(self::W, 'val');

            if (null !== $link) {
                $styleLinks[$link] = $id;
            }

            if (null !== $uses) {
                $numStyles[$id] = $uses;
            }

            foreach ($abstract->getElementsByTagNameNS(self::W, 'lvl') as $level) {
                $start = $this->child($level, 'start')?->getAttributeNS(self::W, 'val');

                $levels[(int) $level->getAttributeNS(self::W, 'ilvl')] = [
                    'format' => (string) $this->child($level, 'numFmt')?->getAttributeNS(self::W, 'val'),
                    'text'   => (string) $this->child($level, 'lvlText')?->getAttributeNS(self::W, 'val'),
                    'start'  => null !== $start && is_numeric($start) ? (int) $start : 1,
                ];
            }

            $this->abstracts[$id] = $levels;
        }

        // A definition that only says "numbered like the list style X"
        // (`numStyleLink`, how Pages and Word write a list style's use) takes
        // the levels of the definition that defines X (`styleLink`).
        foreach ($numStyles as $id => $style) {
            if ([] === ($this->abstracts[$id] ?? []) && true === isset($styleLinks[$style])) {
                $this->abstracts[$id] = $this->abstracts[$styleLinks[$style]] ?? [];
            }
        }

        foreach ($xml->getElementsByTagNameNS(self::W, 'num') as $num) {
            $starts = [];

            foreach ($num->getElementsByTagNameNS(self::W, 'lvlOverride') as $override) {
                $start = $this->child($override, 'startOverride')?->getAttributeNS(self::W, 'val');

                if (null !== $start && is_numeric($start)) {
                    $starts[(int) $override->getAttributeNS(self::W, 'ilvl')] = (int) $start;
                }
            }

            $this->nums[$num->getAttributeNS(self::W, 'numId')] = [
                'abstract' => (string) $this->child($num, 'abstractNumId')?->getAttributeNS(self::W, 'val'),
                'starts'   => $starts,
            ];
        }
    }

    // ── Blocks ──────────────────────────────────────────────────────────────

    /** @return iterable<Paragraph|Table|null> */
    private function blocksOf(DOMNode $parent): iterable
    {
        foreach ($this->elements($parent) as $element) {
            if (self::W !== $element->namespaceURI) {
                continue;
            }

            if ('p' === $element->localName) {
                yield from $this->paragraph($element);
            } elseif ('tbl' === $element->localName) {
                yield $this->table($element);
            }
        }
    }

    /**
     * One w:p, as the paragraph it is plus what rides along with it: a page
     * break before or after, and the paragraphs of any text box it anchors.
     *
     * @return iterable<Paragraph|Table|null>
     */
    private function paragraph(DOMElement $p): iterable
    {
        $pPr     = $this->child($p, 'pPr');
        $styleId = null !== $pPr ? $this->child($pPr, 'pStyle')?->getAttributeNS(self::W, 'val') : null;

        if (null !== $pPr && true === $this->toggle($pPr, 'pageBreakBefore')) {
            yield null;
        }

        $heading = (int) $this->styleValue($styleId, 'heading');
        $outline = null !== $pPr ? $this->child($pPr, 'outlineLvl')?->getAttributeNS(self::W, 'val') : null;

        if (null !== $outline && is_numeric($outline) && (int) $outline < 6) {
            $heading = (int) $outline + 1;
        }

        $context = [
            'bold'   => (bool) $this->styleValue($styleId, 'bold'),
            'italic' => (bool) $this->styleValue($styleId, 'italic'),
            'href'   => null,
        ];

        $runs           = new Runs();
        $extras         = [];
        $breaks         = 0;
        $this->smallest = null;
        $this->inline($p, $runs, $context, $extras, $breaks);

        [$marker, $level] = $this->listMarker($pPr, $styleId);
        $all              = $runs->all();

        // A list written as text — see ListNumbering::split(). Its depth is
        // all in the indent then: half an inch (720 twips) per level, the
        // first at one.
        if (null === $marker) {
            [$marker, $all] = ListNumbering::split($all);
            $left           = null !== $pPr ? $this->child($pPr, 'ind') : null;
            $twips          = null !== $left ? ($left->getAttributeNS(self::W, 'left') ?: $left->getAttributeNS(self::W, 'start')) : '';
            $level          = null !== $marker && is_numeric($twips) ? max(0, (int) round((int) $twips / 720) - 1) : 0;
        }

        if (0 === $heading && null === $marker) {
            $heading = ListNumbering::headingBySize($this->smallest, mb_strlen(trim(implode('', array_map(static fn (Run $r): string => $r->text, $all)))));
        }

        $paragraph = new Paragraph($all, $heading, $marker, $level, $this->alignment($pPr));

        if (false === $paragraph->isEmpty() || 0 === $breaks) {
            yield $paragraph;
        }

        for ($i = 0; $i < $breaks; ++$i) {
            yield null;
        }

        yield from $extras;
    }

    /**
     * The runs inside a paragraph (or a link, or a wrapper), in order.
     *
     * @param array{bold: bool, italic: bool, href: ?string} $context
     * @param list<Paragraph|Table|null>                     $extras text-box blocks
     */
    private function inline(DOMNode $parent, Runs $runs, array $context, array &$extras, int &$breaks): void
    {
        foreach ($this->elements($parent) as $element) {
            if (self::MC === $element->namespaceURI && 'AlternateContent' === $element->localName) {
                $this->alternate($element, $runs, $context, $extras, $breaks);

                continue;
            }

            if (self::W !== $element->namespaceURI) {
                continue;
            }

            switch ($element->localName) {
                case 'r':
                    $this->run($element, $runs, $context, $extras, $breaks);

                    break;

                case 'hyperlink':
                    $id   = $element->getAttributeNS(self::R, 'id');
                    $link = $this->relationships[$id] ?? null;

                    $this->inline($element, $runs, ['href' => true === ($link['external'] ?? false) ? $link['target'] : null] + $context, $extras, $breaks);

                    break;

                default:
                    if (true === in_array($element->localName, self::WRAPPERS, true)) {
                        $this->inline($element, $runs, $context, $extras, $breaks);
                    }
            }
        }
    }

    /**
     * mc:AlternateContent offers the same thing twice — a modern Choice and a
     * Fallback for old readers (usually VML). Reading both would show a
     * picture or a text box twice; the Choice is read, and the Fallback only
     * when there is no Choice.
     *
     * @param array{bold: bool, italic: bool, href: ?string} $context
     * @param list<Paragraph|Table|null>                     $extras
     */
    private function alternate(DOMElement $element, Runs $runs, array $context, array &$extras, int &$breaks): void
    {
        $choice = null;
        $fallback = null;

        foreach ($this->elements($element) as $child) {
            if ('Choice' === $child->localName && null === $choice) {
                $choice = $child;
            } elseif ('Fallback' === $child->localName) {
                $fallback = $child;
            }
        }

        $chosen = $choice ?? $fallback;

        if (null !== $chosen) {
            $this->runContent($chosen, $runs, $context, $extras, $breaks, []);
        }
    }

    /**
     * @param array{bold: bool, italic: bool, href: ?string} $context
     * @param list<Paragraph|Table|null>                     $extras
     */
    private function run(DOMElement $r, Runs $runs, array $context, array &$extras, int &$breaks): void
    {
        $rPr = $this->child($r, 'rPr');

        if (null !== $rPr && true === $this->toggle($rPr, 'vanish')) {
            return;
        }

        $charStyle = null !== $rPr ? $this->child($rPr, 'rStyle')?->getAttributeNS(self::W, 'val') : null;
        $format    = [
            'bold'      => null !== $rPr ? ($this->toggle($rPr, 'b') ?? (bool) ($this->styleValue($charStyle, 'bold') ?? $context['bold'])) : $context['bold'],
            'italic'    => null !== $rPr ? ($this->toggle($rPr, 'i') ?? (bool) ($this->styleValue($charStyle, 'italic') ?? $context['italic'])) : $context['italic'],
            'underline' => null !== $rPr && $this->underlined($rPr),
            'strike'    => null !== $rPr && (true === $this->toggle($rPr, 'strike') || true === $this->toggle($rPr, 'dstrike')),
            'position'  => $this->position($rPr),
            'color'     => null !== $rPr ? $this->child($rPr, 'color')?->getAttributeNS(self::W, 'val') : null,
            'highlight' => $this->highlight($rPr),
        ];

        // Sizes are in half-points. A run with no size of its own is at the
        // document's default, which counts as body text.
        $size = null !== $rPr ? $this->child($rPr, 'sz')?->getAttributeNS(self::W, 'val') : null;
        $hasText = '' !== trim($r->textContent);

        if (true === $hasText) {
            $points         = is_numeric($size) ? (float) $size / 2 : 11.0;
            $this->smallest = null === $this->smallest ? $points : min($this->smallest, $points);
        }

        $this->runContent($r, $runs, $context, $extras, $breaks, $format);
    }

    /**
     * What a run holds: text, tabs, breaks, pictures, text boxes.
     *
     * @param array{bold: bool, italic: bool, href: ?string} $context
     * @param list<Paragraph|Table|null>                     $extras
     * @param array<string, mixed>                           $format the run's look; empty for drawing content
     */
    private function runContent(DOMNode $parent, Runs $runs, array $context, array &$extras, int &$breaks, array $format): void
    {
        $text = fn (string $value): Run => new Run(
            $value,
            (bool) ($format['bold'] ?? $context['bold']),
            (bool) ($format['italic'] ?? $context['italic']),
            (bool) ($format['underline'] ?? false),
            (bool) ($format['strike'] ?? false),
            $format['position'] ?? null,
            $format['color'] ?? null,
            $format['highlight'] ?? null,
            $context['href'] ?? $this->fieldHref(),
        );

        foreach ($this->elements($parent) as $element) {
            $name = $element->localName;

            if (self::W === $element->namespaceURI) {
                switch ($name) {
                    case 't':
                        $runs->add($text($element->textContent));

                        break;

                    case 'tab':
                    case 'ptab':
                        $runs->add($text("\t"));

                        break;

                    case 'cr':
                        $runs->add($text("\n"));

                        break;

                    case 'noBreakHyphen':
                        $runs->add($text('‑'));

                        break;

                    case 'br':
                        if ('page' === $element->getAttributeNS(self::W, 'type')) {
                            ++$breaks;
                        } else {
                            $runs->add($text("\n"));
                        }

                        break;

                    case 'drawing':
                    case 'pict':
                    case 'object':
                        $this->drawing($element, $runs, $extras);

                        break;

                    case 'fldChar':
                        $this->fieldChar($element->getAttributeNS(self::W, 'fldCharType'));

                        break;

                    case 'instrText':
                        if ([] !== $this->fields && false === $this->fields[array_key_last($this->fields)]['result']) {
                            $this->fields[array_key_last($this->fields)]['instr'] .= $element->textContent;
                        }

                        break;
                }

                continue;
            }

            if (self::MC === $element->namespaceURI && 'AlternateContent' === $name) {
                $this->alternate($element, $runs, $context, $extras, $breaks);
            }
        }
    }

    /**
     * A picture, by its relationship, and any text box inside the drawing,
     * whose paragraphs go after the one that anchors it.
     *
     * @param list<Paragraph|Table|null> $extras
     */
    private function drawing(DOMElement $drawing, Runs $runs, array &$extras): void
    {
        foreach ($drawing->getElementsByTagNameNS(self::A, 'blip') as $blip) {
            $this->image($blip->getAttributeNS(self::R, 'embed'), $runs);
        }

        foreach ($drawing->getElementsByTagNameNS(self::V, 'imagedata') as $imagedata) {
            $this->image($imagedata->getAttributeNS(self::R, 'id'), $runs);
        }

        foreach ($drawing->getElementsByTagNameNS(self::W, 'txbxContent') as $box) {
            foreach ($this->blocksOf($box) as $block) {
                $extras[] = $block;
            }
        }
    }

    private function image(string $id, Runs $runs): void
    {
        $relationship = $this->relationships[$id] ?? null;

        if (null === $relationship || true === $relationship['external']) {
            return;
        }

        if (true === DocumentImages::isDrawable($relationship['target'])) {
            $runs->add(new Run('', image: $relationship['target']));
        }
    }

    private function fieldChar(string $type): void
    {
        if ('begin' === $type) {
            // A file with a field begun and never ended would otherwise grow
            // this for ever; real nesting is a few levels at most.
            if (count($this->fields) < 20) {
                $this->fields[] = ['instr' => '', 'result' => false];
            }
        } elseif ('separate' === $type && [] !== $this->fields) {
            $this->fields[array_key_last($this->fields)]['result'] = true;
        } elseif ('end' === $type) {
            array_pop($this->fields);
        }
    }

    /** The target of the innermost HYPERLINK field whose result is being read, if any. */
    private function fieldHref(): ?string
    {
        for ($i = count($this->fields) - 1; $i >= 0; --$i) {
            $field = $this->fields[$i];

            if (true === $field['result'] && 1 === preg_match('/^\s*HYPERLINK\s+"([^"]+)"/i', $field['instr'], $match)) {
                return $match[1];
            }
        }

        return null;
    }

    // ── Tables ──────────────────────────────────────────────────────────────

    /**
     * A w:tbl. Horizontal spans are `gridSpan` on the cell; vertical ones are
     * a `vMerge="restart"` cell continued by bare `vMerge` cells below it in
     * the same grid column, which are dropped here after adding one to the
     * restart cell's rowspan.
     */
    private function table(DOMElement $tbl): Table
    {
        /** @var list<list<array{blocks: list<Paragraph|Table|null>, colspan: int, rowspan: int, fill: ?string, column: int}>> $rows */
        $rows   = [];
        /** @var array<int, array{int, int}> $opened grid column → [row, cell] of the open restart cell */
        $opened = [];

        foreach ($this->elements($tbl, ['tr']) as $tr) {
            $cells  = [];
            $column = 0;

            foreach ($this->elements($tr, ['tc']) as $tc) {
                $tcPr    = $this->child($tc, 'tcPr');
                $span    = null !== $tcPr ? (int) ($this->child($tcPr, 'gridSpan')?->getAttributeNS(self::W, 'val') ?? 1) : 1;
                $vMerge  = null !== $tcPr ? $this->child($tcPr, 'vMerge') : null;
                $span    = max(1, $span);

                if (null !== $vMerge && 'restart' !== $vMerge->getAttributeNS(self::W, 'val') && true === isset($opened[$column])) {
                    [$openRow, $openCell] = $opened[$column];
                    ++$rows[$openRow][$openCell]['rowspan'];
                    $column += $span;

                    continue;
                }

                $fill = null !== $tcPr ? $this->child($tcPr, 'shd')?->getAttributeNS(self::W, 'fill') : null;

                $cells[] = [
                    'blocks'  => array_values(array_filter(iterator_to_array($this->blocksOf($tc), false), static fn ($b): bool => null !== $b)),
                    'colspan' => $span,
                    'rowspan' => 1,
                    'fill'    => $fill,
                    'column'  => $column,
                ];

                if (null !== $vMerge) {
                    $opened[$column] = [count($rows), count($cells) - 1];
                } else {
                    unset($opened[$column]);
                }

                $column += $span;
            }

            $rows[] = $cells;
        }

        return new Table(array_map(
            static fn (array $cells): array => array_map(
                static fn (array $cell): TableCell => new TableCell($cell['blocks'], $cell['colspan'], $cell['rowspan'], Run::colour($cell['fill'])),
                $cells,
            ),
            $rows,
        ));
    }

    // ── Properties ──────────────────────────────────────────────────────────

    /**
     * A paragraph's list marker and depth, counting as it goes: each item
     * adds one at its level and starts every deeper level over.
     *
     * @return array{?string, int}
     */
    private function listMarker(?DOMElement $pPr, ?string $styleId): array
    {
        $numPr = null !== $pPr ? $this->child($pPr, 'numPr') : null;
        $numId = null !== $numPr ? $this->child($numPr, 'numId')?->getAttributeNS(self::W, 'val') : null;
        $ilvl  = null !== $numPr ? $this->child($numPr, 'ilvl')?->getAttributeNS(self::W, 'val') : null;

        $numId ??= $this->styleValue($styleId, 'numId');
        $level   = null !== $ilvl ? (int) $ilvl : (int) ($this->styleValue($styleId, 'ilvl') ?? 0);

        // numId 0 is Word's way of saying "not a list", used to switch off a
        // list a style would otherwise give.
        if (null === $numId || '0' === (string) $numId || false === isset($this->nums[$numId])) {
            return [null, 0];
        }

        $num    = $this->nums[$numId];
        $levels = $this->abstracts[$num['abstract']] ?? [];
        $def    = $levels[$level] ?? ['format' => 'bullet', 'text' => '•', 'start' => 1];

        if ('bullet' === $def['format']) {
            return [ListNumbering::bullet($def['text']), $level];
        }

        $counts = $this->counters[$numId] ?? [];

        foreach (array_keys($counts) as $deeper) {
            if ($deeper > $level) {
                unset($counts[$deeper]);
            }
        }

        $counts[$level]          = true === isset($counts[$level]) ? $counts[$level] + 1 : ($num['starts'][$level] ?? $def['start']);
        $this->counters[$numId]  = $counts;

        $marker = preg_replace_callback('/%([1-9])/', function (array $match) use ($counts, $levels, $num): string {
            $at = (int) $match[1] - 1;

            return ListNumbering::format(
                $counts[$at] ?? ($num['starts'][$at] ?? ($levels[$at]['start'] ?? 1)),
                $levels[$at]['format'] ?? 'decimal',
            );
        }, $def['text']);

        return ['' === trim((string) $marker) ? null : (string) $marker, $level];
    }

    private function alignment(?DOMElement $pPr): ?string
    {
        $jc = null !== $pPr ? $this->child($pPr, 'jc')?->getAttributeNS(self::W, 'val') : null;

        return match ($jc) {
            'center'                      => 'center',
            'right', 'end'                => 'right',
            'both', 'distribute', 'lowKashida', 'mediumKashida', 'highKashida' => 'justify',
            default                       => null,
        };
    }

    private function underlined(DOMElement $rPr): bool
    {
        $u = $this->child($rPr, 'u');

        return null !== $u && false === in_array($u->getAttributeNS(self::W, 'val'), ['none', '0', 'false'], true);
    }

    private function position(?DOMElement $rPr): ?string
    {
        $align = null !== $rPr ? $this->child($rPr, 'vertAlign')?->getAttributeNS(self::W, 'val') : null;

        return match ($align) {
            'superscript' => 'super',
            'subscript'   => 'sub',
            default       => null,
        };
    }

    private function highlight(?DOMElement $rPr): ?string
    {
        if (null === $rPr) {
            return null;
        }

        $named = $this->child($rPr, 'highlight')?->getAttributeNS(self::W, 'val');

        if (null !== $named && true === isset(self::HIGHLIGHTS[$named])) {
            return self::HIGHLIGHTS[$named];
        }

        $shading = $this->child($rPr, 'shd')?->getAttributeNS(self::W, 'fill');

        return null !== $shading && 'auto' !== $shading ? $shading : null;
    }

    /**
     * An on/off property: absent is null (inherit), present is on unless its
     * value says off. Word writes `<w:b/>`, `<w:b w:val="1"/>`, `"true"`, `"on"`
     * and their opposites, all of which turn up.
     */
    private function toggle(DOMElement $properties, string $name): ?bool
    {
        $element = $this->child($properties, $name);

        if (null === $element) {
            return null;
        }

        return false === in_array($element->getAttributeNS(self::W, 'val'), ['0', 'false', 'off', 'none'], true);
    }

    // ── DOM helpers ─────────────────────────────────────────────────────────

    private function child(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && self::W === $child->namespaceURI && $name === $child->localName) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Element children, with content-control and custom-XML wrappers read
     * through, so a table row or a paragraph inside a w:sdt counts as the
     * parent's own. With $only, just elements of those (w:) local names.
     *
     * @param list<string> $only
     *
     * @return iterable<DOMElement>
     */
    private function elements(DOMNode $parent, array $only = []): iterable
    {
        foreach ($parent->childNodes as $child) {
            if (false === $child instanceof DOMElement) {
                continue;
            }

            if (self::W === $child->namespaceURI && true === in_array($child->localName, ['sdt', 'sdtContent', 'customXml'], true)) {
                yield from $this->elements($child, $only);

                continue;
            }

            if ([] === $only || (self::W === $child->namespaceURI && true === in_array($child->localName, $only, true))) {
                yield $child;
            }
        }
    }
}
