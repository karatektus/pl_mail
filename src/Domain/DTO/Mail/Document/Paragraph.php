<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * One paragraph of running text: a heading, a list item or body text.
 *
 * A list item carries its marker as text ("•", "3.", "b)") rather than being
 * nested into `<ol>` and `<ul>` elements. The formats number lists by
 * definitions that restart, continue across interruptions and skip levels,
 * none of which HTML's lists can express; worked out by the reader and
 * written down, the number is the one the author saw.
 */
final readonly class Paragraph
{
    public const string BODY = 'p';

    /**
     * @param list<Run> $runs
     * @param int       $heading 1–6, or 0 for body text
     * @param int       $level   the list depth, 0 for the outermost
     * @param ?string   $align   'left', 'center', 'right', 'justify' or null
     */
    public function __construct(
        public array   $runs,
        public int     $heading = 0,
        public ?string $marker = null,
        public int     $level = 0,
        public ?string $align = null,
    ) {
    }

    public function isEmpty(): bool
    {
        foreach ($this->runs as $run) {
            if ('' !== $run->text || null !== $run->image) {
                return false;
            }
        }

        return null === $this->marker;
    }
}
