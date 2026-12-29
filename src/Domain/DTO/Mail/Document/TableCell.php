<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * One cell of a Table. A cell that a span above or beside it covers is not
 * in the row at all, as in HTML, so a row can be shorter than its neighbours.
 */
final readonly class TableCell
{
    /** @param list<Paragraph|Table> $blocks */
    public function __construct(
        public array   $blocks,
        public int     $colspan = 1,
        public int     $rowspan = 1,
        public ?string $fill = null,
    ) {
    }
}
