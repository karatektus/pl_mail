<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Domain\Helper\SampleDocuments;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Jmap\Blob\BlobId;
use App\Jmap\Method\Mail\AttachmentPreviewGetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Service\Mail\Document\AppPreviewGrant;
use App\Service\Mail\Document\DocumentPreviewer;
use App\Tests\Jmap\JmapTestCase;

/**
 * AttachmentPreview/get (#1404): which of three answers an attachment gets.
 *
 * The claims: a document is a page with a signed URL the grant reader
 * accepts for this user and this part; an archive is its listing as data; a
 * file with no reader, still sealed or too large is `none` with a reason
 * rather than a page that fails; and another account's attachment is
 * notFound rather than a page anybody with the URL could open.
 */
final class AttachmentPreviewGetMethodTest extends JmapTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = self::getContainer()->getParameter('kernel.project_dir') . '/var/test-app-preview-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o775, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);

        parent::tearDown();
    }

    public function testADocumentIsAPageWhoseGrantNamesThisUserAndPart(): void
    {
        $part   = $this->part('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'report.docx', SampleDocuments::docx());
        $answer = $this->get([$this->blob($part)])['list'][0];

        self::assertSame('page', $answer['kind']);
        self::assertSame('docx', $answer['format']);
        self::assertMatchesRegularExpression('#^https?://[^/]+/app-preview/[0-9a-f.]+$#', $answer['url']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $answer['expires']);

        $grant = substr($answer['url'], (int) strrpos($answer['url'], '/') + 1);
        self::assertSame(
            ['user' => $this->user->id, 'part' => $part->id],
            self::getContainer()->get(AppPreviewGrant::class)->read($grant),
        );
    }

    public function testAnArchiveIsItsListingAsData(): void
    {
        $part    = $this->part('application/zip', 'files.zip', SampleDocuments::archive());
        $answer  = $this->get([$this->blob($part)])['list'][0];
        $archive = $answer['archive'];

        self::assertSame('archive', $answer['kind']);
        self::assertArrayNotHasKey('url', $answer, 'drawn by the app, not a page');
        self::assertSame(6, $archive['files']);
        self::assertTrue($archive['encrypted']);
        self::assertTrue($archive['complete']);
        self::assertContains('Invoices/2026/', array_column($archive['entries'], 'path'));
        self::assertNotContains('__MACOSX/', array_column($archive['entries'], 'path'));
    }

    public function testWhatCannotBeShownSaysWhyRatherThanOfferingAPage(): void
    {
        $pdf    = $this->part('application/pdf', 'scan.pdf', '%PDF-1.4');
        $sealed = $this->part('text/plain', 'secret.txt', 'ciphertext');
        $large  = $this->part('text/csv', 'huge.csv', 'a;b');
        $broken = $this->part('application/zip', 'broken.zip', 'not a zip at all');

        $sealed->sealed = true;
        $large->size    = DocumentPreviewer::MAX_FILE_BYTES + 1;
        $this->em->flush();

        $reasons = array_column($this->get([$this->blob($pdf), $this->blob($sealed), $this->blob($large), $this->blob($broken)])['list'], 'reason', 'blobId');

        self::assertSame([
            $this->blob($pdf)    => 'unsupported',
            $this->blob($sealed) => 'encrypted',
            $this->blob($large)  => 'tooLarge',
            $this->blob($broken) => 'unreadable',
        ], $reasons);
    }

    public function testAnotherAccountsAttachmentIsNotFound(): void
    {
        $other   = $this->secondAccount();
        $message = $this->receivedMessage();

        $message->account = $other;
        $this->em->flush();

        $part   = $this->part('text/plain', 'notes.txt', 'hello', $message->id);
        $result = $this->get([$this->blob($part), 'nonsense', (string) BlobId::forMessage($message->id)]);

        self::assertSame([], $result['list']);
        self::assertSame([$this->blob($part), 'nonsense', (string) BlobId::forMessage($message->id)], $result['notFound']);
    }

    public function testTooManyBlobsAreRefused(): void
    {
        $this->expectException(MethodException::class);

        try {
            $this->get(array_map(static fn (int $i): string => (string) BlobId::forPart($i), range(1, 51)));
        } catch (MethodException $e) {
            self::assertSame('requestTooLarge', $e->errorType);

            throw $e;
        }
    }

    public function testTheSessionSaysHowLongAGrantLasts(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertSame(['grantLifetime' => AppPreviewGrant::LIFETIME], $session['capabilities'][Capability::ATTACHMENT_PREVIEW]);
    }

    /**
     * @param list<string> $blobIds
     *
     * @return array<string, mixed>
     */
    private function get(array $blobIds): array
    {
        return self::getContainer()->get(AttachmentPreviewGetMethod::class)->handle(
            ['accountId' => $this->accountId(), 'blobIds' => $blobIds],
            $this->context(),
        );
    }

    private function blob(MessagePart $part): string
    {
        return (string) BlobId::forPart((int) $part->id);
    }

    private function part(string $contentType, string $filename, string $bytes, ?int $messageId = null): MessagePart
    {
        $message = null === $messageId ? $this->receivedMessage() : $this->em->find(Message::class, $messageId);
        self::assertNotNull($message);

        $name = bin2hex(random_bytes(4));
        file_put_contents($this->dir . '/' . $name, $bytes);

        $part              = new MessagePart();
        $part->contentType = $contentType;
        $part->filename    = $filename;
        $part->disposition = 'attachment';
        $part->isInline    = false;
        $part->size        = strlen($bytes);
        $part->storagePath = 'var/' . basename($this->dir) . '/' . $name;

        $message->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }
}
