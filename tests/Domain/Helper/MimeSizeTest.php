<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\MimeSize;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * The size a message has on the wire (#1205), counted and estimated.
 *
 * The estimate is what Send is refused by before a byte is built, so it is
 * pinned against the real thing: never more than a little off, and never
 * under for a message that is mostly attachment — the case a limit is about.
 */
final class MimeSizeTest extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'empty'           => [0];
        yield 'one byte'        => [1];
        yield 'one line'        => [57];
        yield 'past one line'   => [58];
        yield 'a megabyte'      => [1024 * 1024];
        yield 'an odd size'     => [3 * 1024 * 1024 + 7];
    }

    #[DataProvider('sizes')]
    public function testBase64IsWhatSymfonyWritesForThatManyBytes(int $bytes): void
    {
        // Lines of 76 and a line break after each, the last one included.
        $written = 0 === $bytes ? '' : chunk_split(base64_encode(str_repeat("\xA5", $bytes)), 76, "\r\n");

        self::assertSame(strlen($written), MimeSize::base64($bytes));
    }

    public function testTheEstimateOfAMessageWithAFileIsCloseToItsBuiltSizeAndNotUnder(): void
    {
        $bytes = 3 * 1024 * 1024 + 11;
        $file  = random_bytes($bytes);

        $email = new Email()
            ->from('me@example.test')
            ->to('you@example.test', 'them@example.test')
            ->subject('Holiday pictures')
            ->html('<p>Here they are.</p>')
            ->text('Here they are.')
            ->attach($file, 'pictures.zip', 'application/zip');

        $draft               = new Message();
        $draft->subject      = 'Holiday pictures';
        $draft->toAddresses  = [['name' => '', 'address' => 'you@example.test'], ['name' => '', 'address' => 'them@example.test']];
        $draft->bodyHtml     = '<p>Here they are.</p>';
        $draft->bodyText     = 'Here they are.';

        $part              = new MessagePart();
        $part->filename    = 'pictures.zip';
        $part->contentType = 'application/zip';
        $part->size        = $bytes;
        $draft->addMessagePart($part);

        $measured = MimeSize::measure($email);
        $estimate = MimeSize::estimate($draft);

        self::assertGreaterThanOrEqual($measured, $estimate);
        self::assertLessThan($measured * 1.01, $estimate, 'within one per cent');
    }

    public function testABodyWithEscapesCountsThem(): void
    {
        $plain           = new Message();
        $plain->bodyHtml = str_repeat('a', 1000);

        $umlauts           = new Message();
        $umlauts->bodyHtml = str_repeat('ä', 500);

        self::assertGreaterThan(MimeSize::estimate($plain), MimeSize::estimate($umlauts), 'each byte of ä is three as quoted-printable');
    }
}
