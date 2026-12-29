<?php

declare(strict_types=1);

namespace App\Tests\Domain\Enum\Mail;

use App\Domain\Enum\Mail\DocumentFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which attachments open the document viewer, and as what.
 *
 * The cases worth writing down are the labels mail programs really send for
 * these files — the reason the name gets a say under a few vague types (see
 * DocumentFormat's docblock) — and the two that must stay downloads: the old
 * binary Office formats, which nothing here reads, and HTML.
 */
final class DocumentFormatTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, ?DocumentFormat}> */
    public static function attachments(): iterable
    {
        yield 'a docx'                         => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'a.docx', DocumentFormat::Docx];
        yield 'an xlsx, with a parameter'      => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet; name="b.xlsx"', 'b.xlsx', DocumentFormat::Xlsx];
        yield 'an odt'                         => ['application/vnd.oasis.opendocument.text', 'c.odt', DocumentFormat::Odt];
        yield 'an ods'                         => ['application/vnd.oasis.opendocument.spreadsheet', 'd.ods', DocumentFormat::Ods];
        yield 'rtf by its text type'           => ['text/rtf', 'e.rtf', DocumentFormat::Rtf];
        yield 'csv'                            => ['text/csv', 'f.csv', DocumentFormat::Csv];
        yield 'plain text'                     => ['text/plain; charset=utf-8', 'notes.txt', DocumentFormat::Text];
        yield 'markdown'                       => ['text/markdown', 'README.md', DocumentFormat::Text];
        yield 'json'                           => ['application/json', 'data.json', DocumentFormat::Text];

        // What mail programs actually send.
        yield 'Outlook octet-stream docx'      => ['application/octet-stream', 'Vertrag.DOCX', DocumentFormat::Docx];
        yield 'a docx labelled as a zip'       => ['application/zip', 'a.docx', DocumentFormat::Docx];
        yield 'Windows csv as vnd.ms-excel'    => ['application/vnd.ms-excel', 'export.csv', DocumentFormat::Csv];
        yield 'csv as text/plain'              => ['text/plain', 'export.csv', DocumentFormat::Csv];
        yield 'Outlook rtf as msword'          => ['application/msword', 'brief.rtf', DocumentFormat::Rtf];
        yield 'a macro workbook'               => ['application/vnd.ms-excel.sheet.macroEnabled.12', 'm.xlsm', DocumentFormat::Xlsx];
        yield 'text/plain with an odd name'    => ['text/plain', 'output.weird', DocumentFormat::Text];

        yield 'a pptx'                         => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'deck.pptx', DocumentFormat::Pptx];
        yield 'an odp'                         => ['application/vnd.oasis.opendocument.presentation', 'deck.odp', DocumentFormat::Odp];
        yield 'a pptx as octet-stream'         => ['application/octet-stream', 'deck.PPTX', DocumentFormat::Pptx];
        yield 'a zip'                          => ['application/zip', 'photos.zip', DocumentFormat::Zip];
        yield 'a zip with no name'             => ['application/x-zip-compressed', null, DocumentFormat::Zip];
        yield 'a zip as octet-stream'          => ['application/octet-stream', 'backup.zip', DocumentFormat::Zip];
        yield 'a tar'                          => ['application/x-tar', 'site.tar', DocumentFormat::Tar];
        yield 'a tar.gz as gzip'               => ['application/gzip', 'Site.Tar.Gz', DocumentFormat::Tar];
        yield 'a tgz as octet-stream'          => ['application/octet-stream', 'site.tgz', DocumentFormat::Tar];
        yield 'a rar'                          => ['application/vnd.rar', 'photos.rar', DocumentFormat::Rar];
        yield 'a rar, old label'               => ['application/x-rar-compressed', 'photos.rar', DocumentFormat::Rar];

        // Stays a download.
        yield 'a real xls'                     => ['application/vnd.ms-excel', 'old.xls', null];
        yield 'a real doc'                     => ['application/msword', 'old.doc', null];
        yield 'octet-stream, unknown name'     => ['application/octet-stream', 'setup.exe', null];
        yield 'a real ppt'                     => ['application/vnd.ms-powerpoint', 'old.ppt', null];
        yield 'a 7z'                           => ['application/x-7z-compressed', 'a.7z', null];
        yield 'a bare gz'                      => ['application/gzip', 'dump.sql.gz', null];
        yield 'a tar.bz2'                      => ['application/x-bzip2', 'site.tar.bz2', null];
        yield 'html'                           => ['text/html', 'page.html', null];
        yield 'a pdf named .docx'              => ['application/pdf', 'a.docx', null];
        yield 'nothing at all'                 => [null, null, null];
    }

    #[DataProvider('attachments')]
    public function testItRecognisesWhatTheViewerReads(?string $type, ?string $filename, ?DocumentFormat $expected): void
    {
        self::assertSame($expected, DocumentFormat::of($type, $filename));
    }
}
