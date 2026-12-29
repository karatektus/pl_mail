<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * A table inside running text. Cells hold blocks — paragraphs, and tables of
 * their own — because a Word table cell is a little document.
 */
final readonly class Table
{
    /** @param list<list<TableCell>> $rows */
    public function __construct(
        public array $rows,
    ) {
    }
}
