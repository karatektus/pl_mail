<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\DocumentPreview;
use App\Domain\Enum\Mail\DocumentFormat;
use App\Entity\Mail\MessagePart;
use App\Service\Mail\AttachmentResolver;
use Psr\Log\LoggerInterface;

/**
 * An office document, spreadsheet, presentation, text or zip attachment,
 * read for the document viewer.
 *
 * WHY ON THE SERVER, WHEN PDFs ARE READ IN THE BROWSER
 * ────────────────────────────────────────────────────
 * For PDF there is pdf.js, a mature reader plMail vendors and does not have
 * to write. For these formats there is nothing comparable that would not be
 * a large new dependency, and the formats themselves are mostly zip and XML,
 * which PHP reads natively. Reading them here also means the browser only
 * ever receives HTML plMail wrote, every word of the file escaped by Twig on
 * the way out — there is no path by which a document's own markup reaches
 * the page, which is the guarantee the PDF reader gets from rendering to a
 * canvas.
 *
 * Nothing is converted or stored: each opening reads the file again. Kept
 * cheap by reading a spreadsheet one sheet at a time and every format only
 * up to the budgets below, past which the viewer says it is showing the
 * start and the download has the rest.
 *
 * Every failure — a file that is not what its name said, a broken zip, a
 * part over the limits — comes out as UnreadableDocument, and the viewer
 * says it could not show the file.
 */
final readonly class DocumentPreviewer
{
    /**
     * Files larger than this are not opened at all — except an archive:
     * listing one reads its headers and seeks past the rest (a .tar.gz
     * decompresses, under TarReader's own budget), so its size is not what
     * a listing costs.
     */
    public const int MAX_FILE_BYTES = 32 * 1024 * 1024;

    /** Files and folders an archive's listing names before it stops. */
    private const int MAX_ENTRIES = 2000;

    /** Paragraphs and tables of running text shown. */
    private const int MAX_BLOCKS = 5000;

    /** Rows of a sheet, counted from its first row with anything in it. */
    private const int MAX_ROWS = 1000;

    /** Columns of a sheet: A to CV. */
    private const int MAX_COLUMNS = 100;

    public function __construct(
        private AttachmentResolver $attachmentResolver,
        private LoggerInterface    $logger,
    ) {
    }

    /** @throws UnreadableDocument */
    public function preview(MessagePart $part, DocumentFormat $format, int $sheet, string $locale): DocumentPreview
    {
        $path = $this->attachmentResolver->absolutePathFor($part);
        $size = @filesize($path);

        if (false === $size) {
            throw new UnreadableDocument('The attachment is not on disk.');
        }

        if ($size > self::MAX_FILE_BYTES && false === $format->isArchive()) {
            throw new UnreadableDocument(sprintf('%d bytes is past the preview limit.', $size));
        }

        try {
            return match ($format) {
                DocumentFormat::Docx => (new DocxReader(self::MAX_BLOCKS))->read($path),
                DocumentFormat::Odt  => (new OdtReader(self::MAX_BLOCKS))->read($path),
                DocumentFormat::Rtf  => (new RtfReader(self::MAX_BLOCKS))->read($path),
                DocumentFormat::Xlsx => (new XlsxReader(self::MAX_ROWS, self::MAX_COLUMNS))->read($path, $sheet, $locale),
                DocumentFormat::Ods  => (new OdsReader(self::MAX_ROWS, self::MAX_COLUMNS))->read($path, $sheet),
                DocumentFormat::Csv  => (new CsvReader(self::MAX_ROWS, self::MAX_COLUMNS))->read($path, $part->contentType, $part->filename),
                DocumentFormat::Text => (new TextReader())->read($path, $part->contentType),
                DocumentFormat::Pptx => (new PptxReader(self::MAX_BLOCKS))->read($path),
                DocumentFormat::Odp  => (new OdpReader(self::MAX_BLOCKS))->read($path),
                DocumentFormat::Zip  => (new ZipReader(self::MAX_ENTRIES))->read($path),
                DocumentFormat::Tar  => (new TarReader(self::MAX_ENTRIES))->read($path),
                DocumentFormat::Rar  => (new RarReader(self::MAX_ENTRIES))->read($path),
            };
        } catch (UnreadableDocument $e) {
            $this->logger->info('Document preview failed: {reason}', ['reason' => $e->getMessage(), 'part' => $part->id, 'format' => $format->value]);

            throw $e;
        } catch (\Throwable $e) {
            // A reader meeting XML it did not expect is a file we cannot
            // show, not an error page: one broken attachment must not look
            // like a broken app. Logged as a warning, since it may also be
            // a reader bug worth a look.
            $this->logger->warning('Document preview crashed: {reason}', ['reason' => $e->getMessage(), 'part' => $part->id, 'format' => $format->value, 'exception' => $e]);

            throw new UnreadableDocument($e->getMessage(), previous: $e);
        }
    }

    /**
     * A picture from inside a document, for the viewer's page.
     *
     * @return array{bytes: string, type: string}|null
     */
    public function image(MessagePart $part, string $name): ?array
    {
        $format = DocumentFormat::of($part->contentType, $part->filename);

        if (null === $format || false === $format->isPackage()) {
            return null;
        }

        return (new DocumentImages())->find($this->attachmentResolver->absolutePathFor($part), $name);
    }
}
