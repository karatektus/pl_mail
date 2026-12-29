<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * A presentation, slide by slide, as text. Not a rendering of the slides:
 * layout, themes and animation are the presentation program's, and what a
 * reader of a mail wants first is what the slides say.
 */
final readonly class SlideDeck implements DocumentPreview
{
    /** @param list<Slide> $slides */
    public function __construct(
        public array $slides,
        public bool  $truncated = false,
    ) {
    }

    public function kind(): string
    {
        return self::SLIDES;
    }
}
