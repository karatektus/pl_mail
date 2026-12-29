<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\ArchiveEntry;
use App\Domain\DTO\Mail\Document\ArchiveListing;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\RarReader;
use App\Service\Mail\Document\UnreadableDocument;
use PHPUnit\Framework\TestCase;

/**
 * A RAR archive's listing, from its headers alone. The samples are built
 * byte by byte (SampleDocuments::rar5(), rar4()) and were checked against
 * libarchive's reading of them.
 */
final class RarReaderTest extends TestCase
{
    use ReadsSampleFiles;

    /** @return array<string, ArchiveEntry> */
    private static function byPath(ArchiveListing $listing): array
    {
        return array_column(array_map(static fn (ArchiveEntry $e) => [$e->path, $e], $listing->entries), 1, 0);
    }

    public function testRar5(): void
    {
        $listing = (new RarReader(100))->read($this->file(SampleDocuments::rar5()));
        $entries = self::byPath($listing);

        self::assertSame(['Notizen/', 'Notizen/Grüße.txt', 'Photos/', 'Photos/beach.jpg', 'private.key'], array_keys($entries));
        self::assertSame(3000, $entries['Photos/beach.jpg']->size);
        self::assertSame(1798000000, $entries['Photos/beach.jpg']->modified?->getTimestamp());
        self::assertSame(1700000000, $entries['Notizen/Grüße.txt']->modified?->getTimestamp(), 'FILETIME record');
        self::assertTrue($entries['private.key']->encrypted);
        self::assertFalse($entries['Photos/beach.jpg']->encrypted);
        self::assertSame(3, $listing->files);
        self::assertTrue($listing->complete);
    }

    public function testRar4(): void
    {
        $listing = (new RarReader(100))->read($this->file(SampleDocuments::rar4()));
        $entries = self::byPath($listing);

        self::assertSame(['Docs/', 'Docs/plan.txt', 'locked.bin', 'Ärger.txt'], array_keys($entries));
        self::assertSame(700, $entries['Docs/plan.txt']->size);
        self::assertSame('2026-12-23 14:30', $entries['Docs/plan.txt']->modified?->format('Y-m-d H:i'));
        self::assertTrue($entries['locked.bin']->encrypted);
    }

    /** With "encrypt file names" there is nothing to list, and it says why. */
    public function testEncryptedHeadersListNothingButSaySo(): void
    {
        $rar5 = substr(SampleDocuments::rar5(), 0, 8)
            . "\x00\x00\x00\x00" . "\x03" . "\x04\x00\x00"; // an encryption header
        $listing = (new RarReader(100))->read($this->file($rar5));

        self::assertSame([], $listing->entries);
        self::assertTrue($listing->encrypted);
    }

    public function testNotARarIsUnreadable(): void
    {
        $this->expectException(UnreadableDocument::class);

        (new RarReader(10))->read($this->file('PK not a rar at all'));
    }
}
