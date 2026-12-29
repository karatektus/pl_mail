<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\OdtReader;
use PHPUnit\Framework\TestCase;

/** An OpenDocument text as its blocks. See SampleDocuments::odt(). */
final class OdtReaderTest extends TestCase
{
    use ReadsSampleFiles;

    public function testItReadsHeadingSpanListAndTable(): void
    {
        $blocks = (new OdtReader(100))->read($this->file(SampleDocuments::odt()))->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[0]);
        self::assertSame(1, $blocks[0]->heading);
        self::assertSame('Minutes', $blocks[0]->runs[0]->text);

        // Spaces collapse as ODF says they do, and the span is bold.
        self::assertInstanceOf(Paragraph::class, $blocks[1]);
        self::assertSame('Attending: everyone, on time.', implode('', array_map(static fn ($r) => $r->text, $blocks[1]->runs)));
        self::assertTrue($blocks[1]->runs[1]->bold);

        self::assertInstanceOf(Paragraph::class, $blocks[2]);
        self::assertInstanceOf(Paragraph::class, $blocks[3]);
        self::assertSame(['1.', '2.'], [$blocks[2]->marker, $blocks[3]->marker]);
        self::assertSame('Next meeting in May', $blocks[3]->runs[0]->text);

        self::assertInstanceOf(Table::class, $blocks[4]);
        self::assertCount(2, $blocks[4]->rows[0]);
    }
}
