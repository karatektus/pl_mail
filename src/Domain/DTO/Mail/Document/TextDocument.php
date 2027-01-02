<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * A word-processor document as the viewer shows it: a page of blocks.
 *
 * A page break is a Paragraph-sized `null` in the list rather than a class of
 * its own; the template draws a rule for it.
 */
final readonly class TextDocument implements DocumentPreview
{
    /** @param list<Paragraph|Table|null> $blocks */
    public function __construct(
        public array $blocks,
        public bool  $truncated = false,
    ) {
    }

    public function kind(): string
    {
        return self::DOCUMENT;
    }
}
