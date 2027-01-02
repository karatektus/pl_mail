<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\ArchiveListing;
use DateTimeImmutable;
use ZipArchive;

/**
 * A zip archive's table of contents.
 *
 * NOTHING IS EXTRACTED
 * ────────────────────
 * Only the central directory is read — the index at the end of every zip
 * that names each entry with its sizes and date. No entry is decompressed,
 * so a zip bomb is as cheap to list as any other archive, and a password-
 * protected one lists too: zip encrypts the contents, never the names.
 * Each encrypted entry is marked.
 *
 * Names are decoded the way libzip guesses them: UTF-8 when the entry says
 * so or is valid UTF-8, else IBM 437 (ArchiveTree::decodeName()). What is
 * left out of the list, and how paths are cleaned, is ArchiveTree's.
 */
final class ZipReader
{
    public function __construct(
        private readonly int $maxEntries,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path): ArchiveListing
    {
        $zip = new ZipArchive();

        if (true !== $zip->open($path, ZipArchive::RDONLY)) {
            throw new UnreadableDocument('Not a zip archive.');
        }

        $tree = new ArchiveTree($this->maxEntries);

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i, ZipArchive::FL_ENC_GUESS);

            if (false === $stat) {
                continue;
            }

            $name = (string) $stat['name'];

            if (true === str_ends_with($name, '/')) {
                $tree->addFolder($name);

                continue;
            }

            $tree->addFile(
                $name,
                (int) $stat['size'],
                0 < (int) $stat['mtime'] ? (new DateTimeImmutable())->setTimestamp((int) $stat['mtime']) : null,
                0 !== ($stat['encryption_method'] ?? 0),
            );
        }

        $zip->close();

        return $tree->listing();
    }
}
