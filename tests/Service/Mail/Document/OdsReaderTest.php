<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\OdsReader;
use PHPUnit\Framework\TestCase;

/** An OpenDocument spreadsheet, one sheet at a time. See SampleDocuments::ods(). */
final class OdsReaderTest extends TestCase
{
    use ReadsSampleFiles;

    public function testTheDisplayedTextIsShownAndTheRepeatsAreNotExpanded(): void
    {
        $workbook = (new OdsReader(1000, 100))->read($this->file(SampleDocuments::ods()), 0);
        $sheet    = $workbook->sheet;

        self::assertSame(['Stock', 'Empty'], $workbook->sheetNames);
        self::assertSame('3,50 €', $sheet->rows[2][1]->text);
        self::assertTrue($sheet->rows[2][1]->numeric);
        self::assertSame(2, $sheet->rows[1][0]->colspan);
        self::assertTrue($sheet->rows[1][1]->covered);
        self::assertTrue($sheet->rows[1][0]->bold);
        self::assertSame('#ffff00', $sheet->rows[1][0]->fill);

        // The million empty rows and thousand empty columns stay compressed.
        self::assertSame([1, 2], array_keys($sheet->rows));
        self::assertSame([0, 1], array_keys($sheet->columns));
        self::assertFalse($sheet->truncated);
    }

    public function testAnotherSheetByIndex(): void
    {
        $workbook = (new OdsReader(1000, 100))->read($this->file(SampleDocuments::ods()), 1);

        self::assertSame(1, $workbook->current);
        self::assertTrue($workbook->sheet->isEmpty());
    }
}
