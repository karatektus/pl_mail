<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\ArchiveEntry;
use App\Domain\DTO\Mail\Document\ArchiveListing;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\TarReader;
use App\Service\Mail\Document\UnreadableDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A tar's listing, every dialect in SampleDocuments::tar(), plain and gzipped. */
final class TarReaderTest extends TestCase
{
    use ReadsSampleFiles;

    /** @return iterable<string, array{bool}> */
    public static function compression(): iterable
    {
        yield 'plain'   => [false];
        yield 'gzipped' => [true];
    }

    private function listing(bool $gzip, int $budget = TarReader::MAX_UNPACKED): ArchiveListing
    {
        return (new TarReader(100, $budget))->read($this->file(SampleDocuments::tar($gzip)));
    }

    /** @return list<string> */
    private static function files(ArchiveListing $listing): array
    {
        return array_values(array_map(
            static fn (ArchiveEntry $e) => $e->path,
            array_filter($listing->entries, static fn (ArchiveEntry $e) => false === $e->isFolder),
        ));
    }

    #[DataProvider('compression')]
    public function testEveryNameFormIsRead(bool $gzip): void
    {
        $files = self::files($this->listing($gzip));

        self::assertContains(str_repeat('deep/', 25) . 'nested.txt', $files, 'ustar prefix');
        self::assertContains('reports/' . str_repeat('a-very-long-file-name-', 6) . 'end.txt', $files, 'GNU long name');
        self::assertContains('Grüße/Ärger.txt', $files, 'PAX path');
        self::assertContains('latest', $files, 'symlink');
        self::assertNotContains('._latest', $files);
    }

    #[DataProvider('compression')]
    public function testTheLastCopyOfAPathWins(bool $gzip): void
    {
        $listing = $this->listing($gzip);
        $summary = array_values(array_filter($listing->entries, static fn (ArchiveEntry $e) => 'reports/summary.txt' === $e->path));

        self::assertCount(1, $summary);
        self::assertSame(17, $summary[0]->size);
        self::assertSame(5, $listing->files);
        self::assertSame(4 + 1000 + 7 + 17, $listing->size);
        self::assertTrue($listing->complete);
    }

    public function testPaxTimeAndHeaderTimeAreRead(): void
    {
        $entries = $this->listing(false)->entries;
        $byPath  = array_column(array_map(static fn (ArchiveEntry $e) => [$e->path, $e], $entries), 1, 0);

        self::assertSame(1700000000, $byPath['Grüße/Ärger.txt']->modified?->getTimestamp());
        self::assertSame(1798000000, $byPath['reports/summary.txt']->modified?->getTimestamp());
    }

    /**
     * A .tar.gz stops in front of a step past its budget rather than
     * decompressing through it, and says the listing is incomplete.
     */
    public function testAGzippedTarStopsAtItsBudget(): void
    {
        $listing = $this->listing(true, 2048);

        self::assertFalse($listing->complete);
        self::assertTrue($listing->truncated);
        self::assertLessThan(5, $listing->files);
    }

    /** A plain tar seeks, so the budget does not apply. */
    public function testAPlainTarIgnoresTheBudget(): void
    {
        self::assertTrue($this->listing(false, 2048)->complete);
    }

    public function testNotATarIsUnreadable(): void
    {
        $this->expectException(UnreadableDocument::class);

        (new TarReader(10))->read($this->file(str_repeat('not a tar ', 100)));
    }
}
