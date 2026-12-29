<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\CsvReader;
use PHPUnit\Framework\TestCase;

/** A CSV file as a one-sheet workbook. See SampleDocuments::csv(). */
final class CsvReaderTest extends TestCase
{
    use ReadsSampleFiles;

    public function testTheSeparatorIsFoundAndQuotingKept(): void
    {
        $sheet = (new CsvReader(100, 50))->read($this->file(SampleDocuments::csv()), 'text/csv', 'export.csv')->sheet;

        self::assertSame('export', $sheet->name);
        self::assertSame('Betrag', $sheet->rows[1][1]->text);
        self::assertSame('Miete; Januar', $sheet->rows[2][2]->text);
        self::assertSame("zwei\nZeilen", $sheet->rows[3][2]->text);
        // Shown as written, not reformatted; numbers right-aligned.
        self::assertSame('1.234,50', $sheet->rows[2][1]->text);
        self::assertTrue($sheet->rows[2][1]->numeric);
        self::assertFalse($sheet->rows[2][0]->numeric);
        self::assertCount(3, $sheet->columns);
    }

    public function testATsvSplitsOnTabs(): void
    {
        $sheet = (new CsvReader(100, 50))->read($this->file("a\tb, c\n1\t2, 3\n"), 'text/tab-separated-values', 't.tsv')->sheet;

        self::assertSame('b, c', $sheet->rows[1][1]->text);
    }

    public function testAccountNumbersKeepTheirZeros(): void
    {
        $sheet = (new CsvReader(100, 50))->read($this->file("konto,name\n0049123,Anna\n"), null, 'k.csv')->sheet;

        self::assertSame('0049123', $sheet->rows[2][0]->text);
    }

    public function testRowsStopAtTheBudget(): void
    {
        $sheet = (new CsvReader(2, 50))->read($this->file("a\nb\nc\nd\n"), null, 'k.csv')->sheet;

        self::assertSame([1, 2], array_keys($sheet->rows));
        self::assertTrue($sheet->truncated);
    }
}
