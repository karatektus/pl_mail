<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Mail\ImageSize;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Service\Mail\DraftAttachmentService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * What may be attached to a draft, what happens to the bytes, and what the
 * flag says afterwards.
 *
 * The refusals are the reason this is worth its own test: they are the only
 * feedback the compose window can give about an upload it will not take, and
 * they have to be decided before anything is written — a batch containing one
 * bad file must leave the good ones unattached rather than half-attached.
 */
final class DraftAttachmentServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private DraftAttachmentService $attachments;
    private AttachmentStorageHelper $storage;

    private Account $account;
    private Mailbox $mailbox;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        $this->em          = $container->get(EntityManagerInterface::class);
        $this->connection  = $container->get(Connection::class);
        $this->attachments = $container->get(DraftAttachmentService::class);
        $this->storage     = $container->get(AttachmentStorageHelper::class);

        $this->connection->beginTransaction();

        $this->seed();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    // ── refusals ──────────────────────────────────────────────────────────

    /**
     * php.ini's own limit, reported per file. The window shows this string, so
     * it says what happened rather than "an error occurred".
     */
    public function testAnUploadThatHitThePhpLimitIsRefused(): void
    {
        $file = new UploadedFile($this->tempFile('x'), 'huge.pdf', null, UPLOAD_ERR_INI_SIZE, true);

        self::assertSame('File too large', $this->attachments->attach(new Message(), [$file]));
    }

    public function testAnUploadThatDidNotArriveIntactIsRefused(): void
    {
        $file = new UploadedFile($this->tempFile('x'), 'broken.pdf', null, UPLOAD_ERR_PARTIAL, true);

        self::assertSame('Upload failed', $this->attachments->attach(new Message(), [$file]));
    }

    /**
     * The application's own ceiling, which is lower than the one PHP enforces
     * — so this branch is reached by a file PHP was perfectly happy with, and
     * the message names the limit because the user cannot otherwise know it.
     */
    public function testAFileOverTheApplicationCeilingIsRefusedWithTheLimit(): void
    {
        $file = new UploadedFile(
            $this->sparseFile(DraftAttachmentService::MAX_BYTES + 1),
            'big.bin',
            null,
            null,
            true,
        );

        self::assertSame('File too large (max 150 MB)', $this->attachments->attach(new Message(), [$file]));
    }

    /**
     * The one that made the check worth writing as two passes: a rejected file
     * must not leave the ones before it attached to the draft.
     */
    public function testOneBadFileLeavesTheWholeBatchUnattached(): void
    {
        $message = new Message();

        $refusal = $this->attachments->attach($message, [
            new UploadedFile($this->tempFile('fine'), 'fine.txt', null, null, true),
            new UploadedFile($this->tempFile('x'), 'huge.pdf', null, UPLOAD_ERR_INI_SIZE, true),
        ]);

        self::assertSame('File too large', $refusal);
        self::assertCount(0, $message->messageParts, 'the acceptable file was attached anyway');
    }

    // ── storing and dropping ──────────────────────────────────────────────

    public function testAnAcceptedFileIsStoredAgainstTheDraftAndAnnounced(): void
    {
        $message = $this->draft();
        $since   = $this->latestSequence();

        $refusal = $this->attachments->attach($message, [
            new UploadedFile($this->tempFile('the bytes'), 'notes.txt', null, null, true),
        ]);

        self::assertNull($refusal);
        self::assertCount(1, $message->messageParts);

        $part = $message->messageParts->first();

        self::assertSame('notes.txt', $part->filename);
        self::assertSame('attachment', $part->disposition);
        self::assertFalse((bool) $part->isInline);
        self::assertSame('the bytes', file_get_contents($this->storage->getAbsolutePath($part->storagePath)));
        self::assertTrue((bool) $message->hasAttachments, 'the draft still says it has no files');
        self::assertNotSame([], $this->emailRowsSince($since), 'no client was told the draft changed');

        $this->attachments->deleteStoredFiles($message);
    }

    public function testRemovingAnAttachmentDeletesItsBytesAndClearsTheFlag(): void
    {
        $message = $this->draft();

        $this->attachments->attach($message, [
            new UploadedFile($this->tempFile('the bytes'), 'notes.txt', null, null, true),
        ]);

        $part = $message->messageParts->first();
        $path = $this->storage->getAbsolutePath($part->storagePath);

        $this->attachments->remove($part);

        self::assertFileDoesNotExist($path);
        self::assertCount(0, $message->messageParts);
        self::assertFalse((bool) $message->hasAttachments);
    }

    /** Discarding a draft takes its uploads with it; the rows cascade. */
    public function testDiscardingADraftDeletesEveryStoredFile(): void
    {
        $message = $this->draft();

        $this->attachments->attach($message, [
            new UploadedFile($this->tempFile('one'), 'one.txt', null, null, true),
            new UploadedFile($this->tempFile('two'), 'two.txt', null, null, true),
        ]);

        $paths = [];

        foreach ($message->messageParts as $part) {
            $paths[] = $this->storage->getAbsolutePath($part->storagePath);
        }

        $this->attachments->deleteStoredFiles($message);

        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    // ── inline images ─────────────────────────────────────────────────────

    /**
     * An image placed in the body is stored exactly like an attachment and
     * described differently: inline disposition, a content id for the body to
     * point at, and isInline — which is what MessageSendService reads to embed
     * it rather than hang it off the end.
     */
    public function testAnInlineImageIsStoredAsAnInlinePartWithAContentId(): void
    {
        $message = $this->draft();

        $part = $this->attachments->attachInline($message, $this->image('logo.png'));

        self::assertInstanceOf(MessagePart::class, $part);
        self::assertSame('inline', $part->disposition);
        self::assertTrue((bool) $part->isInline);
        self::assertNotNull($part->contentId);
        self::assertStringEndsWith('@plmail', (string) $part->contentId);
        self::assertSame('image/png', $part->contentType);
        self::assertNotNull($part->storagePath);
        self::assertFileExists($this->storage->getAbsolutePath($part->storagePath));

        $this->attachments->deleteStoredFiles($message);
    }

    /**
     * The paperclip is a promise about what the reader has to go and open. An
     * image they can already see in the body is not one, so a mail whose only
     * part is inline must not claim to carry an attachment.
     */
    public function testAnInlineImageDoesNotMakeTheDraftLookLikeItHasAttachments(): void
    {
        $message = $this->draft();

        $this->attachments->attachInline($message, $this->image('logo.png'));

        self::assertFalse((bool) $message->hasAttachments);

        // …and it does not take the flag away from a real attachment either.
        $this->attachments->attach($message, [
            new UploadedFile($this->tempFile('the bytes'), 'notes.txt', null, null, true),
        ]);

        self::assertTrue((bool) $message->hasAttachments);

        $this->attachments->attachInline($message, $this->image('second.png'));

        self::assertTrue((bool) $message->hasAttachments);

        $this->attachments->deleteStoredFiles($message);
    }

    /** Each one gets its own reference, or the body could only ever show one. */
    public function testEachInlineImageGetsItsOwnContentId(): void
    {
        $message = $this->draft();

        $first  = $this->attachments->attachInline($message, $this->image('one.png'));
        $second = $this->attachments->attachInline($message, $this->image('two.png'));

        self::assertInstanceOf(MessagePart::class, $first);
        self::assertInstanceOf(MessagePart::class, $second);
        self::assertNotSame($first->contentId, $second->contentId);

        $this->attachments->deleteStoredFiles($message);
    }

    /**
     * The body is HTML that goes out to strangers, so what may be placed in it
     * is decided by the bytes and not by the name or the header the browser
     * put on the upload.
     */
    public function testOnlyImagesMayBePlacedInTheBody(): void
    {
        $message = $this->draft();

        $result = $this->attachments->attachInline(
            $message,
            new UploadedFile($this->tempFile('<script>alert(1)</script>'), 'sneaky.png', 'image/png', null, true),
        );

        self::assertSame('Only images can be placed in the message body', $result);
        self::assertCount(0, $message->messageParts);
    }

    /** Same ceiling as an attachment, and the same wording for it. */
    public function testAnOversizedInlineImageIsRefused(): void
    {
        $file = new UploadedFile($this->sparseFile(DraftAttachmentService::MAX_BYTES + 1), 'big.png', null, null, true);

        self::assertSame(
            'File too large (max 150 MB)',
            $this->attachments->attachInline($this->draft(), $file),
        );
    }

    // ── images sent smaller (#502) ────────────────────────────────────────

    /**
     * The first smaller copy takes the part's place and the original moves
     * aside, still on disk: the size can change again until the mail goes.
     */
    public function testAScaledCopyStandsInForThePartAndKeepsTheOriginal(): void
    {
        $message = $this->draft();
        $part    = $this->attachedImage($message);

        $originalPath = $part->storagePath;
        $originalSize = $part->size;
        $copy         = $this->image('photo.png', $this->png(2));

        self::assertNull($this->attachments->replaceWithScaled($part, $copy, false));

        self::assertSame($originalPath, $part->originalStoragePath);
        self::assertSame($originalSize, $part->originalSize);
        self::assertNotSame($originalPath, $part->storagePath);
        self::assertSame($this->png(2), file_get_contents($this->storage->getAbsolutePath((string) $part->storagePath)));
        self::assertSame(strlen($this->png(2)), $part->size);
        self::assertFileExists($this->storage->getAbsolutePath((string) $part->originalStoragePath));

        $this->attachments->deleteStoredFiles($message);
    }

    /** A second size replaces the first copy; the original stays the one uploaded. */
    public function testAnotherSizeReplacesTheCopyAndLeavesTheOriginal(): void
    {
        $message = $this->draft();
        $part    = $this->attachedImage($message);

        $originalPath = $part->storagePath;

        $this->attachments->replaceWithScaled($part, $this->image('photo.png', $this->png(2)), false);
        $firstCopy = $this->storage->getAbsolutePath((string) $part->storagePath);

        $this->attachments->replaceWithScaled($part, $this->image('photo.png', $this->png(3)), false);

        self::assertFileDoesNotExist($firstCopy, 'the copy before is left behind on disk');
        self::assertSame($originalPath, $part->originalStoragePath);
        self::assertSame($this->png(3), file_get_contents($this->storage->getAbsolutePath((string) $part->storagePath)));

        $this->attachments->deleteStoredFiles($message);
    }

    /** Original puts the upload back where it was and drops the copy. */
    public function testRestoringPutsTheOriginalBack(): void
    {
        $message = $this->draft();
        $part    = $this->attachedImage($message);

        $originalPath = $part->storagePath;
        $originalSize = $part->size;

        $this->attachments->replaceWithScaled($part, $this->image('photo.png', $this->png(2)), false);
        $copy = $this->storage->getAbsolutePath((string) $part->storagePath);

        $this->attachments->restoreOriginal($part);

        self::assertSame($originalPath, $part->storagePath);
        self::assertSame($originalSize, $part->size);
        self::assertNull($part->originalStoragePath);
        self::assertNull($part->originalSize);
        self::assertFileDoesNotExist($copy);

        $this->attachments->deleteStoredFiles($message);
    }

    /**
     * The copy must be the same kind of image the part already is, read from
     * the bytes: a JPEG cannot turn into an HTML page under its own name, and
     * a PDF cannot be "scaled" at all.
     */
    public function testOnlyAnImageOfTheSameTypeCanStandInForOne(): void
    {
        $message = $this->draft();
        $part    = $this->attachedImage($message);
        $path    = $part->storagePath;

        $html = new UploadedFile($this->tempFile('<html><script>alert(1)</script></html>'), 'photo.png', 'image/png', null, true);

        self::assertSame('Only images can be placed in the message body', $this->attachments->replaceWithScaled($part, $html, false));
        self::assertSame($path, $part->storagePath);
        self::assertNull($part->originalStoragePath);

        $this->attachments->attach($message, [new UploadedFile($this->tempFile('the bytes'), 'notes.txt', null, null, true)]);
        $text = $message->messageParts->filter(static fn (MessagePart $p): bool => 'notes.txt' === $p->filename)->first();

        self::assertNotNull($this->attachments->replaceWithScaled($text, $this->image('notes.txt'), false));

        $this->attachments->deleteStoredFiles($message);
    }

    /** An open part takes no ciphertext, and a sealed one takes nothing but. */
    public function testASealedCopyOnlyStandsInForASealedPart(): void
    {
        $message = $this->draft();
        $part    = $this->attachedImage($message);

        self::assertSame('Upload failed', $this->attachments->replaceWithScaled($part, $this->image('photo.png'), true));

        $part->sealed = true;

        self::assertSame(
            'Upload failed',
            $this->attachments->replaceWithScaled($part, new UploadedFile($this->tempFile('plain text'), 'photo.png', 'image/png', null, true), true),
            'bytes that cannot be an OpenPGP message were taken for one',
        );
        self::assertNull($this->attachments->replaceWithScaled(
            $part,
            new UploadedFile($this->tempFile("\xC1\x0Esealed bytes"), 'photo.png', 'image/png', null, true),
            true,
        ));

        $this->attachments->deleteStoredFiles($message);
    }

    /**
     * Custom keeps the Adjust panel's numbers, held to what the panel offers;
     * a preset or Original keeps none, so a draft never says Medium and
     * 1600 px at once.
     */
    public function testACustomSizeKeepsItsNumbersWithinThePanelsRange(): void
    {
        $message = $this->draft();

        $this->attachments->chooseImageSize($message, ImageSize::Custom, 1600, 80);
        self::assertSame([ImageSize::Custom, 1600, 80], [$message->imageSize, $message->imageEdge, $message->imageQuality]);

        $this->attachments->chooseImageSize($message, ImageSize::Custom, 99999, 3);
        self::assertSame([4096, 40], [$message->imageEdge, $message->imageQuality], 'numbers outside the sliders were stored');

        $this->attachments->chooseImageSize($message, ImageSize::Custom, 100, 250);
        self::assertSame([640, 100], [$message->imageEdge, $message->imageQuality]);

        // 0 is "keep each photo's own size, only compress it", not "too small".
        $this->attachments->chooseImageSize($message, ImageSize::Custom, 0, 70);
        self::assertSame([0, 70], [$message->imageEdge, $message->imageQuality]);

        $this->attachments->chooseImageSize($message, ImageSize::Medium, 1600, 80);
        self::assertSame([ImageSize::Medium, null, null], [$message->imageSize, $message->imageEdge, $message->imageQuality]);

        $this->attachments->chooseImageSize($message, null);
        self::assertSame([null, null, null], [$message->imageSize, $message->imageEdge, $message->imageQuality]);
    }

    /**
     * The panel's estimate needs each photo's own width and height: read
     * from the original's header, and never from a sealed part's ciphertext
     * or a file that is not a picture.
     */
    public function testTheOriginalsDimensionsAreReadFromTheFile(): void
    {
        $message = $this->draft();
        $part    = $this->attachedImage($message);

        self::assertSame([4, 4], $this->attachments->originalDimensions($part));

        // After scaling, still the original's: the estimate is of the photo.
        $this->attachments->replaceWithScaled($part, $this->image('photo.png', $this->png(2)), false);
        self::assertSame([4, 4], $this->attachments->originalDimensions($part));

        $part->sealed = true;
        self::assertNull($this->attachments->originalDimensions($part));

        $this->attachments->attach($message, [new UploadedFile($this->tempFile('the bytes'), 'notes.txt', null, null, true)]);
        self::assertNull($this->attachments->originalDimensions($message->messageParts->last()));

        $this->attachments->deleteStoredFiles($message);
    }

    /**
     * Once the mail is out, the original goes and the smaller copy stays:
     * that is what was sent. A part never scaled is not touched.
     */
    public function testDroppingOriginalsKeepsWhatWasSent(): void
    {
        $message = $this->draft();
        $scaled  = $this->attachedImage($message);
        $plain   = $this->attachedImage($message);

        $this->attachments->replaceWithScaled($scaled, $this->image('photo.png', $this->png(2)), false);

        $copy      = $this->storage->getAbsolutePath((string) $scaled->storagePath);
        $original  = $this->storage->getAbsolutePath((string) $scaled->originalStoragePath);
        $untouched = $this->storage->getAbsolutePath((string) $plain->storagePath);

        $this->attachments->dropOriginals($message);

        self::assertNull($scaled->originalStoragePath);
        self::assertNull($scaled->originalSize);
        self::assertFileDoesNotExist($original);
        self::assertFileExists($copy);
        self::assertFileExists($untouched);

        $this->attachments->deleteStoredFiles($message);
    }

    /** Removing a scaled picture, or discarding its draft, takes both files. */
    public function testDroppingAScaledImageDeletesTheOriginalToo(): void
    {
        $message = $this->draft();
        $part    = $this->attachedImage($message);

        $this->attachments->replaceWithScaled($part, $this->image('photo.png', $this->png(2)), false);

        $copy     = $this->storage->getAbsolutePath((string) $part->storagePath);
        $original = $this->storage->getAbsolutePath((string) $part->originalStoragePath);

        $this->attachments->remove($part);

        self::assertFileDoesNotExist($copy);
        self::assertFileDoesNotExist($original);

        $other = $this->attachedImage($message);
        $this->attachments->replaceWithScaled($other, $this->image('photo.png', $this->png(2)), false);
        $original = $this->storage->getAbsolutePath((string) $other->originalStoragePath);

        $this->attachments->deleteStoredFiles($message);

        self::assertFileDoesNotExist($original);
    }

    // ── the flag ──────────────────────────────────────────────────────────

    /**
     * Derived from the parts on every save, never assigned: autosave runs on
     * every keystroke and goes through here, and hardcoding false used to wipe
     * the flag off a draft that had files attached to it.
     */
    public function testTheFlagFollowsTheParts(): void
    {
        $message = new Message();
        $message->hasAttachments = true;

        $this->attachments->syncFlag($message);
        self::assertFalse((bool) $message->hasAttachments, 'a draft with no parts claimed to have files');

        $message->addMessagePart($this->part(isInline: false));
        $this->attachments->syncFlag($message);
        self::assertTrue((bool) $message->hasAttachments);
    }

    /**
     * An inline image is part of the body, not an attachment: a signature logo
     * must not put a paperclip on every mail in the list.
     */
    public function testInlinePartsAreNotAttachments(): void
    {
        $message = new Message();
        $message->addMessagePart($this->part(isInline: true));

        $this->attachments->syncFlag($message);

        self::assertFalse((bool) $message->hasAttachments);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function part(bool $isInline): MessagePart
    {
        $part              = new MessagePart();
        $part->contentType = 'text/plain';
        $part->filename    = 'part.txt';
        $part->isInline    = $isInline;

        return $part;
    }

    /**
     * A real PNG, one pixel of it. The type test guesses from the bytes, so a
     * file that only claims to be an image proves nothing.
     */
    private function image(string $name, ?string $bytes = null): UploadedFile
    {
        return new UploadedFile($this->tempFile($bytes ?? $this->png(1)), $name, null, null, true);
    }

    /**
     * A real PNG of `$side` × `$side` pixels, so two sizes of "the same
     * picture" are different bytes. Drawn with GD, which the image ships.
     */
    private function png(int $side): string
    {
        if (1 === $side) {
            return (string) base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            );
        }

        $image = imagecreatetruecolor($side, $side);
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /** A PNG attached to the draft the way the compose window attaches files. */
    private function attachedImage(Message $message): MessagePart
    {
        $this->attachments->attach($message, [$this->image('photo.png', $this->png(4))]);

        $part = $message->messageParts->last();
        self::assertInstanceOf(MessagePart::class, $part);
        self::assertSame('image/png', $part->contentType);

        return $part;
    }

    private function tempFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'draft-attachment-');

        file_put_contents($path, $contents);

        return $path;
    }

    /** Sparse, so "bigger than the ceiling" costs no disk to say. */
    private function sparseFile(int $bytes): string
    {
        $path   = (string) tempnam(sys_get_temp_dir(), 'draft-attachment-big-');
        $handle = fopen($path, 'w');

        ftruncate($handle, $bytes);
        fclose($handle);

        return $path;
    }

    private function latestSequence(): int
    {
        return (int) $this->connection->fetchOne('SELECT COALESCE(MAX(sequence), 0) FROM jmap_change_log');
    }

    /**
     * @return list<string>
     */
    private function emailRowsSince(int $sequence): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            "SELECT entity_id FROM jmap_change_log
             WHERE sequence > ? AND object_type = 'Email'
             ORDER BY sequence",
            [$sequence],
        ));
    }

    private function draft(): Message
    {
        $message                 = new Message();
        $message->account        = $this->account;
        $message->addLocation($this->mailbox, null);
        $message->subject        = 'Attachment fixture';
        $message->fromAddress    = 'composer@example.test';
        $message->hasAttachments = false;
        $message->messageId      = sprintf('<attachment-%s@example.test>', uniqid('', true));

        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function seed(): void
    {
        $user            = new User();
        $user->email     = 'attachments-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Draft';
        $user->nameLast  = 'Attachments';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $email = 'attachments-fixture-' . uniqid('', true) . '@example.test';

        $this->account                 = new Account();
        $this->account->usr            = $user;
        $this->account->email          = $email;
        $this->account->username       = $email;
        $this->account->imapHost       = 'localhost';
        $this->account->imapPort       = 993;
        $this->account->imapEncryption = 'ssl';
        $this->account->smtpHost       = 'localhost';
        $this->account->smtpPort       = 587;
        $this->account->smtpEncryption = 'starttls';
        $this->account->password       = 'x';
        $this->account->authType       = 'password';
        $this->account->mailEnabled    = true;
        $this->em->persist($this->account);

        $this->mailbox                = new Mailbox();
        $this->mailbox->account       = $this->account;
        $this->mailbox->name          = 'INBOX';
        $this->mailbox->fullPath      = 'INBOX';
        $this->mailbox->isSyncEnabled = true;
        $this->mailbox->isIdleEnabled = false;
        $this->em->persist($this->mailbox);

        $this->em->flush();

        $user->addAccount($this->account);
    }
}
