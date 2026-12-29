<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Sheet;
use App\Domain\DTO\Mail\Document\SheetCell;
use App\Domain\DTO\Mail\Document\Workbook;

/**
 * A CSV or TSV file shown as a one-sheet workbook.
 *
 * The separator is found, not assumed: German Excel writes `;` because `,` is
 * its decimal mark, a .tsv uses tabs, and plenty of exports use `|`. The
 * candidate that splits the first lines into the most columns, consistently,
 * wins (separator()). Quoting is RFC 4180's, which is what str_getcsv()
 * reads — with the escape character switched off, so a backslash is just a
 * backslash, as it is to Excel.
 *
 * A cell that looks like a number is right-aligned and otherwise left as
 * written. Nothing is reformatted: the file IS the formatting, and a CSV of
 * account numbers would be ruined by a reader that "helpfully" turned
 * 0049123 into 49123.
 */
final class CsvReader
{
    private const array SEPARATORS = [',', ';', "\t", '|'];

    public function __construct(
        private readonly int $maxRows,
        private readonly int $maxColumns,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path, ?string $contentType, ?string $filename): Workbook
    {
        ['text' => $text, 'truncated' => $truncated] = TextFile::read($path, $contentType);

        $lines     = $this->records($text);
        $separator = $this->separator(array_slice($lines, 0, 20), $filename);
        $rows      = [];
        $width     = 0;

        foreach ($lines as $index => $line) {
            if ($index >= $this->maxRows) {
                $truncated = true;

                break;
            }

            $cells = str_getcsv($line, $separator, '"', '');

            if (count($cells) > $this->maxColumns) {
                $truncated = true;
                $cells     = array_slice($cells, 0, $this->maxColumns);
            }

            $row = [];

            foreach ($cells as $column => $value) {
                $value = (string) $value;

                if ('' !== $value) {
                    $row[$column] = new SheetCell($value, 1 === preg_match('/^[-+]?[\d.,\s]*\d[\d.,\s]*%?$/u', trim($value)));
                }
            }

            $width = max($width, count($cells));

            if ([] !== $row) {
                $rows[$index + 1] = $row;
            }
        }

        $name = '' === trim((string) $filename) ? 'CSV' : pathinfo((string) $filename, PATHINFO_FILENAME);

        return new Workbook([$name], 0, new Sheet($name, $rows, array_fill(0, $width, null), $truncated));
    }

    /**
     * The file cut into records. Not explode("\n"): a quoted field may hold a
     * line break, and then the record goes on past it.
     *
     * @return list<string>
     */
    private function records(string $text): array
    {
        $records = [];
        $current = '';
        $quoted  = false;

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $current = '' === $current && false === $quoted ? $line : $current . "\n" . $line;
            $quoted  = (bool) ((substr_count($current, '"') % 2));

            if (false === $quoted) {
                $records[] = $current;
                $current   = '';
            }
        }

        if ('' !== $current) {
            $records[] = $current;
        }

        // The line end after the last record is not an empty record.
        while ([] !== $records && '' === $records[array_key_last($records)]) {
            array_pop($records);
        }

        return $records;
    }

    /**
     * The separator that gives the most columns, the same number on most of
     * the sampled lines. A .tsv starts from the tab, which wins ties.
     *
     * @param list<string> $sample
     */
    private function separator(array $sample, ?string $filename): string
    {
        $preferred  = 'tsv' === strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION)) ? "\t" : ',';
        $candidates = array_unique([$preferred, ...self::SEPARATORS]);
        $best       = $preferred;
        $bestScore  = 0;

        // The preferred one is asked first, so a tie keeps it.
        foreach ($candidates as $candidate) {
            $counts = array_map(static fn (string $line): int => count(str_getcsv($line, $candidate, '"', '')), $sample);

            if ([] === $counts) {
                continue;
            }

            $tally  = array_count_values($counts);
            arsort($tally);
            $common = (int) array_key_first($tally);
            $score  = $common > 1 ? $common * $tally[$common] : 0;

            if ($score > $bestScore) {
                $best      = $candidate;
                $bestScore = $score;
            }
        }

        return $best;
    }
}
