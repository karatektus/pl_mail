<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use ZipArchive;

/**
 * Small, valid office documents, built rather than committed — SamplePdf's
 * sibling, for the document viewer's fixtures and its tests.
 *
 * Each one carries the things its reader has to get right, and the tests
 * assert on exactly these, so the two change together:
 *
 *   docx  a heading, bold/italic/underlined runs, a coloured run, a link, a
 *         two-level numbered list, a bullet list, a table with a merged
 *         cell, a picture, a page break
 *   xlsx  two sheets (and a hidden third), shared strings, a date, a
 *         currency amount, a percentage, a bold filled header merged across
 *         two columns, a formula's cached value, a hidden column
 *   odt   a heading, a bold span, a numbered list, a table
 *   ods   two sheets, a formatted value (displayed text beside the value),
 *         a merged cell, the million repeated empty rows LibreOffice ends
 *         every sheet with
 *   rtf   bold and italic, a code-page umlaut, a \u character, a table
 *   csv   semicolon-separated, as German Excel writes it, with a quoted
 *         field holding the separator and a line break
 *   pptx  three slides, the second hidden: a title, a bulleted body with a
 *         second level, a numbered text box, a table, a picture, speaker
 *         notes, and a footer placeholder that must not show
 *   odp   two slides: a title and an outline list, then a table and notes
 *   zip   files in folders without folder entries, an encrypted file, and
 *         the __MACOSX junk macOS adds
 *
 * Package parts are written by hand for the reason SamplePdf gives for its
 * syntax: the server has no office library and is not gaining one for
 * sample data. Office's own boilerplate (themes, settings, app properties)
 * is left out; Word, Excel and LibreOffice all open these without it.
 */
final readonly class SampleDocuments
{
    private const string W  = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private const string ODF = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
        . ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
        . ' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
        . ' xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0"'
        . ' xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0"'
        . ' xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0"'
        . ' xmlns:xlink="http://www.w3.org/1999/xlink" office:version="1.3"';

    /** An 8×8 red square: big enough to see, small enough to inline. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR42mO4YGCAFTEMLQkA2ntMAZZ5tYQAAAAASUVORK5CYII=';

    public static function png(): string
    {
        return (string) base64_decode(self::PNG, true);
    }

    public static function docx(): string
    {
        $document = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <w:document %s xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">
            <w:body>
            <w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Quarterly report</w:t></w:r></w:p>
            <w:p><w:r><w:t xml:space="preserve">Plain, </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>bold</w:t></w:r><w:r><w:t xml:space="preserve">, </w:t></w:r><w:r><w:rPr><w:i/></w:rPr><w:t>italic</w:t></w:r><w:r><w:t xml:space="preserve">, </w:t></w:r><w:r><w:rPr><w:u w:val="single"/></w:rPr><w:t>underlined</w:t></w:r><w:r><w:t xml:space="preserve"> and </w:t></w:r><w:r><w:rPr><w:color w:val="C00000"/></w:rPr><w:t>red</w:t></w:r><w:r><w:t>.</w:t></w:r></w:p>
            <w:p><w:r><w:t xml:space="preserve">Read more at </w:t></w:r><w:hyperlink r:id="rIdLink"><w:r><w:t>the project site</w:t></w:r></w:hyperlink><w:r><w:t>.</w:t></w:r></w:p>
            <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>First step</w:t></w:r></w:p>
            <w:p><w:pPr><w:numPr><w:ilvl w:val="1"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>A detail of it</w:t></w:r></w:p>
            <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Second step</w:t></w:r></w:p>
            <w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="2"/></w:numPr></w:pPr><w:r><w:t>A bullet</w:t></w:r></w:p>
            <w:tbl>
              <w:tr><w:tc><w:tcPr><w:gridSpan w:val="2"/><w:shd w:fill="D9E2F3"/></w:tcPr><w:p><w:r><w:t>Region totals</w:t></w:r></w:p></w:tc></w:tr>
              <w:tr><w:tc><w:p><w:r><w:t>North</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>1,200</w:t></w:r></w:p></w:tc></w:tr>
            </w:tbl>
            <w:p><w:r><w:drawing><wp:inline><wp:extent cx="76200" cy="76200"/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:blipFill><a:blip r:embed="rIdImage"/></pic:blipFill></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>
            <w:p><w:r><w:br w:type="page"/></w:r></w:p>
            <w:p><w:r><w:t>Second page.</w:t></w:r></w:p>
            <w:sectPr/>
            </w:body>
            </w:document>
            XML;

        $styles = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <w:styles %s>
            <w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:rPr><w:b/></w:rPr></w:style>
            </w:styles>
            XML;

        $numbering = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <w:numbering %s>
            <w:abstractNum w:abstractNumId="0">
              <w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%%1."/></w:lvl>
              <w:lvl w:ilvl="1"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%%2)"/></w:lvl>
            </w:abstractNum>
            <w:abstractNum w:abstractNumId="1">
              <w:lvl w:ilvl="0"><w:numFmt w:val="bullet"/><w:lvlText w:val="&#xF0B7;"/></w:lvl>
            </w:abstractNum>
            <w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>
            <w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>
            </w:numbering>
            XML;

        return self::zip([
            '[Content_Types].xml'          => self::contentTypes([
                '/word/document.xml'  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
                '/word/styles.xml'    => 'application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml',
                '/word/numbering.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml',
            ]),
            '_rels/.rels'                  => self::rels(['rId1' => ['officeDocument', 'word/document.xml']]),
            'word/_rels/document.xml.rels' => self::rels([
                'rIdStyles'    => ['styles', 'styles.xml'],
                'rIdNumbering' => ['numbering', 'numbering.xml'],
                'rIdImage'     => ['image', 'media/image1.png'],
                'rIdLink'      => ['hyperlink', 'https://example.com/report', true],
            ]),
            'word/document.xml'            => sprintf($document, self::W),
            'word/styles.xml'              => sprintf($styles, self::W),
            'word/numbering.xml'           => sprintf($numbering, self::W),
            'word/media/image1.png'        => self::png(),
        ]);
    }

    public static function xlsx(): string
    {
        $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

        $workbook = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <workbook {$ns}><sheets>
            <sheet name="Budget" sheetId="1" r:id="rId1"/>
            <sheet name="Secret" sheetId="2" state="hidden" r:id="rId2"/>
            <sheet name="Notes" sheetId="3" r:id="rId3"/>
            </sheets></workbook>
            XML;

        // Style 1: bold on a blue fill, centred. 2: a date (built-in 14).
        // 3: euros with two decimals. 4: a percentage (built-in 10).
        $styles = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <styleSheet {$ns}>
            <numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00\ &quot;€&quot;"/></numFmts>
            <fonts count="2"><font/><font><b/><color rgb="FFFFFFFF"/></font></fonts>
            <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1F4E79"/></patternFill></fill></fills>
            <cellXfs count="5">
              <xf numFmtId="0" fontId="0" fillId="0"/>
              <xf numFmtId="0" fontId="1" fillId="2"><alignment horizontal="center"/></xf>
              <xf numFmtId="14" fontId="0" fillId="0"/>
              <xf numFmtId="164" fontId="0" fillId="0"/>
              <xf numFmtId="10" fontId="0" fillId="0"/>
            </cellXfs>
            </styleSheet>
            XML;

        $strings = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <sst {$ns} count="6" uniqueCount="6">
            <si><t>Budget 2027</t></si><si><t>Date</t></si><si><t>Amount</t></si>
            <si><r><t>Rich </t></r><r><rPr><b/></rPr><t>text</t></r></si><si><t>Hidden column</t></si><si><t>Remember the milk</t></si>
            </sst>
            XML;

        // Column C is hidden; A1:B1 is merged; B4 is a formula whose cached
        // value is all a reader without a calculation engine can show.
        $sheet1 = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <worksheet {$ns}>
            <cols><col min="1" max="1" width="14" customWidth="1"/><col min="3" max="3" width="9" hidden="1"/></cols>
            <sheetData>
            <row r="1"><c r="A1" s="1" t="s"><v>0</v></c><c r="B1" s="1"/></row>
            <row r="2"><c r="A2" t="s"><v>1</v></c><c r="B2" t="s"><v>2</v></c><c r="C2" t="s"><v>4</v></c></row>
            <row r="3"><c r="A3" s="2"><v>46388</v></c><c r="B3" s="3"><v>1234.5</v></c></row>
            <row r="4"><c r="A4" t="s"><v>3</v></c><c r="B4" s="4"><f>B3/10000</f><v>0.12345</v></c><c r="D4" t="b"><v>1</v></c></row>
            </sheetData>
            <mergeCells count="1"><mergeCell ref="A1:B1"/></mergeCells>
            </worksheet>
            XML;

        $sheet2 = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <worksheet {$ns}><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Not for your eyes</t></is></c></row></sheetData></worksheet>
            XML;

        $sheet3 = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <worksheet {$ns}><sheetData><row r="2"><c r="B2" t="s"><v>5</v></c></row></sheetData></worksheet>
            XML;

        return self::zip([
            '[Content_Types].xml'        => self::contentTypes([
                '/xl/workbook.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
            ]),
            '_rels/.rels'                => self::rels(['rId1' => ['officeDocument', 'xl/workbook.xml']]),
            'xl/_rels/workbook.xml.rels' => self::rels([
                'rId1'       => ['worksheet', 'worksheets/sheet1.xml'],
                'rId2'       => ['worksheet', 'worksheets/sheet2.xml'],
                'rId3'       => ['worksheet', 'worksheets/sheet3.xml'],
                'rIdStyles'  => ['styles', 'styles.xml'],
                'rIdStrings' => ['sharedStrings', 'sharedStrings.xml'],
            ]),
            'xl/workbook.xml'            => $workbook,
            'xl/styles.xml'              => $styles,
            'xl/sharedStrings.xml'       => $strings,
            'xl/worksheets/sheet1.xml'   => $sheet1,
            'xl/worksheets/sheet2.xml'   => $sheet2,
            'xl/worksheets/sheet3.xml'   => $sheet3,
        ]);
    }

    public static function odt(): string
    {
        $content = sprintf(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <office:document-content %s>
            <office:automatic-styles>
              <style:style style:name="T1" style:family="text"><style:text-properties fo:font-weight="bold"/></style:style>
              <text:list-style style:name="L1"><text:list-level-style-number text:level="1" style:num-format="1" style:num-suffix="."/></text:list-style>
            </office:automatic-styles>
            <office:body><office:text>
              <text:h text:outline-level="1">Minutes</text:h>
              <text:p>Attending: <text:span text:style-name="T1">everyone</text:span>,   on time.</text:p>
              <text:list text:style-name="L1">
                <text:list-item><text:p>Budget approved</text:p></text:list-item>
                <text:list-item><text:p>Next meeting in May</text:p></text:list-item>
              </text:list>
              <table:table table:name="Votes">
                <table:table-column table:number-columns-repeated="2"/>
                <table:table-row><table:table-cell><text:p>Yes</text:p></table:table-cell><table:table-cell><text:p>7</text:p></table:table-cell></table:table-row>
              </table:table>
            </office:text></office:body>
            </office:document-content>
            XML, self::ODF);

        return self::odf('application/vnd.oasis.opendocument.text', $content);
    }

    public static function ods(): string
    {
        $content = sprintf(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <office:document-content %s>
            <office:automatic-styles>
              <style:style style:name="ce1" style:family="table-cell"><style:table-cell-properties fo:background-color="#ffff00"/><style:text-properties fo:font-weight="bold"/></style:style>
            </office:automatic-styles>
            <office:body><office:spreadsheet>
              <table:table table:name="Stock">
                <table:table-column table:number-columns-repeated="1024"/>
                <table:table-row>
                  <table:table-cell table:style-name="ce1" table:number-columns-spanned="2" office:value-type="string"><text:p>Inventory</text:p></table:table-cell>
                  <table:covered-table-cell/>
                  <table:table-cell table:number-columns-repeated="1022"/>
                </table:table-row>
                <table:table-row>
                  <table:table-cell office:value-type="string"><text:p>Apples</text:p></table:table-cell>
                  <table:table-cell office:value-type="currency" office:currency="EUR" office:value="3.5"><text:p>3,50 €</text:p></table:table-cell>
                  <table:table-cell table:number-columns-repeated="1022"/>
                </table:table-row>
                <table:table-row table:number-rows-repeated="1048574"><table:table-cell table:number-columns-repeated="1024"/></table:table-row>
              </table:table>
              <table:table table:name="Empty"><table:table-row><table:table-cell/></table:table-row></table:table>
            </office:spreadsheet></office:body>
            </office:document-content>
            XML, self::ODF);

        return self::odf('application/vnd.oasis.opendocument.spreadsheet', $content);
    }

    public static function rtf(): string
    {
        return '{\rtf1\ansi\ansicpg1252\deff0{\fonttbl{\f0\fswiss\fcharset0 Arial;}}'
            . '{\colortbl;\red192\green0\blue0;}'
            . '\pard\plain Gr\\\'fc\\\'dfe aus {\b M\\\'fcnchen}, {\i kursiv} und {\cf1 rot}.\par'
            . '\pard Euro: \u8364?.\par'
            . '\trowd\cellx2000\cellx4000\pard\intbl Name\cell Wert\cell\row'
            . '\trowd\cellx2000\cellx4000\pard\intbl Anna\cell 42\cell\row'
            . '\pard Ende.\par}';
    }

    public static function pptx(): string
    {
        $ns = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';

        $presentation = <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <p:presentation {$ns}><p:sldIdLst><p:sldId id="256" r:id="rId1"/><p:sldId id="257" r:id="rId2"/><p:sldId id="258" r:id="rId3"/></p:sldIdLst></p:presentation>
            XML;

        $shape = static fn (string $ph, string $paragraphs): string => sprintf(
            '<p:sp><p:nvSpPr><p:cNvPr id="2" name="s"/><p:cNvSpPr/><p:nvPr>%s</p:nvPr></p:nvSpPr><p:spPr/><p:txBody><a:bodyPr/>%s</p:txBody></p:sp>',
            $ph,
            $paragraphs,
        );

        $slide1 = sprintf(<<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <p:sld {$ns}><p:cSld><p:spTree>
            %s%s%s%s
            <p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="5" name="t"/><p:cNvGraphicFramePr/><p:nvPr/></p:nvGraphicFramePr><p:xfrm/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table"><a:tbl>
              <a:tr h="1"><a:tc gridSpan="2"><a:txBody><a:bodyPr/><a:p><a:r><a:t>Results</a:t></a:r></a:p></a:txBody></a:tc><a:tc hMerge="1"><a:txBody><a:bodyPr/><a:p/></a:txBody></a:tc></a:tr>
              <a:tr h="1"><a:tc><a:txBody><a:bodyPr/><a:p><a:r><a:t>Q1</a:t></a:r></a:p></a:txBody></a:tc><a:tc><a:txBody><a:bodyPr/><a:p><a:r><a:t>+12%%</a:t></a:r></a:p></a:txBody></a:tc></a:tr>
            </a:tbl></a:graphicData></a:graphic></p:graphicFrame>
            <p:pic><p:nvPicPr><p:cNvPr id="6" name="p"/><p:cNvPicPr/><p:nvPr/></p:nvPicPr><p:blipFill><a:blip r:embed="rIdImage"/></p:blipFill><p:spPr/></p:pic>
            </p:spTree></p:cSld></p:sld>
            XML,
            $shape('<p:ph type="title"/>', '<a:p><a:r><a:t>Launch plan</a:t></a:r></a:p>'),
            $shape('<p:ph idx="1"/>', '<a:p><a:r><a:rPr b="1"/><a:t>Ship in May</a:t></a:r></a:p><a:p><a:pPr lvl="1"/><a:r><a:t>Beta in April</a:t></a:r></a:p><a:p><a:pPr><a:buNone/></a:pPr><a:r><a:t>No bullet here</a:t></a:r></a:p>'),
            $shape('', '<a:p><a:pPr><a:buAutoNum type="arabicPeriod"/></a:pPr><a:r><a:t>Design</a:t></a:r></a:p><a:p><a:pPr><a:buAutoNum type="arabicPeriod"/></a:pPr><a:r><a:t>Build</a:t></a:r></a:p>'),
            $shape('<p:ph type="ftr"/>', '<a:p><a:r><a:t>Confidential footer</a:t></a:r></a:p>'),
        );

        $slide2 = sprintf(<<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <p:sld {$ns} show="0"><p:cSld><p:spTree>%s</p:spTree></p:cSld></p:sld>
            XML, $shape('<p:ph type="title"/>', '<a:p><a:r><a:t>Hidden slide</a:t></a:r></a:p>'));

        $slide3 = sprintf(<<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <p:sld {$ns}><p:cSld><p:spTree>%s%s</p:spTree></p:cSld></p:sld>
            XML,
            $shape('<p:ph type="ctrTitle"/>', '<a:p><a:r><a:t>Questions?</a:t></a:r></a:p>'),
            $shape('<p:ph type="subTitle" idx="1"/>', '<a:p><a:r><a:t xml:space="preserve">Write to </a:t></a:r><a:r><a:rPr><a:hlinkClick r:id="rIdMail"/></a:rPr><a:t>the team</a:t></a:r></a:p>'),
        );

        $notes = sprintf(<<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <p:notes {$ns}><p:cSld><p:spTree>%s%s</p:spTree></p:cSld></p:notes>
            XML,
            $shape('<p:ph type="sldImg"/>', ''),
            $shape('<p:ph type="body" idx="1"/>', '<a:p><a:r><a:t>Mention the budget.</a:t></a:r></a:p>'),
        );

        return self::zip([
            '[Content_Types].xml'                => self::contentTypes([
                '/ppt/presentation.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
            ]),
            '_rels/.rels'                        => self::rels(['rId1' => ['officeDocument', 'ppt/presentation.xml']]),
            'ppt/_rels/presentation.xml.rels'    => self::rels([
                'rId1' => ['slide', 'slides/slide1.xml'],
                'rId2' => ['slide', 'slides/slide2.xml'],
                'rId3' => ['slide', 'slides/slide3.xml'],
            ]),
            'ppt/presentation.xml'               => $presentation,
            'ppt/slides/_rels/slide1.xml.rels'   => self::rels([
                'rIdImage' => ['image', '../media/image1.png'],
                'rIdNotes' => ['notesSlide', '../notesSlides/notesSlide1.xml'],
            ]),
            'ppt/slides/_rels/slide3.xml.rels'   => self::rels(['rIdMail' => ['hyperlink', 'mailto:team@example.com', true]]),
            'ppt/slides/slide1.xml'              => $slide1,
            'ppt/slides/slide2.xml'              => $slide2,
            'ppt/slides/slide3.xml'              => $slide3,
            'ppt/notesSlides/notesSlide1.xml'    => $notes,
            'ppt/media/image1.png'               => self::png(),
        ]);
    }

    public static function odp(): string
    {
        $content = sprintf(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <office:document-content %s xmlns:presentation="urn:oasis:names:tc:opendocument:xmlns:presentation:1.0">
            <office:automatic-styles>
              <style:style style:name="dp-hidden" style:family="drawing-page"><style:drawing-page-properties presentation:visibility="hidden"/></style:style>
            </office:automatic-styles>
            <office:body><office:presentation>
              <draw:page draw:name="One">
                <draw:frame presentation:class="title"><draw:text-box><text:p>Roadmap</text:p></draw:text-box></draw:frame>
                <draw:frame presentation:class="outline"><draw:text-box><text:list><text:list-item><text:p>Research</text:p></text:list-item><text:list-item><text:p>Prototype</text:p></text:list-item></text:list></draw:text-box></draw:frame>
                <draw:frame presentation:class="footer"><draw:text-box><text:p>Footer text</text:p></draw:text-box></draw:frame>
              </draw:page>
              <draw:page draw:name="Hidden" draw:style-name="dp-hidden">
                <draw:frame presentation:class="title"><draw:text-box><text:p>Not shown</text:p></draw:text-box></draw:frame>
              </draw:page>
              <draw:page draw:name="Two">
                <draw:frame presentation:class="table"><table:table><table:table-row><table:table-cell><text:p>Owner</text:p></table:table-cell><table:table-cell><text:p>Anna</text:p></table:table-cell></table:table-row></table:table></draw:frame>
                <presentation:notes>
                  <draw:page-thumbnail/>
                  <draw:frame presentation:class="notes"><draw:text-box><text:p>Ask about dates.</text:p></draw:text-box></draw:frame>
                </presentation:notes>
              </draw:page>
            </office:presentation></office:body>
            </office:document-content>
            XML, self::ODF);

        return self::odf('application/vnd.oasis.opendocument.presentation', $content);
    }

    /**
     * A zip archive. The encrypted entry needs ZipArchive's AES support,
     * which every build of the image has; it is what makes "listed even
     * when locked" testable.
     */
    public static function archive(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sample-zip');
        $zip  = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('Invoices/2026/january.pdf', str_repeat('x', 2048));
        $zip->addFromString('Invoices/2026/february.pdf', str_repeat('x', 4096));
        $zip->addFromString('Invoices/2026/file10.txt', 'ten');
        $zip->addFromString('Invoices/2026/file2.txt', 'two');
        $zip->addFromString('readme.txt', 'Read me first.');
        $zip->addFromString('secret.txt', 'top secret');
        $zip->setEncryptionName('secret.txt', ZipArchive::EM_AES_256, 'sample-password');
        $zip->addFromString('__MACOSX/._readme.txt', 'resource fork');
        $zip->addFromString('.DS_Store', 'finder');
        $zip->close();

        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /**
     * A tar archive in every dialect TarReader reads: a ustar entry whose
     * path needs the 155-byte prefix, a GNU long name (`L`), a PAX path with
     * a non-ASCII name and an mtime (`x`), a directory, a symlink, an entry
     * stored twice (the second wins), and macOS's `._` junk. Gzipped when
     * $gzip is set.
     */
    public static function tar(bool $gzip = false): string
    {
        $time   = 1798000000; // 2026-12-23
        $deep   = str_repeat('deep/', 25) . 'nested.txt'; // 135 chars: needs the prefix
        $long   = 'reports/' . str_repeat('a-very-long-file-name-', 6) . 'end.txt'; // > 100 chars
        $bytes  = self::tarEntry('reports/', '', '5', $time);
        $bytes .= self::tarEntry('reports/summary.txt', 'old', '0', $time);
        $bytes .= self::tarEntry('reports/summary.txt', 'the newer summary', '0', $time);
        $bytes .= self::tarEntry($deep, 'deep', '0', $time);
        $bytes .= self::tarEntry('././@LongLink', $long . "\0", 'L', 0);
        $bytes .= self::tarEntry(substr($long, 0, 99), str_repeat('x', 1000), '0', $time);
        $pax    = self::paxRecord('path', 'Grüße/Ärger.txt') . self::paxRecord('mtime', '1700000000.5');
        $bytes .= self::tarEntry('PaxHeader/x', $pax, 'x', 0);
        $bytes .= self::tarEntry('Gr__e/_rger.txt', 'umlauts', '0', $time);
        $bytes .= self::tarEntry('latest', '', '2', $time, 'reports/summary.txt');
        $bytes .= self::tarEntry('._latest', 'apple double', '0', $time);
        $bytes .= str_repeat("\0", 1024);
        $bytes .= str_repeat("\0", (10240 - strlen($bytes) % 10240) % 10240); // tar's record

        return true === $gzip ? (string) gzencode($bytes) : $bytes;
    }

    private static function tarEntry(string $name, string $data, string $type, int $mtime, string $link = ''): string
    {
        $prefix = '';

        if (strlen($name) > 100) {
            $cut    = strrpos(substr($name, 0, 155), '/');
            $prefix = substr($name, 0, (int) $cut);
            $name   = substr($name, (int) $cut + 1);
        }

        $header = str_pad($name, 100, "\0")
            . sprintf("%07o\0", 0644)
            . sprintf("%07o\0", 0)
            . sprintf("%07o\0", 0)
            . sprintf("%011o\0", strlen($data))
            . sprintf("%011o\0", $mtime)
            . '        '
            . $type
            . str_pad($link, 100, "\0")
            . "ustar\0" . '00'
            . str_repeat("\0", 64) // owner and group names
            . str_repeat("\0", 16) // device numbers
            . str_pad($prefix, 155, "\0")
            . str_repeat("\0", 12);
        $sum    = array_sum(unpack('C*', $header) ?: []);
        $header = substr($header, 0, 148) . sprintf("%06o\0 ", $sum) . substr($header, 156);

        return $header . $data . str_repeat("\0", (512 - strlen($data) % 512) % 512);
    }

    private static function paxRecord(string $key, string $value): string
    {
        $body   = ' ' . $key . '=' . $value . "\n";
        $length = strlen($body) + 1;

        while (strlen($length . $body) !== $length) {
            $length = strlen($length . $body);
        }

        return $length . $body;
    }

    /**
     * A RAR 5 archive, data stored as is (RarReader never looks at it): a
     * folder, a file in it with its date in the fixed field, a non-ASCII
     * name with a Windows FILETIME record, an encrypted file, and an
     * end-of-archive block.
     */
    public static function rar5(): string
    {
        $bytes  = "Rar!\x1A\x07\x01\x00";
        $bytes .= self::rar5Block(1, 0, "\x00"); // main archive header, no flags
        $bytes .= self::rar5File('Photos', 0, '', 0x01);
        $bytes .= self::rar5File('Photos/beach.jpg', 1798000000, str_repeat('j', 3000));
        $filetime = pack('P', (1700000000 + 11644473600) * 10000000);
        $bytes .= self::rar5File('Notizen/Grüße.txt', null, 'hallo', 0, self::rar5Extra(3, "\x02" . $filetime));
        $bytes .= self::rar5File('private.key', 1798000000, str_repeat('k', 64), 0, self::rar5Extra(1, str_repeat("\0", 16)));
        $bytes .= self::rar5Block(5, 0, "\x00");

        return $bytes;
    }

    private static function rar5File(string $name, ?int $mtime, string $data, int $fileFlags = 0, string $extra = ''): string
    {
        $flags = $fileFlags | (null !== $mtime ? 0x02 : 0);
        $body  = self::vint($flags)
            . self::vint(strlen($data))
            . self::vint(0x20) // attributes
            . (null !== $mtime ? pack('V', $mtime) : '')
            . self::vint(0) // compression: stored
            . self::vint(0) // host OS: Windows
            . self::vint(strlen($name)) . $name;

        return self::rar5Block(2, 0, $body, $extra, $data, true);
    }

    private static function rar5Extra(int $type, string $data): string
    {
        $record = self::vint($type) . $data;

        return self::vint(strlen($record)) . $record;
    }

    /** A file block always carries a data size, 0 for a folder, as RAR writes it. */
    private static function rar5Block(int $type, int $flags, string $body, string $extra = '', string $data = '', bool $hasData = false): string
    {
        $hasData = $hasData || '' !== $data;
        $flags  |= ('' !== $extra ? 0x01 : 0) | ($hasData ? 0x02 : 0);
        $header  = self::vint($type) . self::vint($flags)
            . ('' !== $extra ? self::vint(strlen($extra)) : '')
            . ($hasData ? self::vint(strlen($data)) : '')
            . $body . $extra;
        $sized  = self::vint(strlen($header)) . $header;

        return pack('V', crc32($sized)) . $sized . $data;
    }

    private static function vint(int $value): string
    {
        $out = '';

        do {
            $byte    = $value & 0x7F;
            $value >>= 7;
            $out    .= chr($byte | ($value > 0 ? 0x80 : 0));
        } while ($value > 0);

        return $out;
    }

    /**
     * A RAR 4 archive, data stored: a folder, a file with a DOS date, a
     * name in RAR 4's packed Unicode form, and an encrypted file.
     */
    public static function rar4(): string
    {
        $bytes  = "Rar!\x1A\x07\x00";
        $bytes .= self::rar4Block(0x73, 0x0000, str_repeat("\0", 6)); // main header
        $bytes .= self::rar4File('Docs', '', 0x00E0, 0);
        $dos    = (46 << 25) | (12 << 21) | (23 << 16) | (14 << 11) | (30 << 5); // 2026-12-23 14:30
        $bytes .= self::rar4File('Docs\\plan.txt', str_repeat('p', 700), 0, $dos);
        // "Ärger.txt": OEM name "Arger.txt", then the packed form — high
        // byte 0x00, flags 01 00 00 00 (Ä as one byte under the high byte,
        // then three plain bytes), then flags 11 and a run of 3 + 2 = 5
        // characters copied from the OEM name ("r.txt").
        $packed = "\x00" . "\x40" . "\xC4" . 'r' . 'g' . 'e' . "\xC0" . "\x03";
        $bytes .= self::rar4File("Arger.txt\0" . $packed, 'x', 0x0200, $dos);
        $bytes .= self::rar4File('locked.bin', str_repeat('l', 16), 0x0004, $dos);
        $bytes .= self::rar4Block(0x7B, 0x4000, '');

        return $bytes;
    }

    private static function rar4File(string $name, string $data, int $flags, int $dosTime): string
    {
        $body = pack('V', strlen($data)) // packed size
            . pack('V', strlen($data))   // unpacked size
            . "\x02"                     // host OS: Windows
            . pack('V', crc32($data))
            . pack('V', $dosTime)
            . "\x14"                     // version 2.0
            . "\x30"                     // method: store
            . pack('v', strlen($name))
            . pack('V', 0x20)            // attributes
            . $name;

        return self::rar4Block(0x74, $flags | 0x8000, $body) . $data;
    }

    private static function rar4Block(int $type, int $flags, string $body): string
    {
        $header = chr($type) . pack('v', $flags) . pack('v', 7 + strlen($body)) . $body;

        return pack('v', crc32($header) & 0xFFFF) . $header;
    }

    public static function csv(): string
    {
        return "Name;Betrag;Notiz\r\nAnna;1.234,50;\"Miete; Januar\"\r\nBen;99;\"zwei\r\nZeilen\"\r\n";
    }

    // ── Packaging ───────────────────────────────────────────────────────────

    /** @param array<string, string> $overrides part name → content type */
    private static function contentTypes(array $overrides): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>';

        foreach ($overrides as $part => $type) {
            $xml .= sprintf('<Override PartName="%s" ContentType="%s"/>', $part, $type);
        }

        return $xml . '</Types>';
    }

    /** @param array<string, array{0: string, 1: string, 2?: bool}> $relationships id → [type, target, external] */
    private static function rels(array $relationships): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        foreach ($relationships as $id => $relationship) {
            $xml .= sprintf(
                '<Relationship Id="%s" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/%s" Target="%s"%s/>',
                $id,
                $relationship[0],
                htmlspecialchars($relationship[1], ENT_XML1),
                true === ($relationship[2] ?? false) ? ' TargetMode="External"' : '',
            );
        }

        return $xml . '</Relationships>';
    }

    /**
     * An OpenDocument package. The mimetype entry goes first and stored, as
     * the specification asks; LibreOffice is lenient about it, other readers
     * are not.
     */
    private static function odf(string $mimetype, string $content): string
    {
        return self::zip([
            'mimetype'              => $mimetype,
            'META-INF/manifest.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.3">'
                . sprintf('<manifest:file-entry manifest:full-path="/" manifest:media-type="%s"/>', $mimetype)
                . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                . '</manifest:manifest>',
            'content.xml'           => $content,
        ], 'mimetype');
    }

    /** @param array<string, string> $entries */
    private static function zip(array $entries, ?string $stored = null): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sample-document');
        $zip  = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);

            if ($name === $stored) {
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }

        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
