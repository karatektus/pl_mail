<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Run;
use App\Domain\DTO\Mail\Document\Slide;
use App\Domain\DTO\Mail\Document\SlideDeck;
use App\Domain\DTO\Mail\Document\Table;
use DOMElement;

/**
 * An OpenDocument presentation (.odp — LibreOffice Impress, Keynote's ODF
 * export) read as text, slide by slide. PptxReader's sibling: it shows and
 * leaves out the same things, for the same reasons.
 *
 * A slide is a `draw:page`; its shapes are `draw:frame`s whose
 * `presentation:class` says what they are (title, outline, subtitle, notes,
 * a picture, a table). The text inside a frame is ordinary ODF text, so it
 * is read by OdtReader, borrowed whole: the same styles, lists and tables.
 * A page whose style hides it is skipped.
 */
final class OdpReader
{
    private const string OFFICE       = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
    private const string DRAW         = 'urn:oasis:names:tc:opendocument:xmlns:drawing:1.0';
    private const string PRESENTATION = 'urn:oasis:names:tc:opendocument:xmlns:presentation:1.0';
    private const string TABLE        = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    private const string TEXT         = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
    private const string XLINK        = 'http://www.w3.org/1999/xlink';

    /** Frames that repeat on every slide; see PptxReader. */
    private const array SKIPPED_CLASSES = ['footer', 'date-time', 'page-number', 'header', 'handout'];

    private const int MAX_SLIDES = 300;

    private OdtReader $text;

    public function __construct(int $maxBlocks)
    {
        $this->text = new OdtReader($maxBlocks);
    }

    /** @throws UnreadableDocument */
    public function read(string $path): SlideDeck
    {
        $content = $this->text->load(Package::open($path));
        $body    = $content->getElementsByTagNameNS(self::OFFICE, 'presentation')->item(0);

        if (null === $body) {
            throw new UnreadableDocument('No office:presentation body.');
        }

        $slides    = [];
        $number    = 0;
        $truncated = false;

        foreach ($body->childNodes as $page) {
            if (false === $page instanceof DOMElement || self::DRAW !== $page->namespaceURI || 'page' !== $page->localName) {
                continue;
            }

            ++$number;

            if ('hidden' === $this->text->styleProperty($page->getAttributeNS(self::DRAW, 'style-name'), 'visibility')) {
                continue;
            }

            if (count($slides) >= self::MAX_SLIDES || true === $this->text->isTruncated()) {
                $truncated = true;

                break;
            }

            $slides[] = $this->slide($page, $number);
        }

        return new SlideDeck($slides, $truncated || $this->text->isTruncated());
    }

    private function slide(DOMElement $page, int $number): Slide
    {
        $title  = [];
        $blocks = [];
        $notes  = [];

        $this->shapes($page, $title, $blocks);

        foreach ($page->childNodes as $child) {
            if ($child instanceof DOMElement && self::PRESENTATION === $child->namespaceURI && 'notes' === $child->localName) {
                $ignored = [];
                $this->shapes($child, $ignored, $notes, true);
            }
        }

        return new Slide($number, $title, $blocks, $notes);
    }

    /**
     * @param list<Paragraph>       $title
     * @param list<Paragraph|Table> $blocks
     */
    private function shapes(DOMElement $parent, array &$title, array &$blocks, bool $notesOnly = false): void
    {
        foreach ($parent->childNodes as $shape) {
            if (false === $shape instanceof DOMElement || self::DRAW !== $shape->namespaceURI) {
                continue;
            }

            if ('g' === $shape->localName) {
                $this->shapes($shape, $title, $blocks, $notesOnly);

                continue;
            }

            $class = $shape->getAttributeNS(self::PRESENTATION, 'class');

            // On a notes page the only text worth reading is the notes; the
            // other frame is a thumbnail of the slide.
            if (true === in_array($class, self::SKIPPED_CLASSES, true) || (true === $notesOnly && 'notes' !== $class)) {
                continue;
            }

            if ('frame' !== $shape->localName) {
                // A rectangle, ellipse or custom shape with text typed into it.
                array_push($blocks, ...$this->content($shape));

                continue;
            }

            $read = $this->frame($shape);

            if ('title' === $class) {
                array_push($title, ...array_values(array_filter($read, static fn ($b) => $b instanceof Paragraph)));
            } else {
                array_push($blocks, ...$read);
            }
        }
    }

    /**
     * What a frame holds: a text box's blocks, a table, or the first picture
     * (a frame often carries the picture and a fallback rendering of it).
     *
     * @return list<Paragraph|Table>
     */
    private function frame(DOMElement $frame): array
    {
        foreach ($frame->childNodes as $child) {
            if (false === $child instanceof DOMElement) {
                continue;
            }

            if (self::DRAW === $child->namespaceURI && 'text-box' === $child->localName) {
                return $this->content($child);
            }

            if (self::TABLE === $child->namespaceURI && 'table' === $child->localName) {
                return $this->content($frame);
            }

            if (self::DRAW === $child->namespaceURI && 'image' === $child->localName) {
                $href = $child->getAttributeNS(self::XLINK, 'href');

                if ('' !== $href && false === str_contains($href, ':') && true === DocumentImages::isDrawable($href)) {
                    return [new Paragraph([new Run('', image: Package::resolve('', $href))])];
                }

                // A picture in a format no browser draws, or an object: its
                // text, if the frame has any, is in a sibling text box.
            }
        }

        return [];
    }

    /**
     * An element's blocks through OdtReader, page breaks and empty
     * paragraphs left out — a slide has no pages, and its spacing is not
     * this view's business.
     *
     * @return list<Paragraph|Table>
     */
    private function content(DOMElement $element): array
    {
        $hasText = false;

        foreach ($element->getElementsByTagNameNS(self::TEXT, '*') as $ignored) {
            $hasText = true;

            break;
        }

        if (false === $hasText && 0 === $element->getElementsByTagNameNS(self::TABLE, 'table')->length) {
            return [];
        }

        return array_values(array_filter(
            $this->text->blocksIn($element),
            static fn ($block): bool => $block instanceof Table || ($block instanceof Paragraph && false === $block->isEmpty()),
        ));
    }
}
