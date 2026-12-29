<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * What is inside an archive (zip, tar, rar), as a tree flattened for drawing: folders
 * before files, each folder followed by what it holds.
 *
 * The totals count every file in the archive, the ones past the listing's
 * cut included, so "1,204 files, 3.1 GB" stays true when only the first
 * thousand are listed — unless `complete` is false: the reader stopped
 * before the archive's end (a .tar.gz past its unpack budget) and the
 * totals are a floor.
 */
final readonly class ArchiveListing implements DocumentPreview
{
    /** @param list<ArchiveEntry> $entries */
    public function __construct(
        public array $entries,
        public int   $files,
        public int   $size,
        public bool  $encrypted = false,
        public bool  $truncated = false,
        public bool  $complete = true,
    ) {
    }

    public function kind(): string
    {
        return self::ARCHIVE;
    }
}
