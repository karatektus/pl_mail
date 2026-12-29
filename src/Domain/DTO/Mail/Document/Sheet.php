<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * One sheet of a workbook, cut down to what the viewer draws.
 *
 * `rows` is keyed by the row's number in the spreadsheet and each row by the
 * column's index from 0, so a sheet whose data starts at row 40 or skips a
 * hidden column still shows the numbers and letters the author saw.
 * `columns` lists the column indexes drawn, in order, with their width in
 * characters where the file gave one.
 */
final readonly class Sheet
{
    /**
     * @param array<int, array<int, SheetCell>> $rows
     * @param array<int, ?float>                $columns
     */
    public function __construct(
        public string $name,
        public array  $rows,
        public array  $columns,
        public bool   $truncated = false,
    ) {
    }

    /** "A", "Z", "AA" … for a column index from 0. */
    public static function columnLetter(int $index): string
    {
        $letters = '';

        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + (($n - 1) % 26)) . $letters;
        }

        return $letters;
    }

    /** columnLetter(), for the template, which cannot call a static method. */
    public function letter(int $index): string
    {
        return self::columnLetter($index);
    }

    /**
     * The row numbers to draw: every row from the first with anything in it
     * to the last, the empty ones between included, as the sheet has them.
     *
     * @return list<int>
     */
    public function rowNumbers(): array
    {
        return [] === $this->rows ? [] : range(min(array_keys($this->rows)), max(array_keys($this->rows)));
    }

    public function isEmpty(): bool
    {
        return [] === $this->rows;
    }
}
