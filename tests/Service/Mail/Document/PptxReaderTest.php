<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\PptxReader;
use PHPUnit\Framework\TestCase;

/** A PowerPoint deck as the text of its slides. See SampleDocuments::pptx(). */
final class PptxReaderTest extends TestCase
{
    use ReadsSampleFiles;

    private static function text(Paragraph $paragraph): string
    {
        return implode('', array_map(static fn ($r) => $r->text ?: ($r->image ?? ''), $paragraph->runs));
    }

    public function testHiddenSlidesAreSkippedAndNumbersKept(): void
    {
        $deck = (new PptxReader(100))->read($this->file(SampleDocuments::pptx()));

        self::assertSame([1, 3], array_map(static fn ($s) => $s->number, $deck->slides));
        self::assertSame('Launch plan', self::text($deck->slides[0]->title[0]));
        self::assertSame('Questions?', self::text($deck->slides[1]->title[0]));
    }

    public function testBodyTextIsBulletedAndTextBoxesAreNot(): void
    {
        $blocks     = (new PptxReader(100))->read($this->file(SampleDocuments::pptx()))->slides[0]->blocks;
        $paragraphs = array_values(array_filter($blocks, static fn ($b) => $b instanceof Paragraph));

        self::assertSame(
            [['•', 0, 'Ship in May'], ['–', 1, 'Beta in April'], [null, 0, 'No bullet here'], ['1.', 0, 'Design'], ['2.', 0, 'Build']],
            array_map(static fn (Paragraph $p) => [$p->marker, $p->level, self::text($p)], array_slice($paragraphs, 0, 5)),
        );
        self::assertTrue($paragraphs[0]->runs[0]->bold);
    }

    public function testTheFooterIsNotShown(): void
    {
        $blocks = (new PptxReader(100))->read($this->file(SampleDocuments::pptx()))->slides[0]->blocks;
        $all    = implode(' ', array_map(static fn ($b) => $b instanceof Paragraph ? self::text($b) : '', $blocks));

        self::assertStringNotContainsString('Confidential footer', $all);
    }

    public function testTablesPicturesNotesAndLinks(): void
    {
        $slides = (new PptxReader(100))->read($this->file(SampleDocuments::pptx()))->slides;
        $tables = array_values(array_filter($slides[0]->blocks, static fn ($b) => $b instanceof Table));

        self::assertCount(1, $tables);
        self::assertSame(2, $tables[0]->rows[0][0]->colspan);
        self::assertCount(1, $tables[0]->rows[0]);
        self::assertSame('+12%', self::text($tables[0]->rows[1][1]->blocks[0]));

        $last = $slides[0]->blocks[array_key_last($slides[0]->blocks)];
        self::assertInstanceOf(Paragraph::class, $last);
        self::assertSame('ppt/media/image1.png', $last->runs[0]->image);

        self::assertSame('Mention the budget.', self::text($slides[0]->notes[0]));

        $link = $slides[1]->blocks[0]->runs[1];
        self::assertSame(['the team', 'mailto:team@example.com'], [$link->text, $link->href]);
    }
}
