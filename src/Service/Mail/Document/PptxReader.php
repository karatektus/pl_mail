<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Run;
use App\Domain\DTO\Mail\Document\Slide;
use App\Domain\DTO\Mail\Document\SlideDeck;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\DTO\Mail\Document\TableCell;
use DOMElement;

/**
 * A PowerPoint presentation (.pptx) read as text, slide by slide.
 *
 * WHAT A SLIDE BECOMES
 * ────────────────────
 * The title placeholder's text as the slide's title; then every other shape
 * in the order the slide stacks them — text boxes and placeholders as
 * paragraphs, tables as tables, pictures as pictures — and the speaker
 * notes. Run formatting (bold, italic, underline, strike, super- and
 * subscript, a colour given as RGB, links) comes through as in DocxReader.
 *
 * Positions, sizes, themes, backgrounds, animation and transitions do not:
 * this is the text of the slides, not a rendering of them. Charts, SmartArt
 * and embedded media are left out. Hidden slides are skipped, as in a
 * slide show. The date, footer and slide-number placeholders are skipped
 * on every slide, where they would only repeat.
 *
 * BULLETS
 * ───────
 * Whether a paragraph has a bullet is usually decided by the slide master,
 * which this reader does not follow. The rule used instead is the master's
 * own default: text in a body placeholder is bulleted, text anywhere else is
 * not — unless the paragraph says otherwise with `buNone`, `buChar` or
 * `buAutoNum`, which are honoured everywhere.
 */
final class PptxReader
{
    private const string P = 'http://schemas.openxmlformats.org/presentationml/2006/main';
    private const string A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const string R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const array MAIN_DOCUMENT = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument',
        'http://purl.oclc.org/ooxml/officeDocument/relationships/officeDocument',
    ];

    /** Placeholders that repeat on every slide and say nothing about it. */
    private const array SKIPPED_PLACEHOLDERS = ['dt', 'ftr', 'sldNum', 'hdr', 'sldImg'];

    /** The most slides shown; a deck past it says it shows the start. */
    private const int MAX_SLIDES = 300;

    /** @var array<string, array{target: string, external: bool, type: string}> the current slide's */
    private array $relationships = [];

    private int $blockCount = 0;

    private bool $truncated = false;

    public function __construct(
        private readonly int $maxBlocks,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path): SlideDeck
    {
        $package      = Package::open($path);
        $presentation = $this->presentationPart($package);
        $rels         = $package->relationships($presentation);
        $slides       = [];
        $number       = 0;

        foreach ($package->xml($presentation)->getElementsByTagNameNS(self::P, 'sldId') as $id) {
            $target = $rels[$id->getAttributeNS(self::R, 'id')]['target'] ?? null;

            if (null === $target || false === $package->has($target)) {
                continue;
            }

            ++$number;

            if (count($slides) >= self::MAX_SLIDES || $this->blockCount >= $this->maxBlocks) {
                $this->truncated = true;

                break;
            }

            $slide = $this->slide($package, $target, $number);

            if (null !== $slide) {
                $slides[] = $slide;
            }
        }

        return new SlideDeck($slides, $this->truncated);
    }

    private function presentationPart(Package $package): string
    {
        $rels = $package->optionalXml('_rels/.rels');

        foreach ($rels?->getElementsByTagName('Relationship') ?? [] as $relationship) {
            if (true === in_array($relationship->getAttribute('Type'), self::MAIN_DOCUMENT, true)) {
                return Package::resolve('', $relationship->getAttribute('Target'));
            }
        }

        if (true === $package->has('ppt/presentation.xml')) {
            return 'ppt/presentation.xml';
        }

        throw new UnreadableDocument('No presentation part.');
    }

    /** One slide, or null for a hidden one. */
    private function slide(Package $package, string $part, int $number): ?Slide
    {
        $xml = $package->xml($part);
        $sld = $xml->documentElement;

        if (null === $sld || '0' === $sld->getAttribute('show')) {
            return null;
        }

        $this->relationships = $package->relationships($part);
        $tree                = $xml->getElementsByTagNameNS(self::P, 'spTree')->item(0);
        $title               = [];
        $blocks              = [];

        if (null !== $tree) {
            $this->shapes($tree, $title, $blocks);
        }

        $this->blockCount += count($title) + count($blocks);

        $notes = [];

        foreach ($this->relationships as $relationship) {
            if (str_ends_with($relationship['type'], '/notesSlide') && false === $relationship['external'] && $package->has($relationship['target'])) {
                $notes = $this->notes($package, $relationship['target']);

                // The notes have relationships of their own; the slide's are
                // not needed past this point.
                break;
            }
        }

        return new Slide($number, $title, $blocks, $notes);
    }

    /**
     * The shapes of a tree, in stacking order, into the slide's title and
     * blocks. Groups are read through.
     *
     * @param list<Paragraph>       $title
     * @param list<Paragraph|Table> $blocks
     */
    private function shapes(DOMElement $tree, array &$title, array &$blocks): void
    {
        foreach ($tree->childNodes as $shape) {
            if (false === $shape instanceof DOMElement) {
                continue;
            }

            // mc:AlternateContent: the Choice, as in DocxReader::alternate().
            if ('AlternateContent' === $shape->localName) {
                foreach ($shape->childNodes as $choice) {
                    if ($choice instanceof DOMElement && 'Choice' === $choice->localName) {
                        $this->shapes($choice, $title, $blocks);

                        break;
                    }
                }

                continue;
            }

            if (self::P !== $shape->namespaceURI) {
                continue;
            }

            switch ($shape->localName) {
                case 'grpSp':
                    $this->shapes($shape, $title, $blocks);

                    break;

                case 'sp':
                    $placeholder = $this->placeholder($shape);

                    if (null !== $placeholder && true === in_array($placeholder, self::SKIPPED_PLACEHOLDERS, true)) {
                        break;
                    }

                    $body = $this->first($shape, self::P, 'txBody');

                    if (null === $body) {
                        break;
                    }

                    $paragraphs = $this->paragraphs($body, 'body' === $placeholder);

                    if ('title' === $placeholder || 'ctrTitle' === $placeholder) {
                        array_push($title, ...$paragraphs);
                    } else {
                        array_push($blocks, ...$paragraphs);
                    }

                    break;

                case 'graphicFrame':
                    $table = $shape->getElementsByTagNameNS(self::A, 'tbl')->item(0);

                    if (null !== $table) {
                        $blocks[] = $this->table($table);
                    }

                    break;

                case 'pic':
                    $blip  = $shape->getElementsByTagNameNS(self::A, 'blip')->item(0);
                    $image = null !== $blip ? $this->image($blip->getAttributeNS(self::R, 'embed')) : null;

                    if (null !== $image) {
                        $blocks[] = new Paragraph([new Run('', image: $image)]);
                    }

                    break;
            }
        }
    }

    /**
     * A shape's placeholder kind: its `type`, "body" for a placeholder with
     * none (PowerPoint's content placeholder), or null for a shape that is
     * no placeholder at all.
     */
    private function placeholder(DOMElement $shape): ?string
    {
        $ph = $shape->getElementsByTagNameNS(self::P, 'ph')->item(0);

        if (null === $ph) {
            return null;
        }

        $type = $ph->getAttribute('type');

        return match ($type) {
            '', 'obj' => 'body',
            default   => $type,
        };
    }

    /**
     * A text body's paragraphs, empty ones left out (a slide's spacing is
     * not this view's business).
     *
     * @return list<Paragraph>
     */
    private function paragraphs(DOMElement $body, bool $bulleted): array
    {
        $paragraphs = [];
        /** @var array<int, int> $counters level → current count */
        $counters = [];

        foreach ($body->childNodes as $p) {
            if (false === $p instanceof DOMElement || 'p' !== $p->localName) {
                continue;
            }

            $pPr   = $this->first($p, self::A, 'pPr');
            $level = null !== $pPr ? max(0, min(8, (int) $pPr->getAttribute('lvl'))) : 0;
            $runs  = new Runs();

            foreach ($p->childNodes as $child) {
                if (false === $child instanceof DOMElement) {
                    continue;
                }

                if ('r' === $child->localName || 'fld' === $child->localName) {
                    $runs->add($this->run($child));
                } elseif ('br' === $child->localName) {
                    $runs->add(new Run("\n"));
                }
            }

            if (true === $runs->isEmpty() || '' === trim(implode('', array_map(static fn (Run $r): string => $r->text, $runs->all())))) {
                continue;
            }

            foreach (array_keys($counters) as $deeper) {
                if ($deeper > $level) {
                    unset($counters[$deeper]);
                }
            }

            $paragraphs[] = new Paragraph(
                $runs->all(),
                0,
                $this->marker($pPr, $bulleted, $level, $counters),
                $level,
                match ($pPr?->getAttribute('algn')) {
                    'ctr'          => 'center',
                    'r'            => 'right',
                    'just', 'dist' => 'justify',
                    default        => null,
                },
            );
        }

        return $paragraphs;
    }

    /** @param array<int, int> $counters */
    private function marker(?DOMElement $pPr, bool $bulleted, int $level, array &$counters): ?string
    {
        if (null !== $pPr && null !== $this->first($pPr, self::A, 'buNone')) {
            return null;
        }

        $autoNum = null !== $pPr ? $this->first($pPr, self::A, 'buAutoNum') : null;

        if (null !== $autoNum) {
            $start            = (int) ($autoNum->getAttribute('startAt') ?: 1);
            $counters[$level] = true === isset($counters[$level]) ? $counters[$level] + 1 : $start;

            return self::autoNumber($autoNum->getAttribute('type'), $counters[$level]);
        }

        $char = null !== $pPr ? $this->first($pPr, self::A, 'buChar') : null;

        if (null !== $char) {
            return ListNumbering::bullet($char->getAttribute('char'));
        }

        return true === $bulleted ? ($level > 0 ? '–' : '•') : null;
    }

    /** `arabicPeriod` → "3.", `alphaLcParenR` → "c)", `romanUcParenBoth` → "(III)". */
    private static function autoNumber(string $type, int $value): string
    {
        $format = match (true) {
            str_starts_with($type, 'alphaLc') => 'a',
            str_starts_with($type, 'alphaUc') => 'A',
            str_starts_with($type, 'romanLc') => 'i',
            str_starts_with($type, 'romanUc') => 'I',
            default                           => '1',
        };
        $number = ListNumbering::format($value, $format);

        return match (true) {
            str_ends_with($type, 'ParenBoth') => '(' . $number . ')',
            str_ends_with($type, 'ParenR')    => $number . ')',
            str_ends_with($type, 'Plain')     => $number,
            default                           => $number . '.',
        };
    }

    private function run(DOMElement $r): Run
    {
        $rPr  = $this->first($r, self::A, 'rPr');
        $text = (string) $this->first($r, self::A, 't')?->textContent;

        if (null === $rPr) {
            return new Run($text);
        }

        $baseline = (int) $rPr->getAttribute('baseline');
        $fill     = $this->first($rPr, self::A, 'solidFill');
        $rgb      = null !== $fill ? $this->first($fill, self::A, 'srgbClr')?->getAttribute('val') : null;
        $link     = $this->first($rPr, self::A, 'hlinkClick')?->getAttributeNS(self::R, 'id');
        $target   = null !== $link ? ($this->relationships[$link] ?? null) : null;

        return new Run(
            $text,
            '1' === $rPr->getAttribute('b') || 'true' === $rPr->getAttribute('b'),
            '1' === $rPr->getAttribute('i') || 'true' === $rPr->getAttribute('i'),
            '' !== $rPr->getAttribute('u') && 'none' !== $rPr->getAttribute('u'),
            '' !== $rPr->getAttribute('strike') && 'noStrike' !== $rPr->getAttribute('strike'),
            match (true) {
                $baseline > 0 => 'super',
                $baseline < 0 => 'sub',
                default       => null,
            },
            $rgb,
            null,
            true === ($target['external'] ?? false) ? $target['target'] : null,
        );
    }

    /**
     * A DrawingML table. A cell another spans over (`hMerge`, `vMerge`) is
     * left out, as in HTML.
     */
    private function table(DOMElement $tbl): Table
    {
        $rows = [];

        foreach ($tbl->childNodes as $tr) {
            if (false === $tr instanceof DOMElement || 'tr' !== $tr->localName) {
                continue;
            }

            $cells = [];

            foreach ($tr->childNodes as $tc) {
                if (false === $tc instanceof DOMElement || 'tc' !== $tc->localName) {
                    continue;
                }

                if ('1' === $tc->getAttribute('hMerge') || '1' === $tc->getAttribute('vMerge')) {
                    continue;
                }

                $body = $this->first($tc, self::A, 'txBody');
                $tcPr = $this->first($tc, self::A, 'tcPr');
                $fill = null !== $tcPr ? $this->first($tcPr, self::A, 'solidFill') : null;

                $cells[] = new TableCell(
                    null !== $body ? $this->paragraphs($body, false) : [],
                    max(1, (int) ($tc->getAttribute('gridSpan') ?: 1)),
                    max(1, (int) ($tc->getAttribute('rowSpan') ?: 1)),
                    null !== $fill ? Run::colour($this->first($fill, self::A, 'srgbClr')?->getAttribute('val')) : null,
                );
            }

            $rows[] = $cells;
        }

        return new Table($rows);
    }

    private function image(string $id): ?string
    {
        $relationship = $this->relationships[$id] ?? null;

        if (null === $relationship || true === $relationship['external'] || false === DocumentImages::isDrawable($relationship['target'])) {
            return null;
        }

        return $relationship['target'];
    }

    /**
     * A notes slide's text: its body placeholder, which is the notes; the
     * other shape on it is a picture of the slide.
     *
     * @return list<Paragraph>
     */
    private function notes(Package $package, string $part): array
    {
        $notes = [];

        foreach ($package->xml($part)->getElementsByTagNameNS(self::P, 'sp') as $shape) {
            if ('body' !== $this->placeholder($shape)) {
                continue;
            }

            $body = $this->first($shape, self::P, 'txBody');

            if (null !== $body) {
                array_push($notes, ...$this->paragraphs($body, false));
            }
        }

        return $notes;
    }

    private function first(DOMElement $parent, string $namespace, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $namespace === $child->namespaceURI && $name === $child->localName) {
                return $child;
            }
        }

        return null;
    }
}
