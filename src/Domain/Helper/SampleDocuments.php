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
