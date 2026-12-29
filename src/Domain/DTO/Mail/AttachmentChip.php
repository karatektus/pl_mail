<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail;

use App\Domain\Enum\Mail\DocumentFormat;
use App\Domain\Helper\MediaAttachment;
use App\Domain\Helper\PdfAttachment;
use App\Entity\Mail\MessagePart;

/**
 * One file named under a list row, when the row shows attachments as chips
 * (#608).
 *
 * Not the MessagePart: a list page reads these for every row on it, and the
 * entity would hydrate every column of every part — storage paths, the crypto
 * fields — to draw a file name. ThreadRows reads the four columns the chip
 * uses instead, the way it reads the row's messages.
 *
 * `previewKind` is the reading pane's answer for the same file
 * (AttachmentPreviewExtension::previewKind()): a PDF, picture, video or
 * document opens the viewer from the list as it does from the message, anything else
 * downloads. Worked out here rather than by that Twig function, which takes
 * the entity this exists to avoid.
 */
final readonly class AttachmentChip
{
    public ?string $previewKind;

    public function __construct(
        public int $id,
        public ?string $filename,
        public ?string $contentType,
        bool $sealed = false,
    ) {
        $this->previewKind = match (true) {
            // Ciphertext: there is nothing in it a viewer could show.
            $sealed => null,
            PdfAttachment::matches($contentType, $filename) => 'pdf',
            default => MediaAttachment::kindOf($contentType, $filename)
                ?? (null !== DocumentFormat::of($contentType, $filename) ? DocumentFormat::KIND : null),
        };
    }

    public static function of(MessagePart $part): self
    {
        return new self((int) $part->id, $part->filename, $part->contentType, $part->sealed);
    }

    /**
     * The icon concept for this kind of file, so a row of chips says
     * "a PDF and two pictures" before it is read. By type first and by
     * extension second: mail clients send `application/octet-stream` for
     * anything they do not recognise, and the name is then all there is.
     */
    public function icon(): string
    {
        $type      = strtolower((string) $this->contentType);
        $extension = strtolower(pathinfo((string) $this->filename, PATHINFO_EXTENSION));

        return match (true) {
            'pdf' === $this->previewKind => 'sym-pdf',
            MediaAttachment::IMAGE === $this->previewKind, str_starts_with($type, 'image/') => 'sym-image',
            MediaAttachment::VIDEO === $this->previewKind, str_starts_with($type, 'video/') => 'sym-video-file',
            str_starts_with($type, 'audio/') => 'sym-audio-file',
            DocumentFormat::KIND === $this->previewKind => DocumentFormat::of($this->contentType, $this->filename)?->icon() ?? 'sym-file',
            in_array($extension, ['zip', 'rar', '7z', 'gz', 'tgz', 'tar', 'bz2', 'xz'], true) => 'sym-archive-file',
            in_array($extension, ['doc', 'docx', 'odt', 'rtf', 'pages'], true) => 'sym-document',
            in_array($extension, ['xls', 'xlsx', 'ods', 'csv', 'numbers'], true) => 'sym-spreadsheet',
            in_array($extension, ['ppt', 'pptx', 'odp', 'key'], true) => 'sym-presentation',
            in_array($extension, ['ics', 'vcs'], true) => 'sym-calendar',
            str_starts_with($type, 'text/'), in_array($extension, ['txt', 'md', 'log'], true) => 'sym-text-file',
            default => 'sym-file',
        };
    }
}
