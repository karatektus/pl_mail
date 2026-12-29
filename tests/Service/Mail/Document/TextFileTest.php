<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Service\Mail\Document\TextFile;
use PHPUnit\Framework\TestCase;

/** A text attachment's bytes as UTF-8, whatever they were written in. */
final class TextFileTest extends TestCase
{
    use ReadsSampleFiles;

    public function testUtf16WithAByteOrderMark(): void
    {
        $bytes = "\xFF\xFE" . mb_convert_encoding("Grüße\n", 'UTF-16LE', 'UTF-8');

        self::assertSame("Grüße\n", TextFile::decode($bytes, null));
    }

    public function testUtf16WithoutAMarkIsRecognisedByItsZeros(): void
    {
        self::assertSame('Hello world, this is text', TextFile::decode(mb_convert_encoding('Hello world, this is text', 'UTF-16LE', 'UTF-8'), null));
    }

    public function testTheUtf8MarkIsDropped(): void
    {
        self::assertSame('ä', TextFile::decode("\xEF\xBB\xBFä", null));
    }

    public function testTheDeclaredCharsetIsUsed(): void
    {
        self::assertSame('Grüße', TextFile::decode("Gr\xFC\xDFe", 'iso-8859-1'));
    }

    public function testALongFileIsCutAtALineEnd(): void
    {
        $result = TextFile::read($this->file(str_repeat("line\n", 100)), null, 52);

        self::assertTrue($result['truncated']);
        self::assertSame(str_repeat("line\n", 10), $result['text'] . "\n");
    }
}
