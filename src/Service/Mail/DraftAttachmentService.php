<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Mail\ImageSize;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The files hanging off a draft: what may be attached, where the bytes go, and
 * what happens to them when a part or the whole draft is dropped.
 *
 * Extracted from ComposeController, which knew all of it — the size ceiling,
 * the storage bucket layout, the flag that has to follow the parts around and
 * the JMAP announcement each change owes its clients. None of that is about
 * answering an HTTP request; the controller keeps the part that is, which is
 * turning a refusal into a response the compose window can show.
 *
 * Every method here leaves the draft flushed, because the attachment strip the
 * window swaps in is rendered from what is on the message afterwards.
 */
final readonly class DraftAttachmentService
{
    /**
     * The most one file may be, whatever it is sent through: a guard on what a
     * browser may upload, not the limit of any mail server (#1205).
     *
     * It used to be 25 MB and stood in for every server's limit, which it
     * fitted none of: servers limit the whole message, counted encoded, and
     * each account's way out has its own number. That is SendSizeLimit's now,
     * checked against the whole message when it is sent. This is only the
     * largest any of them documents — Exchange Online's 150 MB — so that no
     * file a server would take is refused here first.
     *
     * The compose window reads it too (via
     * ComposeAttachmentController::MAX_ATTACHMENT_BYTES) to refuse a file
     * before uploading it. Must stay under upload_max_filesize
     * (frankenphp/conf.d/10-app.ini).
     */
    public const int MAX_BYTES = 150 * 1024 * 1024;

    /**
     * The images a draft can send smaller (#502): what every browser can
     * both decode and encode again in the same format. GIF is left out
     * because a canvas keeps only its first frame, SVG because it has no
     * pixels to drop, HEIC because only Safari reads it. The compose window
     * reads this list too, through the attachment strip.
     */
    public const array SCALABLE = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private EntityManagerInterface  $entityManager,
        private AttachmentStorageHelper $storage,
        private MailChangeRecorder      $changes,
        private TranslatorInterface     $translator,
    ) {
    }

    /**
     * Attach uploaded files to a draft, or say why they cannot be attached.
     *
     * @param list<UploadedFile> $files
     *
     * @return string|null the reason nothing was attached, short enough for the
     *                     window's status line, or null when all of them were
     */
    public function attach(Message $message, array $files, bool $sealed = false): ?string
    {
        // Everything is checked before anything is stored, so a rejected file
        // cannot leave the ones before it attached.
        foreach ($files as $file) {
            $error = $this->refusal($file);

            if (null !== $error) {
                return $error;
            }
        }

        foreach ($files as $file) {
            $contents = (string) file_get_contents($file->getPathname());

            // Sealed in the browser: an OpenPGP message whatever the file was,
            // so there are no bytes to guess a type from. The type is what the
            // browser said, kept only for the browser that will open it again
            // — nothing serves a sealed part as that type. See
            // MessagePart::$sealed.
            if (true === $sealed) {
                if ('' === $contents || 0 === (ord($contents[0]) & 0x80)) {
                    return $this->translator->trans('compose.upload.failed');
                }

                $declared = strtolower((string) $file->getClientMimeType());
                $part     = $this->storeBytes(
                    $message,
                    (string) $file->getClientOriginalName(),
                    1 === preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~', $declared) ? $declared : 'application/octet-stream',
                    $contents,
                );
                $part->sealed = true;

                continue;
            }

            $this->storeBytes(
                $message,
                (string) $file->getClientOriginalName(),
                // Guessed from the bytes, not from the client's header — this
                // value comes back out as a Content-Type on download.
                $file->getMimeType() ?? 'application/octet-stream',
                $contents,
            );
        }

        $this->syncFlag($message);
        $this->announce($message);
        $this->entityManager->flush();

        return null;
    }

    /**
     * Store an image as part of the body rather than as an attachment.
     *
     * Same bytes, same bucket, same ceiling as attach() — what differs is what
     * the part claims to be: an inline disposition, a content id for the body
     * to reference it by, and isInline, which is what keeps syncFlag() from
     * putting a paperclip on a mail whose only "attachment" is a picture the
     * reader can already see.
     *
     * The content id is minted here rather than by the caller because it is
     * the part's identity on the wire: MessageSendService::buildEmail() embeds
     * the file under it, and InlineImageRewriter rewrites the body's <img> to
     * match. Two halves of one reference, so one place decides it. A forward or
     * a reply keeps the id its quote already names instead; see
     * attachInlineBytes().
     *
     * @return MessagePart|string the stored part, or the reason it was refused
     */
    public function attachInline(Message $message, UploadedFile $file): MessagePart|string
    {
        $error = $this->refusal($file);

        if (null !== $error) {
            return $error;
        }

        // Guessed from the bytes, never from the client's header: this decides
        // whether the upload is allowed at all, and a text/html file announcing
        // itself as image/png must not become part of a mail body.
        $contentType = $file->getMimeType() ?? 'application/octet-stream';

        if (false === str_starts_with($contentType, 'image/')) {
            return $this->translator->trans('compose.upload.images_only');
        }

        return $this->attachInlineBytes(
            $message,
            (string) $file->getClientOriginalName(),
            $contentType,
            (string) file_get_contents($file->getPathname()),
            bin2hex(random_bytes(12)) . '@plmail',
        );
    }

    /**
     * Bytes we already hold, hung off a draft as part of its body.
     *
     * What attachInline() does once an upload has passed its checks, and what
     * a forward does with the original's inline images (ForwardedAttachments).
     * The content id is the caller's: an upload mints a new one, and a forward
     * keeps the one the quoted body already names.
     */
    public function attachInlineBytes(
        Message $message,
        string  $filename,
        string  $contentType,
        string  $contents,
        string  $contentId,
    ): MessagePart {
        $storagePath = $this->storage->store(
            (int) $message->account->id,
            (int) ($message->mailbox->id ?? 0),
            (int) $message->id,
            $filename,
            $contents,
        );

        $part = new MessagePart();
        $part->message     = $message;
        $part->contentType = $contentType;
        $part->filename    = basename($filename);
        $part->disposition = 'inline';
        $part->size        = strlen($contents);
        $part->storagePath = $storagePath;
        $part->isInline    = true;
        $part->contentId   = $contentId;

        $message->addMessagePart($part);
        $this->entityManager->persist($part);

        // Derived, not assumed: an inline part leaves the flag exactly where
        // the draft's real attachments left it.
        $this->syncFlag($message);
        $this->announce($message);
        $this->entityManager->flush();

        return $part;
    }

    /**
     * Bytes we already hold, hung off a draft as one attachment.
     *
     * The primitive under attach(): everything from "here are the bytes" on is
     * identical whether they arrived as an upload, out of a cloud drive, or
     * from a document the browser just rewrote. No flush, so a caller adding
     * several parts pays for one — attachBytes() is the single-part form that
     * finishes the job.
     *
     * The MIME type is the caller's to establish, and it must establish it from
     * the bytes rather than from anything a client said. attach() uses
     * UploadedFile::getMimeType(), which is finfo over the temporary file.
     */
    public function storeBytes(Message $message, string $filename, string $contentType, string $contents): MessagePart
    {
        // Bucketed like synced attachments: account / mailbox (0 where the
        // account has none) / message. Drafts have no UID, so the message
        // id keeps one draft's files out of another's directory.
        $storagePath = $this->storage->store(
            (int) $message->account->id,
            (int) ($message->mailbox->id ?? 0),
            (int) $message->id,
            $filename,
            $contents,
        );

        $part = new MessagePart();
        $part->message     = $message;
        $part->contentType = $contentType;
        $part->filename    = basename($filename);
        $part->disposition = 'attachment';
        $part->size        = strlen($contents);
        $part->storagePath = $storagePath;
        $part->isInline    = false;

        $message->addMessagePart($part);
        $this->entityManager->persist($part);

        return $part;
    }

    /**
     * storeBytes(), finished: flag, announcement and flush.
     *
     * The tail attach() and attachInline() already share, named — so a caller
     * with one file in hand does not have to know that three bookkeeping steps
     * follow the store, or get one of them wrong.
     */
    public function attachBytes(Message $message, string $filename, string $contentType, string $contents): MessagePart
    {
        $part = $this->storeBytes($message, $filename, $contentType, $contents);

        $this->syncFlag($message);
        $this->announce($message);
        $this->entityManager->flush();

        return $part;
    }

    /**
     * Put a smaller copy of an image in place of the one the part holds, and
     * keep the original beside it (#502).
     *
     * The browser made the copy: see ImageSize for why the server does not.
     * What the server still decides is whether the bytes may stand in for
     * the part at all. An open part takes only an image of the very type it
     * already is, read from the bytes — the browser keeps the format, and a
     * part that was a JPEG cannot quietly become a text/html file under the
     * same name. A sealed part takes only another OpenPGP message, which is
     * as much as can be known about bytes the server cannot read.
     *
     * The first copy moves the original to originalStoragePath; a later one
     * replaces the copy and leaves the original where it is, so changing the
     * size twice never scales a scaled picture.
     *
     * @return string|null the reason the copy was refused, or null when it is in place
     */
    public function replaceWithScaled(MessagePart $part, UploadedFile $file, bool $sealed): ?string
    {
        $error = $this->refusal($file);

        if (null !== $error) {
            return $error;
        }

        if ($sealed !== $part->sealed) {
            return $this->translator->trans('compose.upload.failed');
        }

        $contents = (string) file_get_contents($file->getPathname());

        if (true === $sealed) {
            if ('' === $contents || 0 === (ord($contents[0]) & 0x80)) {
                return $this->translator->trans('compose.upload.failed');
            }
        } elseif (false === in_array($part->contentType, self::SCALABLE, true) || $file->getMimeType() !== $part->contentType) {
            return $this->translator->trans('compose.upload.images_only');
        }

        $message = $part->message;

        $storagePath = $this->storage->store(
            (int) $message->account->id,
            (int) ($message->mailbox->id ?? 0),
            (int) $message->id,
            (string) $part->filename,
            $contents,
        );

        if (null === $part->originalStoragePath) {
            $part->originalStoragePath = $part->storagePath;
            $part->originalSize        = $part->size;
        } else {
            $this->storage->delete($part->storagePath);
        }

        $part->storagePath = $storagePath;
        $part->size        = strlen($contents);

        // The size is part of Email.attachments, which JMAP publishes.
        $this->announce($message);
        $this->entityManager->flush();

        return null;
    }

    /**
     * Remember the size picked for the draft's images, once the browser has
     * scaled them to it (#502). Null is Original.
     *
     * Custom carries the Adjust panel's two numbers, and they are held to
     * what the panel offers rather than trusted: a longest side of 0 means
     * "keep each photo's own size", anything else is brought within 640 to
     * 4096 pixels, and the quality within 40 to 100. A preset keeps neither
     * number, so a draft never says Medium and 1600 px at once.
     */
    public function chooseImageSize(Message $message, ?ImageSize $size, ?int $edge = null, ?int $quality = null): void
    {
        $message->imageSize    = $size;
        $message->imageEdge    = null;
        $message->imageQuality = null;

        if (ImageSize::Custom === $size) {
            $edge = $edge ?? 0;

            $message->imageEdge    = 0 === $edge ? 0 : max(ImageSize::MIN_EDGE, min(ImageSize::MAX_EDGE, $edge));
            $message->imageQuality = max(ImageSize::MIN_QUALITY, min(ImageSize::MAX_QUALITY, $quality ?? ImageSize::PRESET_QUALITY));
        }

        $this->entityManager->flush();
    }

    /**
     * The width and height of a draft's picture as it was uploaded, for the
     * Adjust panel's estimate; null when they cannot be known here.
     *
     * Read from the file's header alone (getimagesize does not decode), and
     * from the original, not the smaller copy: the estimate is of what a size
     * would make of the photo. A sealed part is ciphertext, and has none.
     *
     * @return array{int, int}|null
     */
    public function originalDimensions(MessagePart $part): ?array
    {
        $relative = $part->originalStoragePath ?? $part->storagePath;

        if (true === $part->sealed || null === $relative || false === in_array($part->contentType, self::SCALABLE, true)) {
            return null;
        }

        $absolute = $this->storage->getAbsolutePath($relative);
        $info     = true === is_file($absolute) ? @getimagesize($absolute) : false;

        if (false === $info || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        return [$info[0], $info[1]];
    }

    /** Put the original back in place of the smaller copy; nothing to do for a part never scaled. */
    public function restoreOriginal(MessagePart $part): void
    {
        if (null === $part->originalStoragePath) {
            return;
        }

        $this->storage->delete($part->storagePath);

        $part->storagePath         = $part->originalStoragePath;
        $part->size                = $part->originalSize;
        $part->originalStoragePath = null;
        $part->originalSize        = null;

        $this->announce($part->message);
        $this->entityManager->flush();
    }

    /**
     * Forget the originals of a message's images sent smaller, once it has
     * gone out (#502). What was sent is the smaller copy, and that is what
     * the Sent message keeps; the original existed only so the size could
     * still change.
     *
     * The rows first, the files after the flush: a flush that fails leaves
     * every part pointing at a file that is still there, and a file that will
     * not delete is left over rather than pointed at.
     */
    public function dropOriginals(Message $message): void
    {
        $paths = [];

        foreach ($message->messageParts as $part) {
            if (null === $part->originalStoragePath) {
                continue;
            }

            $paths[]                   = $part->originalStoragePath;
            $part->originalStoragePath = null;
            $part->originalSize        = null;
        }

        if ([] === $paths) {
            return;
        }

        $this->entityManager->flush();

        foreach ($paths as $path) {
            $this->storage->delete($path);
        }
    }

    /** Detach one file and delete its bytes. */
    public function remove(MessagePart $part): void
    {
        $message = $part->message;

        $this->storage->delete($part->storagePath);
        $this->storage->delete($part->originalStoragePath);

        $message->removeMessagePart($part);
        $this->entityManager->remove($part);

        $this->syncFlag($message);
        $this->announce($message);
        $this->entityManager->flush();
    }

    /** Drop the files a discarded draft uploaded; the rows cascade. */
    public function deleteStoredFiles(Message $message): void
    {
        foreach ($message->messageParts as $part) {
            $this->storage->delete($part->storagePath);
            $this->storage->delete($part->originalStoragePath);
        }
    }

    /**
     * Keep the attachment flag in step with the parts actually stored.
     *
     * Autosave runs on every keystroke and goes through here, which is why the
     * flag is derived rather than assigned: hardcoding false used to wipe it
     * off a draft that had files attached to it.
     */
    public function syncFlag(Message $message): void
    {
        $hasAttachments = false;

        foreach ($message->messageParts as $part) {
            if (false === (bool) $part->isInline) {
                $hasAttachments = true;

                break;
            }
        }

        $message->hasAttachments = $hasAttachments;
    }

    /**
     * Adding or dropping a file rewrites Email.attachments and
     * Email.hasAttachment, both of which JMAP publishes — so a client left
     * untold keeps showing the draft with the files it had at last sync.
     *
     * Never a create: the window forces a save before it accepts an upload, so
     * the row and its conversation both exist by the time anything gets here,
     * and the announcement can sit ahead of the caller's flush and ride out on
     * it.
     */
    private function announce(Message $message): void
    {
        $this->changes->emailChanged(
            (int) $message->account->id,
            (string) $message->id,
            created: false,
            thread: $message->thread,
        );
    }

    /**
     * Why this upload cannot be attached, or null when it can.
     *
     * Translated here rather than at the controller, because the reason is the
     * whole of the answer: the compose window prints this string as-is on its
     * status line. It used to be spelled in English in this method, which made
     * a refused upload the one thing a German window said in English.
     */
    private function refusal(UploadedFile $file): ?string
    {
        if (UPLOAD_ERR_INI_SIZE === $file->getError() || UPLOAD_ERR_FORM_SIZE === $file->getError()) {
            return $this->translator->trans('compose.upload.too_large');
        }

        if (false === $file->isValid()) {
            return $this->translator->trans('compose.upload.failed');
        }

        if ($file->getSize() > self::MAX_BYTES) {
            return $this->translator->trans('compose.upload.over_limit', [
                '%limit%' => intdiv(self::MAX_BYTES, 1024 * 1024),
            ]);
        }

        return null;
    }
}
