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
use DOMText;

/**
 * An OpenDocument text (.odt — LibreOffice, and Word's "save as ODF") read
 * into the viewer's blocks. DocxReader's sibling, showing and leaving out the
 * same things for the same reasons; only what ODF does differently is noted
 * here.
 *
 * Formatting is by named styles, and a span or paragraph usually names an
 * automatic style (content.xml) whose parent is a common one (styles.xml).
 * Both sets are read into one table and a property is looked up through the
 * parent chain, as in Word.
 *
 * Whitespace in ODF text collapses the way it does in HTML: a run of spaces,
 * tabs and line ends is one space, and `<text:s text:c="3"/>` is how three
 * real spaces are written. The reader collapses accordingly, so a file
 * pretty-printed by some tool does not grow gaps.
 *
 * Lists number per text:list unless the list says it continues the one
 * before (`text:continue-numbering` or `text:continue-list`); a nested list
 * without a style of its own uses its parent's.
 */
final class OdtReader
{
    private const string OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
    private const string TEXT   = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
    private const string TABLE  = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    private const string STYLE  = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';
    private const string DRAW   = 'urn:oasis:names:tc:opendocument:xmlns:drawing:1.0';
    private const string XLINK  = 'http://www.w3.org/1999/xlink';

    /** Text-namespace elements with nothing a reader of the page would see. */
    private const array SKIPPED = [
        'tracked-changes', 'sequence-decls', 'variable-decls', 'user-field-decls', 'note-body',
        'bookmark', 'bookmark-start', 'bookmark-end', 'change', 'change-start', 'change-end',
        'soft-page-break', 'reference-mark-start', 'reference-mark-end', 'alphabetical-index-mark',
        'toc-mark', 'index-title-template', 'table-of-content-source',
    ];

    /** Text-namespace elements that hold blocks of their own: sections and generated indexes. */
    private const array CONTAINERS = [
        'section', 'index-body', 'table-of-content', 'illustration-index', 'table-index',
        'object-index', 'user-index', 'alphabetical-index', 'bibliography',
    ];

    /** @var array<string, array{parent: ?string, props: array<string, string>}> */
    private array $styles = [];

    /** @var array<string, array<int, array{bullet: ?string, format: string, prefix: string, suffix: string, start: int, display: int}>> */
    private array $listStyles = [];

    /** @var array<string, array<int, int>> list style → level → current count */
    private array $counters = [];

    private int $blockCount = 0;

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
        $content = $this->load(Package::open($path));
        $text    = null;

        foreach ($content->getElementsByTagNameNS(self::OFFICE, 'text') as $candidate) {
            if ('body' === $candidate->parentNode?->localName) {
                $text = $candidate;

                break;
            }
        }

        if (null === $text) {
            throw new UnreadableDocument('No office:text body.');
        }

        return new TextDocument($this->blocksIn($text), $this->truncated);
    }

    // ── For OdpReader ───────────────────────────────────────────────────────
    //
    // A presentation's text boxes are ODF text — the same paragraphs, spans,
    // lists and tables, styled the same way — so the slide reader borrows
    // this reader rather than repeating it: load() reads the package's
    // styles, blocksIn() reads one element's blocks under the shared budget.

    /**
     * The package's content.xml, with the styles of both it and styles.xml
     * read.
     *
     * @throws UnreadableDocument
     */
    public function load(Package $package): \DOMDocument
    {
        $content = $package->xml('content.xml');

        $this->readStyles($package->optionalXml('styles.xml'));
        $this->readStyles($content);

        return $content;
    }

    /**
     * The blocks inside one element, counted against the budget: past it,
     * nothing more is returned and isTruncated() says so.
     *
     * @return list<Paragraph|Table|null>
     */
    public function blocksIn(DOMNode $parent): array
    {
        $blocks = [];

        foreach ($this->blocksOf($parent) as $block) {
            if (++$this->blockCount > $this->maxBlocks) {
                $this->truncated = true;

                break;
            }

            $blocks[] = $block;
        }

        return $blocks;
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    /** A style's property, through its parents — for OdpReader's page visibility. */
    public function styleProperty(?string $style, string $name): ?string
    {
        return $this->prop($style, $name);
    }

    // ── Styles ──────────────────────────────────────────────────────────────

    private function readStyles(?\DOMDocument $xml): void
    {
        if (null === $xml) {
            return;
        }

        foreach ($xml->getElementsByTagNameNS(self::STYLE, 'style') as $style) {
            $props = [];

            foreach ($style->childNodes as $group) {
                if (false === $group instanceof DOMElement) {
                    continue;
                }

                foreach ($group->attributes ?? [] as $attribute) {
                    $props[$attribute->localName] = $attribute->value;
                }
            }

            $parent = $style->getAttributeNS(self::STYLE, 'parent-style-name');

            $this->styles[$style->getAttributeNS(self::STYLE, 'name')] = [
                'parent' => '' === $parent ? null : $parent,
                'props'  => $props,
            ];
        }

        foreach ($xml->getElementsByTagNameNS(self::TEXT, 'list-style') as $listStyle) {
            $levels = [];

            foreach ($listStyle->childNodes as $level) {
                if (false === $level instanceof DOMElement) {
                    continue;
                }

                $start   = $level->getAttributeNS(self::TEXT, 'start-value');
                $display = $level->getAttributeNS(self::TEXT, 'display-levels');

                $levels[(int) $level->getAttributeNS(self::TEXT, 'level')] = [
                    'bullet'  => 'list-level-style-bullet' === $level->localName ? $level->getAttributeNS(self::TEXT, 'bullet-char') : null,
                    'format'  => $level->getAttributeNS(self::STYLE, 'num-format'),
                    'prefix'  => $level->getAttributeNS(self::STYLE, 'num-prefix'),
                    'suffix'  => $level->getAttributeNS(self::STYLE, 'num-suffix'),
                    'start'   => is_numeric($start) ? (int) $start : 1,
                    'display' => is_numeric($display) ? max(1, (int) $display) : 1,
                ];
            }

            $this->listStyles[$listStyle->getAttributeNS(self::STYLE, 'name')] = $levels;
        }
    }

    /** One property of a style, through its parents. Ten steps at most. */
    private function prop(?string $style, string $name): ?string
    {
        for ($depth = 0; null !== $style && '' !== $style && $depth < 10; ++$depth) {
            $entry = $this->styles[$style] ?? null;

            if (null === $entry) {
                return null;
            }

            if (true === isset($entry['props'][$name])) {
                return $entry['props'][$name];
            }

            $style = $entry['parent'];
        }

        return null;
    }

    /**
     * The run look a style gives, layered over the look it sits inside.
     *
     * @param array<string, mixed> $base
     *
     * @return array<string, mixed>
     */
    private function look(?string $style, array $base): array
    {
        if (null === $style || '' === $style) {
            return $base;
        }

        $weight    = $this->prop($style, 'font-weight');
        $italic    = $this->prop($style, 'font-style');
        $underline = $this->prop($style, 'text-underline-style');
        $strike    = $this->prop($style, 'text-line-through-style');
        $position  = $this->prop($style, 'text-position');
        $color     = $this->prop($style, 'color');
        $highlight = $this->prop($style, 'background-color');
        $size      = $this->prop($style, 'font-size');

        return [
            'bold'      => null !== $weight ? ('bold' === $weight || (is_numeric($weight) && (int) $weight >= 600)) : $base['bold'],
            'italic'    => null !== $italic ? ('italic' === $italic || 'oblique' === $italic) : $base['italic'],
            'underline' => null !== $underline ? 'none' !== $underline : $base['underline'],
            'strike'    => null !== $strike ? 'none' !== $strike : $base['strike'],
            'position'  => null !== $position ? $this->position($position) : $base['position'],
            'color'     => $color ?? $base['color'],
            'highlight' => null !== $highlight && 'transparent' !== $highlight ? $highlight : $base['highlight'],
            'href'      => $base['href'],
            'size'      => null !== $size && 1 === preg_match('/^([\d.]+)pt$/', $size, $m) ? (float) $m[1] : $base['size'],
        ];
    }

    /** `super 58%`, `sub`, `33% 58%`, `-33% 58%` → super, sub or null. */
    private function position(string $value): ?string
    {
        $first = strtok(trim($value), ' ');

        return match (true) {
            'super' === $first => 'super',
            'sub' === $first => 'sub',
            false !== $first && is_numeric(rtrim($first, '%')) && (float) $first > 0 => 'super',
            false !== $first && is_numeric(rtrim($first, '%')) && (float) $first < 0 => 'sub',
            default => null,
        };
    }

    // ── Blocks ──────────────────────────────────────────────────────────────

    /** @return iterable<Paragraph|Table|null> */
    private function blocksOf(DOMNode $parent): iterable
    {
        foreach ($parent->childNodes as $element) {
            if (false === $element instanceof DOMElement) {
                continue;
            }

            if (self::TABLE === $element->namespaceURI && 'table' === $element->localName) {
                yield $this->table($element);

                continue;
            }

            if (self::TEXT !== $element->namespaceURI) {
                continue;
            }

            if (true === in_array($element->localName, ['p', 'h'], true)) {
                yield from $this->paragraph($element, null, 0);
            } elseif ('list' === $element->localName) {
                yield from $this->listBlocks($element, null, 0);
            } elseif (true === in_array($element->localName, self::CONTAINERS, true)) {
                yield from $this->blocksOf($element);
            }
        }
    }

    /**
     * A text:list, flattened into paragraphs with their markers.
     *
     * @return iterable<Paragraph|Table|null>
     */
    private function listBlocks(DOMElement $list, ?string $inherited, int $level): iterable
    {
        $style = $list->getAttributeNS(self::TEXT, 'style-name');
        $style = '' === $style ? $inherited : $style;
        $key   = (string) $style;

        $continues = 'true' === $list->getAttributeNS(self::TEXT, 'continue-numbering')
            || '' !== $list->getAttributeNS(self::TEXT, 'continue-list');

        if (0 === $level && false === $continues) {
            unset($this->counters[$key]);
        }

        foreach ($list->childNodes as $item) {
            if (false === $item instanceof DOMElement || self::TEXT !== $item->namespaceURI) {
                continue;
            }

            $header = 'list-header' === $item->localName;

            if (false === $header && 'list-item' !== $item->localName) {
                continue;
            }

            $first = true;

            foreach ($item->childNodes as $child) {
                if (false === $child instanceof DOMElement) {
                    continue;
                }

                if (self::TEXT === $child->namespaceURI && 'list' === $child->localName) {
                    yield from $this->listBlocks($child, $style, $level + 1);

                    continue;
                }

                if (self::TEXT === $child->namespaceURI && true === in_array($child->localName, ['p', 'h'], true)) {
                    // The marker goes on an item's first paragraph only; the
                    // rest of the item is indented under it without one.
                    $marker = true === $first && false === $header ? $this->marker($key, $level, $item) : null;
                    $first  = false;

                    yield from $this->paragraph($child, $marker, $level + 1, true);

                    continue;
                }

                if (self::TABLE === $child->namespaceURI && 'table' === $child->localName) {
                    yield $this->table($child);
                }
            }
        }
    }

    private function marker(string $style, int $level, DOMElement $item): ?string
    {
        $levels = $this->listStyles[$style] ?? [];
        $def    = $levels[$level + 1] ?? ['bullet' => '•', 'format' => '', 'prefix' => '', 'suffix' => '', 'start' => 1, 'display' => 1];

        if (null !== $def['bullet']) {
            return ListNumbering::bullet($def['bullet']);
        }

        if ('' === $def['format']) {
            return null;
        }

        $counts = $this->counters[$style] ?? [];

        foreach (array_keys($counts) as $deeper) {
            if ($deeper > $level) {
                unset($counts[$deeper]);
            }
        }

        $override = $item->getAttributeNS(self::TEXT, 'start-value');
        $counts[$level] = is_numeric($override)
            ? (int) $override
            : (true === isset($counts[$level]) ? $counts[$level] + 1 : $def['start']);
        $this->counters[$style] = $counts;

        $parts = [];

        for ($at = max(0, $level - $def['display'] + 1); $at <= $level; ++$at) {
            $parts[] = ListNumbering::format($counts[$at] ?? 1, $levels[$at + 1]['format'] ?? $def['format']);
        }

        return $def['prefix'] . implode('.', $parts) . $def['suffix'];
    }

    /** @return iterable<Paragraph|Table|null> */
    private function paragraph(DOMElement $p, ?string $marker, int $level, bool $inList = false): iterable
    {
        $style = $p->getAttributeNS(self::TEXT, 'style-name');

        if ('page' === $this->prop($style, 'break-before')) {
            yield null;
        }

        $heading = 0;

        if ('h' === $p->localName) {
            $outline = $p->getAttributeNS(self::TEXT, 'outline-level');
            $heading = is_numeric($outline) ? max(1, min(6, (int) $outline)) : 1;
        }

        $base = $this->look($style, [
            'bold' => false, 'italic' => false, 'underline' => false, 'strike' => false,
            'position' => null, 'color' => null, 'highlight' => null, 'href' => null, 'size' => 12.0,
        ]);

        $runs           = new Runs();
        $extras         = [];
        $this->smallest = null;
        $this->inline($p, $runs, $base, $extras);
        $trimmed        = $this->trimmed($runs);

        if (0 === $heading && null === $marker) {
            $heading = ListNumbering::headingBySize($this->smallest, mb_strlen(trim(implode('', array_map(static fn (Run $r): string => $r->text, $trimmed)))));
        }

        yield new Paragraph(
            $trimmed,
            $heading,
            $marker,
            true === $inList ? max(0, $level - 1) : 0,
            $this->alignment($this->prop($style, 'text-align')),
        );

        if ('page' === $this->prop($style, 'break-after')) {
            yield null;
        }

        yield from $extras;
    }

    /**
     * @param array<string, mixed>       $look
     * @param list<Paragraph|Table|null> $extras
     */
    private function inline(DOMNode $parent, Runs $runs, array $look, array &$extras): void
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                if ('' !== trim($node->data)) {
                    $this->smallest = min($this->smallest ?? INF, (float) $look['size']);
                }

                $runs->add($this->run((string) preg_replace('/[ \t\r\n]+/', ' ', $node->data), $look));

                continue;
            }

            if (false === $node instanceof DOMElement) {
                continue;
            }

            if (self::DRAW === $node->namespaceURI) {
                $this->frame($node, $runs, $extras);

                continue;
            }

            if (self::TEXT !== $node->namespaceURI || true === in_array($node->localName, self::SKIPPED, true)) {
                continue;
            }

            switch ($node->localName) {
                case 's':
                    $count = $node->getAttributeNS(self::TEXT, 'c');
                    $runs->add($this->run(str_repeat(' ', is_numeric($count) ? max(1, min(200, (int) $count)) : 1), $look));

                    break;

                case 'tab':
                    $runs->add($this->run("\t", $look));

                    break;

                case 'line-break':
                    $runs->add($this->run("\n", $look));

                    break;

                case 'span':
                    $this->inline($node, $runs, $this->look($node->getAttributeNS(self::TEXT, 'style-name'), $look), $extras);

                    break;

                case 'a':
                    $this->inline($node, $runs, ['href' => $node->getAttributeNS(self::XLINK, 'href')] + $this->look($node->getAttributeNS(self::TEXT, 'style-name'), $look), $extras);

                    break;

                default:
                    // Fields (a date, a page number, a cross-reference) and
                    // note citations: their text is what the page showed.
                    $this->inline($node, $runs, $look, $extras);
            }
        }
    }

    /**
     * A draw:frame and what it holds: a picture inside the package, or a text
     * box whose paragraphs follow the one anchoring it. Other drawing
     * elements (shapes, groups) are searched for the same two.
     *
     * @param list<Paragraph|Table|null> $extras
     */
    private function frame(DOMElement $element, Runs $runs, array &$extras): void
    {
        if ('image' === $element->localName) {
            $href = $element->getAttributeNS(self::XLINK, 'href');

            if ('' !== $href && false === str_contains($href, ':') && true === DocumentImages::isDrawable($href)) {
                $runs->add(new Run('', image: Package::resolve('', $href)));
            }

            return;
        }

        if ('text-box' === $element->localName) {
            foreach ($this->blocksOf($element) as $block) {
                $extras[] = $block;
            }

            return;
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && self::DRAW === $child->namespaceURI) {
                // A frame often holds the same picture twice — the image and
                // a replacement rendering of it — so only the first is used.
                if ('image' === $child->localName && 'frame' === $element->localName && $child !== $this->firstImage($element)) {
                    continue;
                }

                $this->frame($child, $runs, $extras);
            }
        }
    }

    private function firstImage(DOMElement $frame): ?DOMElement
    {
        foreach ($frame->childNodes as $child) {
            if ($child instanceof DOMElement && self::DRAW === $child->namespaceURI && 'image' === $child->localName) {
                return $child;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $look */
    private function run(string $text, array $look): Run
    {
        return new Run(
            $text,
            (bool) $look['bold'],
            (bool) $look['italic'],
            (bool) $look['underline'],
            (bool) $look['strike'],
            $look['position'],
            $look['color'],
            $look['highlight'],
            $look['href'],
        );
    }

    /**
     * The runs without the space collapsing leaves at either end of the
     * paragraph — the indentation of a pretty-printed file.
     *
     * @return list<Run>
     */
    private function trimmed(Runs $runs): array
    {
        $all = $runs->all();

        if ([] === $all) {
            return [];
        }

        $first = $all[0];
        $last  = array_key_last($all);

        if (null === $first->image && ' ' === ($first->text[0] ?? '')) {
            $all[0] = $this->retext($first, ltrim($first->text, ' '));
        }

        if (null === $all[$last]->image && str_ends_with($all[$last]->text, ' ')) {
            $all[$last] = $this->retext($all[$last], rtrim($all[$last]->text, ' '));
        }

        return array_values(array_filter($all, static fn (Run $run): bool => '' !== $run->text || null !== $run->image));
    }

    private function retext(Run $run, string $text): Run
    {
        return new Run($text, $run->bold, $run->italic, $run->underline, $run->strike, $run->position, $run->color, $run->highlight, $run->href);
    }

    private function alignment(?string $value): ?string
    {
        return match ($value) {
            'center'       => 'center',
            'end', 'right' => 'right',
            'justify'      => 'justify',
            default        => null,
        };
    }

    // ── Tables ──────────────────────────────────────────────────────────────

    private function table(DOMElement $table): Table
    {
        $rows = [];

        foreach ($this->rowsOf($table) as $row) {
            $cells = [];

            foreach ($row->childNodes as $cell) {
                if (false === $cell instanceof DOMElement || self::TABLE !== $cell->namespaceURI || 'table-cell' !== $cell->localName) {
                    continue;
                }

                $repeat  = $cell->getAttributeNS(self::TABLE, 'number-columns-repeated');
                $colspan = $cell->getAttributeNS(self::TABLE, 'number-columns-spanned');
                $rowspan = $cell->getAttributeNS(self::TABLE, 'number-rows-spanned');
                $blocks  = array_values(array_filter(iterator_to_array($this->blocksOf($cell), false), static fn ($b): bool => null !== $b));
                $fill    = $this->prop($cell->getAttributeNS(self::TABLE, 'style-name'), 'background-color');

                // A text table repeats only to fill empty columns; ten is
                // more than any real one needs.
                for ($i = 0, $n = is_numeric($repeat) ? min(10, max(1, (int) $repeat)) : 1; $i < $n; ++$i) {
                    $cells[] = new TableCell(
                        $blocks,
                        is_numeric($colspan) ? max(1, (int) $colspan) : 1,
                        is_numeric($rowspan) ? max(1, (int) $rowspan) : 1,
                        Run::colour($fill),
                    );
                }
            }

            $rows[] = $cells;
        }

        return new Table($rows);
    }

    /** @return iterable<DOMElement> rows, including those inside header and row groups */
    private function rowsOf(DOMElement $parent): iterable
    {
        foreach ($parent->childNodes as $child) {
            if (false === $child instanceof DOMElement || self::TABLE !== $child->namespaceURI) {
                continue;
            }

            if ('table-row' === $child->localName) {
                yield $child;
            } elseif (true === in_array($child->localName, ['table-header-rows', 'table-rows', 'table-row-group'], true)) {
                yield from $this->rowsOf($child);
            }
        }
    }
}
