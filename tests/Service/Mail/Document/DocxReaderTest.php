<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Paragraph;
use App\Domain\DTO\Mail\Document\Table;
use App\Domain\DTO\Mail\Document\TextDocument;
use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\DocxReader;
use App\Service\Mail\Document\UnreadableDocument;
use PHPUnit\Framework\TestCase;

/**
 * A Word document comes out as the blocks its author wrote: SampleDocuments::
 * docx() names what is in it, and each test here checks one of those.
 */
final class DocxReaderTest extends TestCase
{
    use ReadsSampleFiles;

    private function read(?string $bytes = null, int $max = 100): TextDocument
    {
        return (new DocxReader($max))->read($this->file($bytes ?? SampleDocuments::docx()));
    }

    /** @return list<Paragraph> */
    private function paragraphs(TextDocument $document): array
    {
        return array_values(array_filter($document->blocks, static fn ($b): bool => $b instanceof Paragraph));
    }

    private static function text(Paragraph $paragraph): string
    {
        return implode('', array_map(static fn ($run) => $run->text, $paragraph->runs));
    }

    public function testTheHeadingIsAHeadingByItsStyleName(): void
    {
        $first = $this->paragraphs($this->read())[0];

        self::assertSame('Quarterly report', self::text($first));
        self::assertSame(1, $first->heading);
    }

    public function testRunsKeepTheirLook(): void
    {
        $runs = $this->paragraphs($this->read())[1]->runs;
        $by   = [];

        foreach ($runs as $run) {
            $by[$run->text] = $run;
        }

        self::assertTrue($by['bold']->bold);
        self::assertTrue($by['italic']->italic);
        self::assertTrue($by['underlined']->underline);
        self::assertSame('#c00000', $by['red']->color);
        // Plain neighbours were joined into one run, not left as Word split them.
        self::assertSame('Plain, ', $runs[0]->text);
        self::assertFalse($runs[0]->bold);
    }

    public function testAHyperlinkKeepsItsTarget(): void
    {
        $runs = $this->paragraphs($this->read())[2]->runs;
        $link = array_values(array_filter($runs, static fn ($r): bool => null !== $r->href));

        self::assertCount(1, $link);
        self::assertSame('the project site', $link[0]->text);
        self::assertSame('https://example.com/report', $link[0]->href);
    }

    public function testListsAreNumberedTheWayWordNumbersThem(): void
    {
        $items = array_values(array_filter($this->paragraphs($this->read()), static fn (Paragraph $p): bool => null !== $p->marker));

        self::assertSame(['1.', 'a)', '2.', '•'], array_map(static fn (Paragraph $p): ?string => $p->marker, $items));
        self::assertSame([0, 1, 0, 0], array_map(static fn (Paragraph $p): int => $p->level, $items));
        self::assertSame('Second step', self::text($items[2]));
    }

    public function testATableSpansItsMergedHeader(): void
    {
        $tables = array_values(array_filter($this->read()->blocks, static fn ($b): bool => $b instanceof Table));

        self::assertCount(1, $tables);
        self::assertSame(2, $tables[0]->rows[0][0]->colspan);
        self::assertSame('#d9e2f3', $tables[0]->rows[0][0]->fill);
        self::assertCount(2, $tables[0]->rows[1]);
    }

    public function testAPictureIsReferencedByItsPartName(): void
    {
        $images = [];

        foreach ($this->paragraphs($this->read()) as $paragraph) {
            foreach ($paragraph->runs as $run) {
                if (null !== $run->image) {
                    $images[] = $run->image;
                }
            }
        }

        self::assertSame(['word/media/image1.png'], $images);
    }

    public function testAPageBreakIsABreak(): void
    {
        $blocks = $this->read()->blocks;
        $break  = array_search(null, $blocks, true);

        self::assertIsInt($break);
        self::assertSame('Second page.', self::text($blocks[$break + 1]));
    }

    public function testReadingStopsAtTheBudgetAndSaysSo(): void
    {
        $document = $this->read(max: 3);

        self::assertCount(3, $document->blocks);
        self::assertTrue($document->truncated);
        self::assertFalse($this->read()->truncated);
    }

    /** A link to anything but the web or mail is dropped, the text kept. */
    public function testAJavascriptLinkIsNotALink(): void
    {
        $bytes = str_replace('https://example.com/report', 'javascript:alert(1)', SampleDocuments::docx());

        // The zip is compressed, so the replace above cannot have reached it;
        // build the package with the bad target instead.
        $path = $this->zipFile([
            '_rels/.rels'                  => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="l" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="javascript:alert(1)" TargetMode="External"/></Relationships>',
            'word/document.xml'            => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:body><w:p><w:hyperlink r:id="l"><w:r><w:t>click</w:t></w:r></w:hyperlink></w:p></w:body></w:document>',
        ]);
        unset($bytes);

        $run = (new DocxReader(10))->read($path)->blocks[0]->runs[0];

        self::assertSame('click', $run->text);
        self::assertNull($run->href);
    }

    public function testSomethingThatIsNotAZipIsUnreadable(): void
    {
        $this->expectException(UnreadableDocument::class);

        $this->read('<html>not a document</html>');
    }

    public function testXmlWithADoctypeIsRefused(): void
    {
        $path = $this->zipFile([
            'word/document.xml' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "aaaa">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>',
        ]);

        $this->expectException(UnreadableDocument::class);

        (new DocxReader(10))->read($path);
    }

    // ── What real writers do (found in files from Pages and TextEdit) ───────

    /** A package around a body, with an optional numbering part. */
    private function docxWith(string $body, ?string $numbering = null): TextDocument
    {
        $ns    = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $parts = [
            '_rels/.rels'       => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/document.xml' => sprintf('<?xml version="1.0"?><w:document %s><w:body>%s</w:body></w:document>', $ns, $body),
        ];

        if (null !== $numbering) {
            $parts['word/numbering.xml'] = sprintf('<?xml version="1.0"?><w:numbering %s>%s</w:numbering>', $ns, $numbering);
        }

        return (new DocxReader(100))->read($this->zipFile($parts));
    }

    /**
     * Pages and Word write a list style's use as an abstractNum that holds
     * only `numStyleLink`; the levels are on the one with the matching
     * `styleLink`. Not followed, every numbered list read as bullets.
     */
    public function testAListStyleLinkIsFollowed(): void
    {
        $numbering = '<w:abstractNum w:abstractNumId="0"><w:numStyleLink w:val="Numbered"/></w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="1"><w:styleLink w:val="Numbered"/><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="2"><w:abstractNumId w:val="0"/></w:num>';
        $item = '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="2"/></w:numPr></w:pPr><w:r><w:t>x</w:t></w:r></w:p>';

        $blocks = $this->docxWith($item . $item, $numbering)->blocks;

        self::assertInstanceOf(Paragraph::class, $blocks[1]);
        self::assertSame('2.', $blocks[1]->marker);
    }

    /** A link written as a field — Pages does, and so does Word's own HYPERLINK field. */
    public function testAHyperlinkFieldIsALink(): void
    {
        $body = '<w:p><w:r><w:t xml:space="preserve">See </w:t></w:r>'
            . '<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> HYPERLINK "https://example.com/" </w:instrText></w:r>'
            . '<w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>here</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r>'
            . '<w:r><w:t>.</w:t></w:r></w:p>';

        $runs = $this->docxWith($body)->blocks[0]->runs;

        self::assertSame(['See ', 'here', '.'], array_map(static fn ($r) => $r->text, $runs));
        self::assertSame([null, 'https://example.com/', null], array_map(static fn ($r) => $r->href, $runs));
    }

    /** TextEdit writes list numbers as text between tabs, and the depth only as an indent. */
    public function testAListTypedOutAsTextIsAList(): void
    {
        $body = '<w:p><w:pPr><w:ind w:left="720"/></w:pPr><w:r><w:t xml:space="preserve"></w:t><w:tab/><w:t>1</w:t><w:tab/><w:t>First</w:t></w:r></w:p>'
            . '<w:p><w:pPr><w:ind w:left="1440"/></w:pPr><w:r><w:tab/><w:t>•</w:t><w:tab/><w:t>Inner</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>12</w:t><w:tab/><w:t>apples</w:t></w:r></w:p>';

        $blocks = $this->docxWith($body)->blocks;

        self::assertSame(['1.', 0, 'First'], [$blocks[0]->marker, $blocks[0]->level, self::text($blocks[0])]);
        self::assertSame(['•', 1, 'Inner'], [$blocks[1]->marker, $blocks[1]->level, self::text($blocks[1])]);
        // A number and a tab with no tab before it is a tabbed line, not item 12.
        self::assertNull($blocks[2]->marker);
    }

    /** A title made with type size alone still reads as a title. */
    public function testLargeTextWithoutAStyleIsAHeading(): void
    {
        $body = '<w:p><w:r><w:rPr><w:sz w:val="48"/></w:rPr><w:t>Title</w:t></w:r></w:p>'
            . '<w:p><w:r><w:rPr><w:sz w:val="36"/></w:rPr><w:t>Section</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t xml:space="preserve">Body with one </w:t></w:r><w:r><w:rPr><w:sz w:val="48"/></w:rPr><w:t>big</w:t></w:r><w:r><w:t xml:space="preserve"> word</w:t></w:r></w:p>';

        $blocks = $this->docxWith($body)->blocks;

        self::assertSame([1, 2, 0], array_map(static fn ($b) => $b->heading, $blocks));
    }
}
