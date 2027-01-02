<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Domain\Helper\SampleDocuments;
use App\Service\Mail\Document\DocumentImages;
use PHPUnit\Framework\TestCase;

/**
 * A picture inside a document is served only when it is one: the name a
 * request asks for is checked, and the bytes decide the type.
 */
final class DocumentImagesTest extends TestCase
{
    use ReadsSampleFiles;

    public function testAPictureInThePackageIsServedAsWhatItIs(): void
    {
        $image = (new DocumentImages())->find($this->file(SampleDocuments::docx()), 'word/media/image1.png');

        self::assertNotNull($image);
        self::assertSame('image/png', $image['type']);
        self::assertSame(SampleDocuments::png(), $image['bytes']);
    }

    public function testNothingButPicturesComesOut(): void
    {
        $path   = $this->file(SampleDocuments::docx());
        $images = new DocumentImages();

        self::assertNull($images->find($path, 'word/document.xml'));
        self::assertNull($images->find($path, '../word/media/image1.png'));
        self::assertNull($images->find($path, 'word/media/missing.png'));
    }

    public function testAPartNamedLikeAPictureMustBeOne(): void
    {
        $path = $this->zipFile(['word/media/evil.png' => '<html><script>alert(1)</script></html>']);

        self::assertNull((new DocumentImages())->find($path, 'word/media/evil.png'));
    }
}
