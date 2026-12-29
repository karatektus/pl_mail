<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * One slide of a presentation as the viewer shows it: its title, the rest of
 * its text, tables and pictures in the order the slide stacks them, and the
 * speaker notes, if any.
 */
final readonly class Slide
{
    /**
     * @param list<Paragraph>       $title
     * @param list<Paragraph|Table> $blocks
     * @param list<Paragraph|Table> $notes
     */
    public function __construct(
        public int   $number,
        public array $title,
        public array $blocks,
        public array $notes = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->title && [] === $this->blocks;
    }
}
