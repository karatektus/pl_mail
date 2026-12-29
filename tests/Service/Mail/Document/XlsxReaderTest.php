<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Workbook;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\XlsxReader;
use PHPUnit\Framework\TestCase;

/**
 * An Excel workbook comes out as Excel showed it: formatted numbers, the
 * visible sheets only, spans for merged cells. See SampleDocuments::xlsx().
 */
final class XlsxReaderTest extends TestCase
{
    use ReadsSampleFiles;

    private function read(int $sheet = 0, string $locale = 'en', int $maxRows = 100): Workbook
    {
        return (new XlsxReader($maxRows, 50))->read($this->file(SampleDocuments::xlsx()), $sheet, $locale);
    }

    public function testOnlyVisibleSheetsAreNamed(): void
    {
        self::assertSame(['Budget', 'Notes'], $this->read()->sheetNames);
    }

    public function testValuesReadAsExcelShowsThem(): void
    {
        $rows = $this->read()->sheet->rows;

        self::assertSame('Budget 2027', $rows[1][0]->text);
        self::assertSame('Date', $rows[2][0]->text);
        // 46388 is 1 January 2027; format 14 is the reader's short date.
        self::assertSame('1/1/2027', $rows[3][0]->text);
        self::assertSame('1,234.50 €', $rows[3][1]->text);
        self::assertTrue($rows[3][1]->numeric);
        // A formula shows its cached value, through its percentage format.
        self::assertSame('12.35%', $rows[4][1]->text);
        self::assertSame('Rich text', $rows[4][0]->text);
        self::assertSame('TRUE', $rows[4][3]->text);
    }

    public function testTheReadersLocaleDecidesTheMarks(): void
    {
        $rows = $this->read(locale: 'de')->sheet->rows;

        self::assertSame('01.01.2027', $rows[3][0]->text);
        self::assertSame('1.234,50 €', $rows[3][1]->text);
    }

    public function testTheHeaderIsMergedBoldAndFilled(): void
    {
        $header = $this->read()->sheet->rows[1][0];

        self::assertSame(2, $header->colspan);
        self::assertTrue($header->bold);
        self::assertSame('#1f4e79', $header->fill);
        self::assertSame('#ffffff', $header->color);
        self::assertSame('center', $header->alignment());
        self::assertTrue($this->read()->sheet->rows[1][1]->covered);
    }

    public function testAHiddenColumnIsNotDrawn(): void
    {
        $columns = $this->read()->sheet->columns;

        self::assertSame([0, 1, 3], array_keys($columns));
        self::assertSame(14.0, $columns[0]);
    }

    public function testAnotherSheetIsReadByItsIndex(): void
    {
        $workbook = $this->read(1);

        self::assertSame(1, $workbook->current);
        self::assertSame('Notes', $workbook->sheet->name);
        self::assertSame('Remember the milk', $workbook->sheet->rows[2][1]->text);
        // From the first row with anything in it.
        self::assertSame([2], $workbook->sheet->rowNumbers());
    }

    public function testASheetPastTheLastIsTheLast(): void
    {
        self::assertSame('Notes', $this->read(9)->sheet->name);
    }

    public function testRowsStopAtTheBudget(): void
    {
        $sheet = $this->read(maxRows: 2)->sheet;

        self::assertSame([1, 2], array_keys($sheet->rows));
        self::assertTrue($sheet->truncated);
    }
}
