<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\OdpReader;
use PHPUnit\Framework\TestCase;

/** An OpenDocument presentation as the text of its slides. See SampleDocuments::odp(). */
final class OdpReaderTest extends TestCase
{
    use ReadsSampleFiles;

    public function testSlidesTitlesListsTablesAndNotes(): void
    {
        $slides = (new OdpReader(100))->read($this->file(SampleDocuments::odp()))->slides;

        self::assertSame([1, 3], array_map(static fn ($s) => $s->number, $slides));
        self::assertSame('Roadmap', $slides[0]->title[0]->runs[0]->text);

        $items = $slides[0]->blocks;
        self::assertCount(2, $items, 'the footer frame is left out');
        self::assertInstanceOf(Paragraph::class, $items[0]);
        self::assertSame(['•', 'Research'], [$items[0]->marker, $items[0]->runs[0]->text]);

        self::assertInstanceOf(Table::class, $slides[1]->blocks[0]);
        self::assertSame('Anna', $slides[1]->blocks[0]->rows[0][1]->blocks[0]->runs[0]->text);
        self::assertInstanceOf(Paragraph::class, $slides[1]->notes[0]);
        self::assertSame('Ask about dates.', $slides[1]->notes[0]->runs[0]->text);
    }
}
