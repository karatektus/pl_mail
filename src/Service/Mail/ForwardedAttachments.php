<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use Psr\Log\LoggerInterface;

/**
 * The files a forward carries along: the original's attachments, copied onto
 * the draft so the window opens with them already attached, and the images
 * its body shows, copied so the quote still shows them.
 *
 * A forward passes a mail on, and the file is usually the point of it — the
 * invoice, the ticket, the contract. The quote alone is the least of what the
 * recipient needs. Copied rather than referenced, because a draft owns its
 * files: it can drop one, and deleting the draft deletes its bytes, neither of
 * which may reach back into the message it was forwarded from.
 *
 * An inline image is copied as an inline part, not attached: it is part of the
 * body, and a chip under the window would be a second, visible copy of a
 * picture the reader sees in the text. It used to be skipped altogether, on the
 * belief that the quote already carried it. The quote carries only the `cid:`
 * reference, and a reference to a part the draft does not have showed nothing
 * in the editor and nothing to the recipient — the screenshot the mail was
 * forwarded for went missing without a word (#1206). embed() copies the part
 * under its own content id, so the reference in the quote stays as it is.
 *
 * Nor the wrapping of a signed or encrypted mail. A signature part signs the
 * original, not the forward, and an encrypted mail's parts are ciphertext only
 * this mailbox's key opens — its files are inside it, and the browser that
 * decrypts the quote does not hand them back to the server.
 *
 * A reply takes the images and not the files. Its quote is the same quote a
 * forward has, and the images are part of that body; but replies have never
 * carried the original's files, and nobody sends a document back to the person
 * who sent it.
 */
final readonly class ForwardedAttachments
{
    private const array SIGNATURE_TYPES = [
        'application/pgp-signature',
        'application/pkcs7-signature',
        'application/x-pkcs7-signature',
    ];

    public function __construct(
        private AttachmentResolver       $resolver,
        private DraftAttachmentService   $attachments,
        private InlineAttachmentDetector $inlineDetector,
        private InlineImageRewriter      $inlineImages,
        private LoggerInterface          $logger,
    ) {
    }

    /** Whether forwarding this message has anything to copy. */
    public function has(Message $original): bool
    {
        return [] !== $this->attachable($original) || true === $this->showsImages($original);
    }

    /** Whether the message's body shows images embed() would copy — what a reply carries. */
    public function showsImages(Message $original): bool
    {
        return [] !== $this->embedded($original);
    }

    /**
     * Copy the original's attachments onto a draft that is already saved.
     *
     * Saved first because the bytes are bucketed by message id, and a draft
     * the forward window has merely built does not have one yet.
     *
     * A file that cannot be copied is skipped and logged rather than failing
     * the forward: the window shows what was attached, so a missing chip is
     * visible, and a forward that refuses to open over one broken attachment
     * is worse than one that opens without it.
     *
     * @return int how many files were attached
     */
    public function copy(Message $original, Message $draft): int
    {
        $copied = 0;

        foreach ($this->attachable($original) as $part) {
            $contents = $this->contentsOf($part);

            if (null === $contents) {
                continue;
            }

            $this->attachments->attachBytes(
                $draft,
                (string) ($part->filename ?: 'attachment'),
                // The type the sender declared, as it was stored. Unlike an
                // upload there is no browser to distrust here, but the value
                // still goes out as a Content-Type, so nothing is added to it.
                (string) ($part->contentType ?: 'application/octet-stream'),
                $contents,
            );

            ++$copied;
        }

        return $copied;
    }

    /**
     * Copy the images the original's body shows onto a draft that is already
     * saved, and mark the quote's references to them as the draft's own.
     *
     * Under the original's content id rather than a new one, because the quote
     * already names it, and the reference then needs no rewriting. The id is
     * only a name inside this one message: toDisplay() and resolveCids() look
     * it up among the draft's own parts, and the mailer pairs it with the
     * body's <img src> and puts a Content-ID of its own on the wire.
     *
     * The draft's body changes here and is not saved: the caller saves it, as
     * it saved the draft before the copy.
     *
     * Skipped and logged like copy(), and for the same reason. An image that
     * did not come along stays unmarked in the quote, as it was before.
     *
     * @return int how many images were copied
     */
    public function embed(Message $original, Message $draft): int
    {
        $contentIds = [];

        foreach ($this->embedded($original) as $part) {
            $contents = $this->contentsOf($part);

            if (null === $contents) {
                continue;
            }

            $contentId = $this->inlineDetector->normalizeContentId($part->contentId);

            $this->attachments->attachInlineBytes(
                $draft,
                (string) ($part->filename ?: 'image'),
                (string) ($part->contentType ?: 'application/octet-stream'),
                $contents,
                $contentId,
            );

            $contentIds[] = $contentId;
        }

        $draft->bodyHtml = $this->inlineImages->markEmbedded($draft->bodyHtml, $contentIds);

        return count($contentIds);
    }

    /** @return list<MessagePart> */
    private function attachable(Message $original): array
    {
        if (true === $original->crypto?->isEncrypted()) {
            return [];
        }

        $parts = [];

        foreach ($original->messageParts as $part) {
            if (true === (bool) $part->isInline || false === self::isStored($part)) {
                continue;
            }

            if (true === self::isSignature($part)) {
                continue;
            }

            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * The inline parts the original's body shows as an `<img>`.
     *
     * Asked of the body rather than taken from isInline alone: a part the body
     * never references has nowhere to appear in the quote, and copying it would
     * send the recipient a picture embedded in a mail that never shows it.
     * And of its `<img>` tags rather than of InlineAttachmentDetector, which
     * the importer decides isInline with and which also counts a CSS
     * `url(cid:…)` background. The quote's background stays unpaired on the
     * wire (see InlineImageRewriter::imageContentIds()), so a copy made for it
     * would reach the recipient as a stray attachment.
     *
     * @return list<MessagePart>
     */
    private function embedded(Message $original): array
    {
        if (true === $original->crypto?->isEncrypted()) {
            return [];
        }

        $shown = $this->inlineImages->imageContentIds($original->bodyHtml);

        if ([] === $shown) {
            return [];
        }

        $parts = [];

        foreach ($original->messageParts as $part) {
            if (false === (bool) $part->isInline || false === self::isStored($part)) {
                continue;
            }

            $contentId = strtolower($this->inlineDetector->normalizeContentId($part->contentId));

            if ('' === $contentId || false === in_array($contentId, $shown, true)) {
                continue;
            }

            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * The part's bytes, or null when they are over the compose limit or cannot
     * be read — logged, so a missing file or picture can be traced.
     */
    private function contentsOf(MessagePart $part): ?string
    {
        // The same ceiling an upload gets, which no mail server goes past.
        // Whether the forward or reply as a whole fits the sending account is
        // asked when it is sent (SendSizeCheck, #1205).
        if (null !== $part->size && $part->size > DraftAttachmentService::MAX_BYTES) {
            $this->logger->warning('ForwardedAttachments: part over the compose limit, not copied', [
                'partId' => $part->id,
                'size'   => $part->size,
            ]);

            return null;
        }

        try {
            $contents = file_get_contents($this->resolver->absolutePathFor($part));
        } catch (\RuntimeException $failure) {
            $this->logger->warning('ForwardedAttachments: part could not be fetched, not copied', [
                'partId' => $part->id,
                'error'  => $failure->getMessage(),
            ]);

            return null;
        }

        if (false === $contents || strlen($contents) > DraftAttachmentService::MAX_BYTES) {
            return null;
        }

        return $contents;
    }

    private static function isStored(MessagePart $part): bool
    {
        return null !== $part->storagePath && '' !== $part->storagePath;
    }

    /**
     * A detached signature, PGP or S/MIME. Not Exchange's smime.p7m on a signed
     * mail: that one holds the whole signed body, files included.
     */
    private static function isSignature(MessagePart $part): bool
    {
        $type = strtolower(trim(explode(';', (string) $part->contentType)[0]));
        $name = strtolower((string) $part->filename);

        return in_array($type, self::SIGNATURE_TYPES, true)
            || in_array($name, ['signature.asc', 'smime.p7s'], true);
    }
}
