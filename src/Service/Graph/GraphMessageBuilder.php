<?php

declare(strict_types=1);

namespace App\Service\Graph;

use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Helper\AddressHelper;
use App\Domain\Helper\MessageIdHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Service\Crypto\MessageCryptoDetector;
use App\Service\Mail\HeaderNormalizer;
use App\Service\Mail\InlineAttachmentDetector;
use DateTimeImmutable;

/**
 * Converts a Microsoft Graph message resource into a Message entity.
 *
 * Considerably simpler than GmailMessageBuilder: Graph hands back parsed
 * headers and a single decoded body rather than a base64url MIME part tree,
 * so there is no walking, no base64url decoding, and no MIME header decoding.
 *
 * The Graph payload looks like:
 * {
 *   "id": "AAMkAD…",
 *   "internetMessageId": "<abc@example.com>",
 *   "conversationId": "AAQkAD…",
 *   "subject": "…",
 *   "from": {"emailAddress": {"name": "…", "address": "…"}},
 *   "toRecipients": [{"emailAddress": {…}}],
 *   "receivedDateTime": "2026-07-24T09:12:33Z",
 *   "isRead": true,
 *   "isDraft": false,
 *   "flag": {"flagStatus": "flagged"},
 *   "body": {"contentType": "html", "content": "…"},
 *   "hasAttachments": true,
 *   "parentFolderId": "AAMkAD…",
 *   "internetMessageHeaders": [{"name": "Received", "value": "…"}],
 *   "categories": ["Red category"]
 * }
 *
 * Note on internetMessageHeaders: Graph returns it only for messages that were
 * received (not for drafts), and truncates it on very large header sets. It is
 * used for In-Reply-To/References. When absent, threading falls back to
 * conversationId, which is stored as the provider thread key below and is what
 * the threader consults first anyway.
 */
final class GraphMessageBuilder
{
    /**
     * Where Graph's meetingMessageType is kept once it is on the row.
     *
     * Named with an x- prefix so it cannot collide with a real header the
     * sender set, and lower-cased because HeaderNormalizer stores keys that
     * way — extraction reads it back by this exact name.
     */
    public const string MEETING_TYPE_HEADER = 'x-plmail-meeting-message-type';

    public function __construct(
        private readonly GraphFolderResolver    $folderResolver,
        private readonly InlineAttachmentDetector $inlineDetector,
        private readonly HeaderNormalizer       $headerNormalizer,
        private readonly MessageCryptoDetector  $cryptoDetector,
    ) {}

    /**
     * @param array<string,mixed>                $payload      messages.get resource
     * @param list<array<string,mixed>>          $attachments  from batchListAttachments()
     */
    public function build(array $payload, Account $account, array $attachments = []): Message
    {
        $message = new Message();
        $message->account = $account;

        $graphId = (string) ($payload['id'] ?? '');
        $message->graphId = $graphId;

        // Graph's own conversation grouping, already selected by MESSAGE_SELECT.
        // This is the only threading signal available for drafts and for messages
        // whose internetMessageHeaders came back truncated.
        $conversationId = trim((string) ($payload['conversationId'] ?? ''));
        $message->providerThreadKey = '' !== $conversationId ? $conversationId : null;

        // ── Identity ──────────────────────────────────────────────────────────
        // The RFC Message-ID is the dedup key, not the Graph id: Graph ids are
        // locators and can rotate when a message moves. Fall back to the Graph
        // id only when the mailbox genuinely has no Message-ID (drafts).
        $rfcMessageId = MessageIdHelper::normalise((string) ($payload['internetMessageId'] ?? ''));
        $message->messageId = '' !== $rfcMessageId ? $rfcMessageId : $graphId;

        $message->subject = (string) ($payload['subject'] ?? '');

        // ── Addresses ─────────────────────────────────────────────────────────
        [$fromName, $fromAddress] = $this->parseRecipient($payload['from'] ?? $payload['sender'] ?? null);
        $message->fromAddress = $fromAddress;
        $message->fromName = $fromName;

        $message->toAddresses = $this->parseRecipientList($payload['toRecipients'] ?? []);
        $message->ccAddresses = $this->parseRecipientList($payload['ccRecipients'] ?? []);
        $message->bccAddresses = $this->parseRecipientList($payload['bccRecipients'] ?? []);

        // ── Headers ───────────────────────────────────────────────────────────
        $rawHeaders = [];
        $indexed    = [];

        foreach ($payload['internetMessageHeaders'] ?? [] as $header) {
            $name  = (string) ($header['name'] ?? '');
            $value = (string) ($header['value'] ?? '');

            if ('' === $name) {
                continue;
            }

            $indexed[strtolower($name)] = $value;

            if (true === array_key_exists($name, $rawHeaders)) {
                $rawHeaders[$name] = array_merge((array) $rawHeaders[$name], [$value]);
                continue;
            }

            $rawHeaders[$name] = $value;
        }

        // Graph reports an invite on the message resource rather than in a
        // header, so it goes into the header bag as a synthetic one. $headers
        // is already a free-form jsonb bag that MessageCategorizer reads
        // exactly this way, which means no migration and — because it is
        // persisted — extraction can find these later without a resync. If a
        // second synthetic key ever appears, promote them both to columns.
        $meetingType = trim((string) ($payload['meetingMessageType'] ?? ''));

        if ('' !== $meetingType && 'none' !== strtolower($meetingType)) {
            $rawHeaders[self::MEETING_TYPE_HEADER] = $meetingType;
        }

        $message->headers = $this->headerNormalizer->normalize($rawHeaders);

        $message->inReplyTo = MessageIdHelper::normaliseList($indexed['in-reply-to'] ?? null);
        $message->references = MessageIdHelper::normaliseList($indexed['references'] ?? null);

        // ── Dates ─────────────────────────────────────────────────────────────
        $receivedAt = $this->parseDate($payload['receivedDateTime'] ?? null) ?? new DateTimeImmutable();
        $sentAt     = $this->parseDate($payload['sentDateTime'] ?? null);
        $isDraft    = true === ($payload['isDraft'] ?? false);

        $message->receivedAt = $receivedAt;
        // Outlook stamps a draft with a receivedDateTime and no sentDateTime;
        // falling back to the first would make an unsent draft look sent.
        $message->sentAt = true === $isDraft ? null : ($sentAt ?? $receivedAt);

        // ── Flags ─────────────────────────────────────────────────────────────
        $flags   = [];
        $isRead  = true === ($payload['isRead'] ?? false);
        $flagged = 'notFlagged' !== (string) ($payload['flag']['flagStatus'] ?? 'notFlagged');

        if (true === $isRead) {
            $flags[] = '\\Seen';
            $message->seenAt = $receivedAt;
        }

        if (true === $flagged) {
            $flags[] = '\\Flagged';
            $message->starredAt = $receivedAt;
        }

        if (true === $isDraft) {
            $flags[] = '\\Draft';
        }

        $message->flags = MessageFlag::canonicalList($flags);

        // ── Labels ────────────────────────────────────────────────────────────
        // Exchange messages live in exactly one folder, so there is exactly one
        // location label. Categories are the many-to-many axis on top.
        $folderLabel = $this->folderResolver->resolveFolder(
            (string) ($payload['parentFolderId'] ?? ''),
            $account,
        );

        if (null !== $folderLabel) {
            $message->addLabel($folderLabel);
        }

        $categories = array_values(array_map('strval', $payload['categories'] ?? []));

        // What Exchange holds now, for telling a later change made in Outlook
        // from one plMail made (#221 step 4). Only when the payload said: a
        // listing without `categories` is not "none".
        if (true === array_key_exists('categories', $payload)) {
            $message->graphCategories = $categories;
        }

        foreach ($this->folderResolver->resolveCategories($categories, $account) as $categoryLabel) {
            $message->addLabel($categoryLabel);
        }

        // ── Body ──────────────────────────────────────────────────────────────
        $bodyContentType = strtolower((string) ($payload['body']['contentType'] ?? 'text'));
        $bodyContent     = (string) ($payload['body']['content'] ?? '');

        if ('html' === $bodyContentType) {
            $message->bodyHtml = $bodyContent;
            $message->bodyText = (string) ($payload['bodyPreview'] ?? '');
        } else {
            $message->bodyText = $bodyContent;
            $message->bodyHtml = '';
        }

        // ── OpenPGP / S/MIME ──────────────────────────────────────────────────
        // Before the row is written, as in the other two builders. Unlike them,
        // the attachment list is consulted too: Graph's headers are a selection
        // and may lack Content-Type, and Exchange hands a signed S/MIME message
        // over as a single smime.p7m attachment with an empty body.
        $crypto = $this->cryptoDetector->classify(
            $this->headerNormalizer->first($message->headers ?? [], 'content-type'),
            $message->bodyText,
            $message->bodyHtml,
            array_map(
                static fn (array $attachment): array => ['type' => (string) ($attachment['contentType'] ?? ''), 'name' => $attachment['name'] ?? null],
                $attachments,
            ),
        );
        $this->cryptoDetector->seal($message, $crypto);

        if (null !== $crypto) {
            $attachments = array_values(array_filter(
                $attachments,
                fn (array $attachment): bool => false === $this->cryptoDetector->isWrapping($crypto, $attachment['contentType'] ?? null, $attachment['name'] ?? null),
            ));
        }

        // ── Attachments ───────────────────────────────────────────────────────
        $hasAttachments = $this->applyAttachments($message, $attachments);

        $message->hasAttachments = $hasAttachments;
        $message->syncedAt = new DateTimeImmutable();

        return $message;
    }

    /**
     * Whether the attachments of a message have to be asked for.
     *
     * `hasAttachments` alone is not the answer: Graph documents it as false for
     * a message whose only attachments are inline, so a mail with a logo or a
     * screenshot in its text and no file beside it was stored with nothing
     * behind its `cid:` and showed a blank rectangle (#1202). The body says
     * what the flag does not, and it is already here — plain mail still costs
     * no request.
     *
     * @param array<string,mixed> $payload a Graph message resource
     */
    public static function wantsAttachments(array $payload): bool
    {
        if (true === ($payload['hasAttachments'] ?? false)) {
            return true;
        }

        return 'html' === strtolower((string) ($payload['body']['contentType'] ?? 'text'))
            && 1 === preg_match('/\bcid:/i', (string) ($payload['body']['content'] ?? ''));
    }

    /**
     * Give a stored message the attachments its sync did not ask for.
     *
     * Only for a message that has none (GraphInlineImageBackfillTask): the parts
     * are added, not compared with what is there.
     *
     * @param list<array<string,mixed>> $attachments
     */
    public function addAttachments(Message $message, array $attachments): void
    {
        $message->hasAttachments = $this->applyAttachments($message, $attachments);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Persist MessagePart stubs. Bytes are not fetched here — the storagePath
     * is a `msgraph://` URI resolved lazily on first access by
     * AttachmentResolver, mirroring the `gmail://` scheme.
     *
     * itemAttachment (an embedded message or event) and referenceAttachment
     * (a OneDrive link) are NOT files and are skipped: fetching /$value on
     * them errors, and neither has bytes to store.
     *
     * @param list<array<string,mixed>> $attachments
     */
    private function applyAttachments(Message $message, array $attachments): bool
    {
        $found = false;

        foreach ($attachments as $attachment) {
            $odataType = (string) ($attachment['@odata.type'] ?? '#microsoft.graph.fileAttachment');

            if (false === str_contains($odataType, 'fileAttachment')) {
                continue;
            }

            $attachmentId = (string) ($attachment['id'] ?? '');

            if ('' === $attachmentId) {
                continue;
            }

            $contentId = $this->inlineDetector->normalizeContentId($attachment['contentId'] ?? null);
            $isInline  = $this->inlineDetector->isInline($contentId, $message->bodyHtml);

            $part = new MessagePart();
            $part->message     = $message;
            $part->contentType = (string) ($attachment['contentType'] ?? 'application/octet-stream');
            $part->filename    = (string) ($attachment['name'] ?? '');
            $part->contentId   = '' !== $contentId ? $contentId : null;
            $part->disposition = $isInline ? 'inline' : 'attachment';
            $part->size        = (int) ($attachment['size'] ?? 0);
            $part->storagePath = 'msgraph://' . $attachmentId;
            $part->isInline    = $isInline;

            $message->addMessagePart($part);

            if (false === $isInline) {
                $found = true;
            }
        }

        return $found;
    }

    /**
     * @return array{string, string}  [name, address]
     */
    private function parseRecipient(mixed $recipient): array
    {
        if (false === is_array($recipient)) {
            return ['', ''];
        }

        $emailAddress = $recipient['emailAddress'] ?? [];

        return [
            AddressHelper::name($emailAddress['name'] ?? null),
            AddressHelper::email($emailAddress['address'] ?? null),
        ];
    }

    /**
     * @param list<array<string,mixed>> $recipients
     * @return list<array{name: string, address: string}>
     */
    private function parseRecipientList(array $recipients): array
    {
        $result = [];

        foreach ($recipients as $recipient) {
            [$name, $address] = $this->parseRecipient($recipient);

            if ('' !== $address) {
                $result[] = ['name' => $name, 'address' => $address];
            }
        }

        return $result;
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (false === is_string($value) || '' === $value) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
