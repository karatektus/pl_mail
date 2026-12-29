<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\ArchiveEntry;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\UnreadableDocument;
use App\Service\Mail\Document\ZipReader;
use PHPUnit\Framework\TestCase;

/** A zip archive's listing, read from its directory alone. See SampleDocuments::archive(). */
final class ZipReaderTest extends TestCase
{
    use ReadsSampleFiles;

    public function testItListsATreeFoldersFirstInNaturalOrder(): void
    {
        $listing = (new ZipReader(100))->read($this->file(SampleDocuments::archive()));

        self::assertSame(
            ['Invoices/2026/', 'Invoices/2026/february.pdf', 'Invoices/2026/file2.txt', 'Invoices/2026/file10.txt', 'Invoices/2026/january.pdf', 'readme.txt', 'secret.txt'],
            array_map(static fn (ArchiveEntry $e) => $e->path, $listing->entries),
        );
        self::assertSame([0, 1, 1], [$listing->entries[0]->depth, $listing->entries[1]->depth, $listing->entries[2]->depth]);
        self::assertTrue($listing->entries[0]->isFolder);
        self::assertSame(4096, $listing->entries[1]->size);
        self::assertNotNull($listing->entries[1]->modified);
    }

    /** "Invoices" holds only "2026", so the two share a row. */
    public function testAChainOfLoneFoldersSharesOneRow(): void
    {
        $listing = (new ZipReader(100))->read($this->file(SampleDocuments::archive()));

        self::assertSame('Invoices/2026', $listing->entries[0]->name);

        $listing = (new ZipReader(10))->read($this->zipFile(['src/main/java/App.java' => 'x', 'src/README' => 'y']));

        self::assertSame(['src', 'main/java', 'App.java', 'README'], array_map(static fn (ArchiveEntry $e) => $e->name, $listing->entries));
    }

    public function testMacJunkIsLeftOutAndTotalsCountTheRest(): void
    {
        $listing = (new ZipReader(100))->read($this->file(SampleDocuments::archive()));

        self::assertSame(6, $listing->files);
        self::assertSame(2048 + 4096 + 3 + 3 + 14 + 10, $listing->size);
        self::assertFalse($listing->truncated);
    }

    /** Zip encrypts contents, never names: a locked archive still lists. */
    public function testAnEncryptedEntryIsListedAndMarked(): void
    {
        $listing = (new ZipReader(100))->read($this->file(SampleDocuments::archive()));
        $secret  = array_values(array_filter($listing->entries, static fn (ArchiveEntry $e) => 'secret.txt' === $e->path))[0];

        self::assertTrue($secret->encrypted);
        self::assertTrue($listing->encrypted);
    }

    public function testTheListStopsAtTheBudgetButTheTotalsDoNot(): void
    {
        $listing = (new ZipReader(2))->read($this->file(SampleDocuments::archive()));

        self::assertCount(2, array_filter($listing->entries, static fn (ArchiveEntry $e) => false === $e->isFolder));
        self::assertSame(6, $listing->files);
        self::assertTrue($listing->truncated);
    }

    public function testAPathThatClimbsOutIsListedInsideTheArchive(): void
    {
        $listing = (new ZipReader(10))->read($this->zipFile(['../../etc/passwd' => 'x', 'a\\b.txt' => 'y']));

        self::assertSame(['a/', 'a/b.txt', 'etc/', 'etc/passwd'], array_map(static fn (ArchiveEntry $e) => $e->path, $listing->entries));
    }

    public function testNotAZipIsUnreadable(): void
    {
        $this->expectException(UnreadableDocument::class);

        (new ZipReader(10))->read($this->file('not a zip'));
    }
}
