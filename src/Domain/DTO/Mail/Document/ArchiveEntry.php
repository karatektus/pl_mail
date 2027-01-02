<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

use DateTimeImmutable;

/**
 * One file or folder of a zip archive's listing. `depth` is its nesting,
 * for the indent; `name` the last part of its path.
 */
final readonly class ArchiveEntry
{
    public function __construct(
        public string             $path,
        public string             $name,
        public int                $depth,
        public bool               $isFolder,
        public int                $size = 0,
        public ?DateTimeImmutable $modified = null,
        public bool               $encrypted = false,
    ) {
    }
}
