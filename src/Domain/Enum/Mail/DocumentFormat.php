<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

use App\Domain\Helper\InlineDisposition;

/**
 * An office document, spreadsheet or text file the document viewer can show
 * without a download — PdfAttachment's and MediaAttachment's sibling.
 *
 * WHY THE NAME GETS MORE SAY HERE THAN IT DOES THERE
 * ──────────────────────────────────────────────────
 * The PDF reader and the picture viewer hand the browser bytes, so the
 * declared type is the only thing trusted and a filename is consulted under
 * `application/octet-stream` alone. Nothing reaches a browser from this
 * viewer but HTML plMail's own readers wrote: the file is parsed on the
 * server and every word of it goes out escaped. A wrong guess therefore
 * costs a "could not be read here" line and never anything worse, which is
 * what lets the extension decide under the handful of labels mail programs
 * really send for these files — Outlook's octet-stream, `application/zip` for
 * a .docx, `application/vnd.ms-excel` for every .csv Windows ever attached,
 * `text/plain` for a .csv from everywhere else.
 *
 * WHAT IS LEFT OUT
 * ────────────────
 * The binary Word and Excel formats (.doc, .xls) are compound files with a
 * record format of their own, and nothing here reads them; they stay
 * downloads. HTML is not shown as text: a person opening an .html file
 * expects the page, and plMail never renders an attachment's HTML on its
 * own origin (InlineDisposition says why).
 */
enum DocumentFormat: string
{
    case Docx = 'docx';
    case Odt  = 'odt';
    case Rtf  = 'rtf';
    case Xlsx = 'xlsx';
    case Ods  = 'ods';
    case Csv  = 'csv';
    case Text = 'text';

    /** What attachment_preview_kind() answers for any of these: the document viewer. */
    public const string KIND = 'document';

    /** The declared types each format is recognised by. */
    private const array TYPES = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => self::Docx,
        'application/vnd.openxmlformats-officedocument.wordprocessingml.template' => self::Docx,
        'application/vnd.ms-word.document.macroenabled.12'                         => self::Docx,
        'application/vnd.oasis.opendocument.text'                                 => self::Odt,
        'application/rtf'                                                         => self::Rtf,
        'application/x-rtf'                                                       => self::Rtf,
        'text/rtf'                                                                => self::Rtf,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'       => self::Xlsx,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.template'    => self::Xlsx,
        'application/vnd.ms-excel.sheet.macroenabled.12'                          => self::Xlsx,
        'application/vnd.oasis.opendocument.spreadsheet'                          => self::Ods,
        'text/csv'                                                                => self::Csv,
        'text/x-csv'                                                              => self::Csv,
        'application/csv'                                                         => self::Csv,
        'text/comma-separated-values'                                             => self::Csv,
        'text/tab-separated-values'                                               => self::Csv,
        'application/json'                                                        => self::Text,
        'application/xml'                                                         => self::Text,
    ];

    /**
     * Labels that say little about the file, under which its extension
     * decides. The two Microsoft types are here because Windows labels by
     * the program it would open the file in: a .csv goes out as
     * vnd.ms-excel, and an .rtf from Outlook as msword. A real .xls or .doc
     * under them finds no extension below and stays a download.
     *
     * @var list<string>
     */
    private const array VAGUE_TYPES = [
        '',
        'application/octet-stream',
        'binary/octet-stream',
        'application/download',
        'application/force-download',
        'application/x-download',
        'application/zip',
        'application/x-zip',
        'application/x-zip-compressed',
        'application/vnd.ms-excel',
        'application/msword',
        'text/plain',
    ];

    /** Extensions, for a part under one of the vague labels. */
    private const array EXTENSIONS = [
        'docx'     => self::Docx,
        'docm'     => self::Docx,
        'dotx'     => self::Docx,
        'odt'      => self::Odt,
        'rtf'      => self::Rtf,
        'xlsx'     => self::Xlsx,
        'xlsm'     => self::Xlsx,
        'xltx'     => self::Xlsx,
        'ods'      => self::Ods,
        'csv'      => self::Csv,
        'tsv'      => self::Csv,
        'txt'      => self::Text,
        'text'     => self::Text,
        'log'      => self::Text,
        'md'       => self::Text,
        'markdown' => self::Text,
        'json'     => self::Text,
        'xml'      => self::Text,
        'yaml'     => self::Text,
        'yml'      => self::Text,
        'ini'      => self::Text,
        'conf'     => self::Text,
        'cfg'      => self::Text,
        'ics'      => self::Text,
        'vcf'      => self::Text,
    ];

    /**
     * Text types shown as something other than text, or not at all: HTML for
     * the reason the enum's docblock gives, the rest because they have a
     * format of their own above.
     *
     * @var list<string>
     */
    private const array TEXT_EXCLUDED = ['text/html', 'text/x-html'];

    /** The format to show this part as, or null when it is not one of them. */
    public static function of(?string $contentType, ?string $filename): ?self
    {
        $type = InlineDisposition::normalise($contentType);

        if (true === array_key_exists($type, self::TYPES)) {
            return self::TYPES[$type];
        }

        if (true === in_array($type, self::VAGUE_TYPES, true)) {
            $byName = self::EXTENSIONS[self::extension($filename)] ?? null;

            if (null !== $byName) {
                return $byName;
            }

            // `text/plain` is text whatever it is called; the other vague
            // labels are not, and without a known name stay downloads.
            return 'text/plain' === $type ? self::Text : null;
        }

        // Any other text/* — markdown, a log, a calendar or a vCard
        // as its source — reads fine as text.
        if (true === str_starts_with($type, 'text/') && false === in_array($type, self::TEXT_EXCLUDED, true)) {
            return self::Text;
        }

        return null;
    }

    /** Shown as a workbook — sheets of cells — rather than as running text. */
    public function isSpreadsheet(): bool
    {
        return match ($this) {
            self::Xlsx, self::Ods, self::Csv             => true,
            self::Docx, self::Odt, self::Rtf, self::Text => false,
        };
    }

    /** The Font Awesome glyph for the viewer's toolbar and the chip. */
    public function icon(): string
    {
        return match ($this) {
            self::Docx, self::Odt, self::Rtf => 'fa-file-word',
            self::Xlsx, self::Ods            => 'fa-file-excel',
            self::Csv                        => 'fa-file-csv',
            self::Text                       => 'fa-file-lines',
        };
    }

    /** Whether the file is a zip package of XML parts. */
    public function isPackage(): bool
    {
        return match ($this) {
            self::Docx, self::Odt, self::Xlsx, self::Ods => true,
            self::Rtf, self::Csv, self::Text             => false,
        };
    }

    private static function extension(?string $filename): string
    {
        return mb_strtolower(pathinfo(trim((string) $filename), PATHINFO_EXTENSION));
    }
}
