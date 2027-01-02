<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * A spreadsheet as the viewer shows it: every sheet's name, and the one sheet
 * being looked at.
 *
 * Only one sheet is read per request. A workbook's sheets can each run to
 * thousands of rows, and drawing them all into one response would make the
 * viewer slowest exactly for the files it is most useful on; the tabs switch
 * sheets by asking again.
 */
final readonly class Workbook implements DocumentPreview
{
    /** @param list<string> $sheetNames */
    public function __construct(
        public array $sheetNames,
        public int   $current,
        public Sheet $sheet,
    ) {
    }

    public function kind(): string
    {
        return self::WORKBOOK;
    }
}
