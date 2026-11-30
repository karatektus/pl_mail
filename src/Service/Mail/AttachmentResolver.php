<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\InlineDisposition;
use App\Entity\Mail\Account;
use App\Entity\Mail\MessagePart;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves a MessagePart to a real file on disk, materialising provider-hosted
 * attachments on first access.
 *
 * Two lazy schemes are supported:
 *   gmail://{attachmentId}    → Gmail messages.attachments.get
 *   msgraph://{attachmentId}  → Graph /messages/{id}/attachments/{id}/$value
 *
 * NOTE — this file also fixes a live bug. The previous implementation read
 * the account through the message's mailbox, which worked when Gmail messages
 * still had Mailbox rows. Under the label architecture API-synced messages
 * have no mailbox, so the first attachment click on a Gmail message fatals on
 * a null mailbox. The account now comes from the message directly, and the
 * storage key falls back to 0 where there is no mailbox to key on.
 */
final readonly class AttachmentResolver
{
    private const string GMAIL_SCHEME = 'gmail://';
    private const string GRAPH_SCHEME = 'msgraph://';

    /** Enough of a file for its magic bytes; libmagic reads no further for raster formats. */
    private const int SNIFF_BYTES = 4096;

    public function __construct(
        private AttachmentStorageHelper $attachmentStorage,
        private GmailApiClient          $gmailApiClient,
        private GraphApiClient          $graphApiClient,
        private EntityManagerInterface  $em,
        private LoggerInterface         $logger,
    ) {}

    /**
     * Absolute filesystem path to the part's content. Unmaterialised provider
     * attachments are downloaded and cached first.
     */
    public function absolutePathFor(MessagePart $part): string
    {
        $storagePath = (string) $part->storagePath;

        if (true === str_starts_with($storagePath, self::GMAIL_SCHEME)) {
            return $this->materialise($part, $storagePath, self::GMAIL_SCHEME);
        }

        if (true === str_starts_with($storagePath, self::GRAPH_SCHEME)) {
            return $this->materialise($part, $storagePath, self::GRAPH_SCHEME);
        }

        return $this->attachmentStorage->getAbsolutePath($storagePath);
    }

    /**
     * The raster type this part may be shown inline as, or null when it may not.
     *
     * A stated type on the {@see InlineDisposition} list is taken at its word.
     * A part labelled `application/octet-stream` or `image/octet-stream` is
     * very often an inline image whose sender did not say so: for those labels
     * only, the bytes decide, and only a type on the list can come out of
     * {@see InlineDisposition::sniff()}. Any other stated type is never
     * second-guessed, so a declared `text/html` cannot be re-read as an image.
     *
     * Shared by the attachment route and the signed inline route, so the two
     * cannot disagree about which parts are pictures.
     */
    public function inlineTypeFor(MessagePart $part, string $absolutePath): ?string
    {
        if (true === InlineDisposition::allows($part->contentType)) {
            return InlineDisposition::normalise($part->contentType);
        }

        if (false === InlineDisposition::isUnlabelled($part->contentType)) {
            return null;
        }

        $head = @file_get_contents($absolutePath, false, null, 0, self::SNIFF_BYTES);

        return false === $head ? null : InlineDisposition::sniff($head);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function materialise(MessagePart $part, string $storagePath, string $scheme): string
    {
        $attachmentId = substr($storagePath, strlen($scheme));
        $message      = $part->message;
        $account      = $message->account;

        if ('' === $attachmentId || null === $account) {
            throw new \RuntimeException(sprintf(
                'Cannot materialise attachment for part %d: missing account or attachmentId.',
                (int) $part->id,
            ));
        }

        $remoteMessageId = self::GMAIL_SCHEME === $scheme
            ? $message->gmailId
            : $message->graphId;

        if (null === $remoteMessageId || '' === $remoteMessageId) {
            throw new \RuntimeException(sprintf(
                'Cannot materialise attachment for part %d: message has no provider id.',
                (int) $part->id,
            ));
        }

        $content = self::GMAIL_SCHEME === $scheme
            ? $this->gmailApiClient->getAttachment($this->gmailAccountOf($part), $remoteMessageId, $attachmentId)
            : $this->graphApiClient->getAttachmentContent($account, $remoteMessageId, $attachmentId);

        // Stored under the account the message is in, whichever one it was
        // fetched as: that account is who may read it, and goes with it.

        $relativePath = $this->attachmentStorage->store(
            $account->id,
            $this->storageBucket($part),
            abs(crc32($remoteMessageId)),
            (string) $part->filename,
            $content,
        );

        $part->storagePath = $relativePath;
        $this->em->flush();

        $this->logger->info('AttachmentResolver: materialised provider attachment', [
            'partId' => $part->id,
            'scheme' => $scheme,
        ]);

        return $this->attachmentStorage->getAbsolutePath($relativePath);
    }

    private function gmailAccountOf(MessagePart $part): Account
    {
        $account = $part->message->gmailApiAccount;

        if (null === $account) {
            throw new \RuntimeException(sprintf(
                'Cannot materialise attachment for part %d: the Gmail account that has the message is not connected.',
                (int) $part->id,
            ));
        }

        return $account;
    }

    /**
     * API-synced messages have no Mailbox, so there is no mailbox id to bucket
     * storage under. Zero is a stable sentinel for "provider-synced".
     */
    private function storageBucket(MessagePart $part): int
    {
        $mailbox = $part->message->mailbox;

        if (null === $mailbox) {
            return 0;
        }

        return (int) $mailbox->id;
    }
}
