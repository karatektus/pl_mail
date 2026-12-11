<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Exception\GraphApiException;
use App\Domain\Exception\GraphResyncRequiredException;
use App\Domain\Exception\GraphThrottledException;
use App\Domain\Exception\GraphUnavailableException;
use App\Entity\Mail\Account;
use App\Service\Graph\GraphCategoryColorMapper;
use App\Service\OAuth\OAuthTokenManager;
use App\Service\Graph\GraphRoot;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Thin wrapper around the Microsoft Graph endpoints needed for mail sync.
 *
 * Intentionally slim, exactly like GmailApiClient: every method returns the
 * decoded JSON array so callers never deal with HTTP. No Graph SDK — the
 * generated SDK is heavy and buys nothing over what we already do by hand.
 *
 * ── Immutable IDs ─────────────────────────────────────────────────────────
 * By default a Graph message `id` CHANGES when the message moves between
 * folders (archive, delete, inbox rules). That would produce a duplicate row
 * on every archive. `Prefer: IdType="ImmutableId"` fixes it, but the header
 * applies only to the request it is sent with — so it is injected centrally
 * here, including into every $batch sub-request, and no call site can forget
 * it.
 *
 * Known gaps we live with (see probeImmutableIds()):
 *   - not supported on `mailFolder` resources → folder ids are NOT immutable,
 *     which is why GraphFolderSyncer re-resolves system folders by
 *     wellKnownFolderName rather than trusting stored ids;
 *   - silently ignored when combined with $search — we never combine them;
 *   - unreliable on personal outlook.com accounts and shared mailboxes.
 * Because dedup keys on the RFC Message-ID rather than the Graph id, an
 * account without immutable-id support still syncs correctly; it just
 * re-addresses more often.
 *
 * Docs: https://learn.microsoft.com/en-us/graph/api/resources/mail-api-overview
 */
final class GraphApiClient
{
    private const string BASE  = 'https://graph.microsoft.com/v1.0';
    private const string BATCH = self::BASE . '/$batch';

    /** Graph caps $batch at 20 sub-requests (Gmail allows 100). */
    public const int BATCH_LIMIT = 20;

    /**
     * Properties fetched for a full message import.
     *
     * meetingMessageType is what makes an invite findable at all. A
     * text/calendar part inside multipart/alternative is not an attachment in
     * Graph's object model, so it never appears under /messages/{id}/attachments
     * however the $select is written — there is nothing to widen. This flag is
     * the only thing on the message resource that says "this is an invite",
     * and the raw MIME is fetched later, once, for the ones that are.
     */
    private const string MESSAGE_SELECT = 'id,internetMessageId,conversationId,conversationIndex,'
    . 'subject,from,sender,toRecipients,ccRecipients,bccRecipients,replyTo,'
    . 'receivedDateTime,sentDateTime,isRead,isDraft,flag,importance,categories,'
    . 'body,bodyPreview,hasAttachments,parentFolderId,internetMessageHeaders';

    /**
     * What is listed about each attachment.
     *
     * contentId is declared on microsoft.graph.fileAttachment, not on the base
     * attachment the collection is typed as, so it has to be asked for with
     * the cast. Named unqualified the whole $select is rejected:
     *
     *   BadRequest: Could not find a property named 'contentId' on type
     *   'microsoft.graph.attachment'.
     *
     * In a $batch that is a 400 on the sub-request, and an attachment listing
     * that answers 400 is indistinguishable from "no attachments" to the
     * caller. Every Outlook message with a file on it was stored as having
     * none until this was cast. contentId is what tells a cid: image from a
     * file the user attached, so it cannot simply be dropped.
     */
    private const string ATTACHMENT_SELECT = 'id,name,contentType,size,isInline,'
        . 'microsoft.graph.fileAttachment/contentId';

    /**
     * The invite flag, selected through the type it actually belongs to.
     *
     * meetingMessageType is declared on microsoft.graph.eventMessage, not on
     * the base message, so it has to be asked for with the cast. Named
     * unqualified it is not merely ignored — the whole $select is rejected,
     * every sub-request in the batch answers 400, and the account stops
     * syncing entirely:
     *
     *   RequestBroker--ParseUri: Could not find a property named
     *   'meetingMessageType' on type 'Microsoft.OutlookServices.Message'.
     *
     * Some mailboxes refuse the cast too — the error above names the older
     * Outlook REST type, which is the shape of mailbox that does — so this is
     * dropped for the rest of the process the first time a mailbox says so.
     * See withoutInviteFlag().
     */
    private const string INVITE_SELECT = 'microsoft.graph.eventMessage/meetingMessageType';

    /**
     * Mailboxes that rejected INVITE_SELECT, by account id.
     *
     * Per process, deliberately: it is a property of the mailbox rather than
     * of this install, and re-probing once per worker restart costs one failed
     * batch and needs no column.
     *
     * @var array<int, true>
     */
    private array $inviteSelectUnsupported = [];

    /**
     * Light projection a folder's delta is followed with — no bodies.
     *
     * isRead, flag and categories are in it because a message delta reports a
     * change only in the properties it was asked for (categories: #221 step 4,
     * followed where Account::$followsOutlookCategories is on). Without them Exchange sends no entry
     * at all for a message that was merely read, unread, flagged or unflagged,
     * so mail handled in Outlook or on a phone never reached plMail.
     *
     * The $select is sent once, on the call that begins the chain, and is the
     * chain's from then on: the delta link carries it. Widening this therefore
     * changes nothing for a link already stored — see the migration that
     * hands every folder back to the import, and keep the two in step.
     */
    private const string DELTA_SELECT = 'id,internetMessageId,parentFolderId,isRead,flag,categories';

    public function __construct(
        // The scoped client from framework.yaml, not the default one: it
        // retries a GET that Graph answers with 5xx, which is weather rather
        // than news. See App\Infrastructure\Http\GraphRetryStrategy.
        #[Target('graph.client')]
        private readonly HttpClientInterface $httpClient,
        private readonly OAuthTokenManager   $tokenManager,
    ) {}

    // ── Folders ──────────────────────────────────────────────────────────────

    /**
     * Every mail folder in the mailbox, flattened, following pagination.
     *
     * Uses the delta endpoint because plain /me/mailFolders returns only
     * top-level folders — delta returns the whole tree in one flattened pass.
     *
     * Deliberately does NOT $select wellKnownName: the v1.0 endpoint refuses
     * it on microsoft.graph.mailFolder ("Could not find a property named
     * 'wellKnownName'"), so roles are resolved by name instead — see
     * resolveWellKnownFolders().
     *
     * @return list<array<string,mixed>>
     */
    public function listFolders(Account $account): array
    {
        return $this->collectPages(
            $account,
            GraphRoot::url($account) . '/mailFolders/delta',
            ['$select' => 'id,displayName,parentFolderId,childFolderCount,totalItemCount'],
        )['items'];
    }

    /**
     * Map each well-known folder name to its current folder id.
     *
     * Graph accepts a well-known name in place of an id on the mailFolders
     * path, which is the supported way to identify system folders. It is also
     * the only reliable way: immutable ids do not cover mailFolder resources,
     * so a stored system-folder id can rotate, and wellKnownName cannot be
     * projected onto the folder list in v1.0.
     *
     * Names that do not exist on the mailbox are skipped — `archive` is absent
     * on some mailboxes, and the recoverable-items folders are absent on
     * consumer accounts.
     *
     * @param list<string> $names
     * @return array<string, string>  wellKnownName => folderId
     */
    public function resolveWellKnownFolders(Account $account, array $names): array
    {
        $map = [];

        foreach ($names as $name) {
            try {
                $folder = $this->getWellKnownFolder($account, $name);
            } catch (GraphApiException $e) {
                // A throttle or a server fault is not an answer. Taken as one,
                // a 429 on `inbox` said "this mailbox has no Inbox", and the
                // folder syncer then filed the real Inbox as a custom folder
                // called "Inbox" for that run. Only a refusal about the folder
                // itself — 404 for one this mailbox does not have, and the
                // 400/403 some mailboxes give for the recoverable-items ones —
                // means it is not there.
                if ($e instanceof GraphThrottledException || 500 <= $e->getStatus()) {
                    throw $e;
                }

                continue;
            }

            $id = (string) ($folder['id'] ?? '');

            if ('' !== $id) {
                $map[$name] = $id;
            }
        }

        return $map;
    }

    /**
     * Resolve a single well-known folder (inbox, sentitems, drafts,
     * deleteditems, junkemail, archive, msgfolderroot) to its current id.
     *
     * @return array<string,mixed>
     */
    public function getWellKnownFolder(Account $account, string $wellKnownName): array
    {
        return $this->request($account, 'GET', GraphRoot::url($account) . '/mailFolders/' . rawurlencode($wellKnownName), [
            'query' => ['$select' => 'id,displayName,parentFolderId'],
        ])->toArray();
    }

    // ── Messages ─────────────────────────────────────────────────────────────

    /**
     * Run a delta query over one folder.
     *
     * Pass the stored deltaLink to get only changes since last run; pass null
     * to start a fresh enumeration. Returns the light message projection plus
     * the new deltaLink to persist.
     *
     * Removed items arrive as `['id' => …, '@removed' => ['reason' => …]]`.
     *
     * @return array{items: list<array<string,mixed>>, deltaLink: string|null, resyncRequired: bool}
     */
    public function deltaMessages(Account $account, string $folderId, ?string $deltaLink): array
    {
        if (null !== $deltaLink && '' !== $deltaLink) {
            $url   = $deltaLink;
            $query = [];
        } else {
            $url   = GraphRoot::url($account) . '/mailFolders/' . rawurlencode($folderId) . '/messages/delta';
            // $select is honoured on the INITIAL call only and then sticks for
            // the whole delta chain — do not re-send it on follow-ups.
            $query = ['$select' => self::DELTA_SELECT];
        }

        try {
            $result = $this->collectPages($account, $url, $query);
        } catch (GraphResyncRequiredException) {
            return [
                'items'          => [],
                'deltaLink'      => null,
                'resyncRequired' => true,
            ];
        }

        return [
            'items'          => $result['items'],
            'deltaLink'      => $result['deltaLink'],
            'resyncRequired' => false,
        ];
    }

    /**
     * One page of a folder's first enumeration, newest mail first.
     *
     * deltaMessages() reads a delta round to its end, which is right for a
     * round that carries the last quarter of an hour and wrong for the one
     * that carries a folder's whole history: that is a listing of everything
     * in it, made in one go by whoever asked. This is the same round a page at
     * a time, for MailImporter — pass null to begin, and then whatever came
     * back as `nextLink` until a `deltaLink` arrives instead. That link is the
     * folder's, exactly as if deltaMessages() had been given null.
     *
     * `$orderby=receivedDateTime desc` is the one ordering a message delta
     * accepts, and it is what puts the mail somebody is looking for on the
     * first page instead of the last. The page size is a preference the server
     * is free to round, so nothing may depend on it being exact.
     *
     * A link the server no longer honours answers `resyncRequired`, as it
     * does for deltaMessages(): the enumeration starts again from null.
     *
     * @return array{items: list<array<string,mixed>>, nextLink: string|null, deltaLink: string|null, resyncRequired: bool}
     */
    public function deltaMessagesPage(Account $account, string $folderId, ?string $nextLink, int $pageSize): array
    {
        $options = [
            // One header, both preferences: request() merges by header name,
            // and a second `Prefer` would replace the immutable-id one.
            'headers' => ['Prefer' => sprintf('IdType="ImmutableId", odata.maxpagesize=%d', $pageSize)],
        ];

        if (null !== $nextLink && '' !== $nextLink) {
            $url = $nextLink;
        } else {
            $url              = GraphRoot::url($account) . '/mailFolders/' . rawurlencode($folderId) . '/messages/delta';
            $options['query'] = [
                '$select'  => self::DELTA_SELECT,
                '$orderby' => 'receivedDateTime desc',
            ];
        }

        try {
            $body = $this->request($account, 'GET', $url, $options)->toArray();
        } catch (GraphResyncRequiredException) {
            return ['items' => [], 'nextLink' => null, 'deltaLink' => null, 'resyncRequired' => true];
        }

        $next  = $body['@odata.nextLink'] ?? null;
        $delta = $body['@odata.deltaLink'] ?? null;

        return [
            'items'          => array_values($body['value'] ?? []),
            'nextLink'       => is_string($next) && '' !== $next ? $next : null,
            'deltaLink'      => is_string($delta) && '' !== $delta ? $delta : null,
            'resyncRequired' => false,
        ];
    }

    /**
     * The newest messages a folder received since a moment, in the delta
     * projection and at most `$limit` of them.
     *
     * For a folder that has no delta link yet because its history is still
     * being read. Such a folder cannot be asked what changed, but it can be
     * asked what arrived, and that is the half that cannot wait for an import
     * to end. One request and one page: more than `$limit` new messages in a
     * folder between two syncs is the import's to find.
     *
     * @return list<array<string,mixed>>
     */
    public function listReceivedSince(Account $account, string $folderId, \DateTimeImmutable $since, int $limit): array
    {
        $body = $this->request(
            $account,
            'GET',
            GraphRoot::url($account) . '/mailFolders/' . rawurlencode($folderId) . '/messages',
            ['query' => [
                '$select'  => self::DELTA_SELECT,
                // Filter and order on the same property, in that order: Graph
                // refuses a sort on a property the filter does not lead with.
                '$filter'  => 'receivedDateTime ge ' . $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                '$orderby' => 'receivedDateTime desc',
                '$top'     => $limit,
            ]],
        )->toArray();

        return array_values($body['value'] ?? []);
    }

    /**
     * Fetch full message resources for up to BATCH_LIMIT ids in one $batch POST.
     *
     * Graph sub-responses fail INDIVIDUALLY — a 200 on the outer batch says
     * nothing about the parts. Successes and throttled ids are therefore
     * returned separately so the caller can requeue only what needs retrying.
     *
     * @param list<string> $ids
     * @return array{messages: list<array<string,mixed>>, throttled: list<string>, failed: array<string,int>, errors: array<string,string>}
     */
    /** The $select for this mailbox: with the invite flag unless it refused it. */
    private function messageSelect(Account $account): string
    {
        return true === isset($this->inviteSelectUnsupported[(int) $account->id])
            ? self::MESSAGE_SELECT
            : self::MESSAGE_SELECT . ',' . self::INVITE_SELECT;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string,mixed>
     */
    private function fetchMessageBatch(Account $account, array $ids, string $select): array
    {
        $requests = [];

        foreach ($ids as $index => $id) {
            $requests[] = [
                'id'      => (string) $index,
                'method'  => 'GET',
                'url'     => GraphRoot::path($account) . '/messages/' . rawurlencode($id) . '?$select=' . $select,
                // Sub-request headers do NOT inherit from the outer POST.
                'headers' => ['Prefer' => 'IdType="ImmutableId"'],
            ];
        }

        return $this->request($account, 'POST', self::BATCH, [
            'json' => ['requests' => $requests],
        ])->toArray();
    }

    /**
     * Whether a batch failed because the mailbox will not serve the invite
     * flag, rather than for anything to do with the messages in it.
     *
     * One sub-response is enough to tell: the $select is parsed before the id
     * is looked at, so a mailbox that refuses it refuses all of them.
     *
     * @param array<string,mixed> $response
     */
    private function rejectsInviteSelect(array $response): bool
    {
        foreach ($response['responses'] ?? [] as $sub) {
            if (400 !== (int) ($sub['status'] ?? 0)) {
                continue;
            }

            $message = (string) ($sub['body']['error']['message'] ?? '');

            if (true === str_contains($message, 'meetingMessageType')) {
                return true;
            }
        }

        return false;
    }

    public function batchGetMessages(Account $account, array $ids): array
    {
        $ids = array_values($ids);

        if (count($ids) === 0) {
            return ['messages' => [], 'throttled' => [], 'failed' => [], 'errors' => []];
        }

        if (count($ids) > self::BATCH_LIMIT) {
            throw new \InvalidArgumentException(sprintf(
                'Graph $batch accepts at most %d sub-requests, %d given.',
                self::BATCH_LIMIT,
                count($ids),
            ));
        }

        $response = $this->fetchMessageBatch($account, $ids, $this->messageSelect($account));

        // A mailbox that will not serve the invite flag fails EVERY
        // sub-request on the $select, so the batch comes back entirely 400 and
        // the account syncs nothing at all. Retried once without it, and
        // remembered, so the cost is one wasted batch per worker rather than
        // an account that never syncs again.
        if (true === $this->rejectsInviteSelect($response)) {
            $this->inviteSelectUnsupported[(int) $account->id] = true;

            $response = $this->fetchMessageBatch($account, $ids, self::MESSAGE_SELECT);
        }

        $messages  = [];
        $throttled = [];
        $failed    = [];
        $errors    = [];

        foreach ($response['responses'] ?? [] as $sub) {
            $index  = (int) ($sub['id'] ?? -1);
            $status = (int) ($sub['status'] ?? 0);
            $id     = $ids[$index] ?? null;

            if (null === $id) {
                continue;
            }

            if ($status >= 200 && $status < 300) {
                $body = $sub['body'] ?? null;

                if (true === is_array($body)) {
                    $messages[] = $body;
                }

                continue;
            }

            if (429 === $status || 503 === $status) {
                $throttled[] = $id;
                continue;
            }

            $failed[$id] = $status;

            // Graph puts the reason in the sub-response body, and a status on
            // its own does not identify it: a 400 here can be a malformed id,
            // a $select the mailbox will not serve, or a message type that has
            // no MIME. Carried alongside rather than replacing the status, so
            // the callers that only count failures stay as they are.
            $error = $sub['body']['error'] ?? null;

            if (true === is_array($error)) {
                $errors[$id] = trim(sprintf(
                    '%s: %s',
                    (string) ($error['code'] ?? 'unknown'),
                    (string) ($error['message'] ?? ''),
                ), ': ');
            }
        }

        return [
            'messages'  => $messages,
            'throttled' => $throttled,
            'failed'    => $failed,
            'errors'    => $errors,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function getMessage(Account $account, string $messageId): array
    {
        // Same select as the batch, invite flag included where the mailbox
        // serves it — see messageSelect(). A single fetch asking for more than
        // the batch did would return a differently-shaped message for the same
        // id, which is the kind of difference that surfaces much later.
        return $this->request($account, 'GET', GraphRoot::url($account) . '/messages/' . rawurlencode($messageId), [
            'query' => ['$select' => $this->messageSelect($account)],
        ])->toArray();
    }

    /**
     * Fetch the original MIME bytes of a message.
     *
     * $value returns the raw message rather than the JSON resource, so unlike
     * every other call here the response is not decoded.
     */
    public function getRawMessage(Account $account, string $messageId): string
    {
        return $this->request($account, 'GET', GraphRoot::url($account) . '/messages/' . rawurlencode($messageId) . '/$value')
            ->getContent();
    }

    /**
     * Update mutable message state (isRead, flag, categories).
     *
     * @param array<string,mixed> $properties
     */
    public function patchMessage(Account $account, string $messageId, array $properties): void
    {
        $this->request($account, 'PATCH', GraphRoot::url($account) . '/messages/' . rawurlencode($messageId), [
            'json' => $properties,
        ])->getContent();
    }

    /**
     * Destroy a message, for good.
     *
     * Graph's DELETE is a permanent delete — it is not the same as moving to
     * the Deleted Items folder, which is what moveMessage() into the
     * Trash-role folder does. plMail only reaches this from an explicit
     * "delete forever"; see MessagePurger.
     *
     * A 404 is left to the caller rather than swallowed here: for a purge it
     * means somebody else already deleted it, which is a success, but this
     * client has no way to know that is the context.
     */
    public function deleteMessage(Account $account, string $messageId): void
    {
        $this->request($account, 'DELETE', GraphRoot::url($account) . '/messages/' . rawurlencode($messageId))
            ->getContent();
    }

    /**
     * Move a message to another folder. Returns the moved resource — whose id
     * is unchanged when immutable ids are in play, and different when they
     * are not, which is exactly why callers must re-read it.
     *
     * @return array<string,mixed>
     */
    public function moveMessage(Account $account, string $messageId, string $destinationFolderId): array
    {
        return $this->request($account, 'POST', GraphRoot::url($account) . '/messages/' . rawurlencode($messageId) . '/move', [
            'json' => ['destinationId' => $destinationFolderId],
        ])->toArray();
    }

    // ── Attachments ──────────────────────────────────────────────────────────

    /**
     * Attachment metadata for a message. `contentBytes` is inlined only for
     * small fileAttachments, so this deliberately does not request it — the
     * bytes are pulled lazily by getAttachmentContent().
     *
     * @return list<array<string,mixed>>
     */
    public function listAttachments(Account $account, string $messageId): array
    {
        $response = $this->request(
            $account,
            'GET',
            GraphRoot::url($account) . '/messages/' . rawurlencode($messageId) . '/attachments',
            ['query' => ['$select' => self::ATTACHMENT_SELECT]],
        )->toArray();

        return array_values($response['value'] ?? []);
    }

    /**
     * Attachment metadata for many messages in one $batch POST.
     *
     * Graph does not inline attachment metadata on the message resource the
     * way Gmail's payload tree does, so without this the importer would issue
     * one extra request per message that has attachments.
     *
     * @param list<string> $messageIds
     * @return array<string, list<array<string,mixed>>>  messageId => attachments
     */
    public function batchListAttachments(Account $account, array $messageIds): array
    {
        $messageIds = array_values($messageIds);

        if (count($messageIds) === 0) {
            return [];
        }

        $result = [];

        foreach (array_chunk($messageIds, self::BATCH_LIMIT) as $chunk) {
            $requests = [];

            foreach ($chunk as $index => $id) {
                $requests[] = [
                    'id'      => (string) $index,
                    'method'  => 'GET',
                    'url'     => GraphRoot::path($account) . '/messages/' . rawurlencode($id)
                        . '/attachments?$select=' . self::ATTACHMENT_SELECT,
                    'headers' => ['Prefer' => 'IdType="ImmutableId"'],
                ];
            }

            $response = $this->request($account, 'POST', self::BATCH, [
                'json' => ['requests' => $requests],
            ])->toArray();

            foreach ($response['responses'] ?? [] as $sub) {
                $index  = (int) ($sub['id'] ?? -1);
                $status = (int) ($sub['status'] ?? 0);
                $id     = $chunk[$index] ?? null;

                if (null === $id || $status < 200 || $status >= 300) {
                    continue;
                }

                $result[$id] = array_values($sub['body']['value'] ?? []);
            }
        }

        return $result;
    }

    /**
     * Raw bytes of a fileAttachment. `/$value` streams the content directly
     * and sidesteps the ~3MB contentBytes inlining limit.
     */
    public function getAttachmentContent(Account $account, string $messageId, string $attachmentId): string
    {
        return $this->request(
            $account,
            'GET',
            GraphRoot::url($account) . '/messages/' . rawurlencode($messageId)
            . '/attachments/' . rawurlencode($attachmentId) . '/$value',
        )->getContent();
    }

    // ── Send ─────────────────────────────────────────────────────────────────

    /**
     * Send pre-built RFC822 MIME.
     *
     * Graph accepts a base64-encoded MIME body on /sendMail when the request
     * Content-Type is text/plain, which lets us reuse the same MIME that
     * MessageSendService already builds for SMTP and Gmail. Sent Items is
     * filed by the service. Hard limit is 4MB for this route; above that a
     * draft + upload session is required.
     */
    public function sendMime(Account $account, string $mime): void
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('POST', GraphRoot::url($account) . '/sendMail', [
            'auth_bearer' => $token,
            'headers'     => ['Content-Type' => 'text/plain'],
            'body'        => base64_encode($mime),
        ]);

        $this->assertSuccess($response);
    }

    /**
     * Whether Sent Items holds a message with this Message-ID — how a send
     * whose answer was lost is settled before it is tried again (#125).
     *
     * A GET, so the scoped client retries a 5xx on it (see
     * GraphRetryStrategy), which is right here: asking twice is harmless.
     */
    public function hasSentMessage(Account $account, string $messageId): bool
    {
        // Graph keeps the angle brackets; plMail stores the id without them.
        // An apostrophe is doubled, OData's escape inside a quoted literal.
        $literal = str_replace("'", "''", '<' . $messageId . '>');

        $response = $this->request($account, 'GET', GraphRoot::url($account) . '/mailFolders/sentitems/messages', [
            'query' => [
                '$filter' => sprintf("internetMessageId eq '%s'", $literal),
                '$select' => 'id',
                '$top'    => 1,
            ],
        ]);

        return [] !== ($response->toArray(false)['value'] ?? []);
    }

    // ── Batched writes ───────────────────────────────────────────────────────

    /**
     * PATCH many messages in one $batch POST.
     *
     * Graph has no batchModify equivalent, so without this a "mark 200 threads
     * read" action becomes 200 requests against a mailbox that permits roughly
     * four concurrent — which reliably produces 429s on an action that feels
     * instant in the UI.
     *
     * @param array<string, array<string,mixed>> $patches  graphId => properties
     *
     * @return array{throttled: list<string>, failed: array<string,int>, refusals: array<string,string>}
     */
    public function batchPatchMessages(Account $account, array $patches): array
    {
        return $this->batchWrite($account, $patches, function (string $id, mixed $body) use ($account): array {
            return [
                'method' => 'PATCH',
                'url'    => GraphRoot::path($account) . '/messages/' . rawurlencode($id),
                'body'   => $body,
            ];
        });
    }

    /**
     * Move many messages into one destination folder in a single $batch POST.
     *
     * Sub-responses carry the moved resource, whose id differs from the input
     * on mailboxes without immutable-id support — hence the id map in the
     * return value.
     *
     * @param list<string> $graphIds
     *
     * @return array{moved: array<string,string>, throttled: list<string>, failed: array<string,int>, refusals: array<string,string>}
     */
    public function batchMoveMessages(Account $account, array $graphIds, string $destinationFolderId): array
    {
        $payloads = [];

        foreach ($graphIds as $graphId) {
            $payloads[$graphId] = ['destinationId' => $destinationFolderId];
        }

        $result = $this->batchWrite(
            $account,
            $payloads,
            function (string $id, mixed $body) use ($account): array {
                return [
                    'method' => 'POST',
                    'url'    => GraphRoot::path($account) . '/messages/' . rawurlencode($id) . '/move',
                    'body'   => $body,
                ];
            },
            $moved,
        );

        return [
            'moved'     => $moved,
            'throttled' => $result['throttled'],
            'failed'    => $result['failed'],
            'refusals'  => $result['refusals'],
        ];
    }

    // ── Master categories ────────────────────────────────────────────────────

    /**
     * The mailbox's category definitions.
     *
     * Enumerated up front by GraphCategorySyncer, exactly as GmailLabelSyncer
     * enumerates labels — discovering them from individual messages' category
     * arrays would trickle them in one at a time with no colour and no
     * complete list.
     *
     * @return list<array<string,mixed>>
     */
    public function listMasterCategories(Account $account): array
    {
        $response = $this->request($account, 'GET', GraphRoot::url($account) . '/outlook/masterCategories')->toArray();

        return array_values($response['value'] ?? []);
    }

    /**
     * Define a new category on the mailbox so it can be applied to messages.
     *
     * The colour is the label's own, mapped through GraphCategoryColorMapper.
     * Safe to send here because a category being created has no Outlook colour
     * to lose — the drift a 25-to-9 map can cause needs a round trip, and this
     * is the one direction that never makes one. Callers that have no label to
     * hand pass null and get Graph's `none`.
     *
     * @return array<string,mixed>
     */
    public function createMasterCategory(Account $account, string $displayName, ?string $preset = null): array
    {
        return $this->request($account, 'POST', GraphRoot::url($account) . '/outlook/masterCategories', [
            'json' => [
                'displayName' => $displayName,
                'color'       => $preset ?? GraphCategoryColorMapper::NO_COLOR,
            ],
        ])->toArray();
    }

    /**
     * Rename a category. Graph keys category membership on displayName, so a
     * rename here does NOT re-tag existing messages — the sync layer reconciles
     * them on the next pass. Graph documents displayName as fixed once created;
     * ApplyLabelStructureHandler::replaceCategory() answers a refusal.
     */
    public function patchMasterCategory(Account $account, string $categoryId, string $displayName): void
    {
        $this->request($account, 'PATCH', GraphRoot::url($account) . '/outlook/masterCategories/' . rawurlencode($categoryId), [
            'json' => ['displayName' => $displayName],
        ])->getContent();
    }

    public function deleteMasterCategory(Account $account, string $categoryId): void
    {
        $this->request($account, 'DELETE', GraphRoot::url($account) . '/outlook/masterCategories/' . rawurlencode($categoryId))
            ->getContent();
    }

    // ── Mail folders ─────────────────────────────────────────────────────────

    /**
     * Create a mail folder, optionally nested under an existing one.
     *
     * @return array<string,mixed>  the created folder resource (id, displayName, …)
     */
    public function createFolder(Account $account, string $displayName, ?string $parentFolderId = null): array
    {
        $url = null === $parentFolderId
            ? GraphRoot::url($account) . '/mailFolders'
            : GraphRoot::url($account) . '/mailFolders/' . rawurlencode($parentFolderId) . '/childFolders';

        return $this->request($account, 'POST', $url, [
            'json' => ['displayName' => $displayName],
        ])->toArray();
    }

    public function patchFolder(Account $account, string $folderId, string $displayName): void
    {
        $this->request($account, 'PATCH', GraphRoot::url($account) . '/mailFolders/' . rawurlencode($folderId), [
            'json' => ['displayName' => $displayName],
        ])->getContent();
    }

    /**
     * Delete a mail folder. Graph deletes the messages inside it too, which is
     * why the caller must refuse to do this for a folder-backed label that
     * still holds mail.
     */
    public function deleteFolder(Account $account, string $folderId): void
    {
        $this->request($account, 'DELETE', GraphRoot::url($account) . '/mailFolders/' . rawurlencode($folderId))
            ->getContent();
    }

    /**
     * How many things a mail folder holds — messages and folders inside it —
     * or null when it no longer exists.
     *
     * The check deleteFolder() needs before it is called: Graph removes a
     * folder's mail along with it, and its child folders with all of theirs.
     * totalItemCount alone does not see those, so a subfolder plMail never
     * synced would go with its parent; childFolderCount is counted beside it.
     * Null rather than an exception for a folder already gone, because for a
     * caller about to delete it that is the outcome it wanted.
     */
    public function folderContentCount(Account $account, string $folderId): ?int
    {
        try {
            $folder = $this->request(
                $account,
                'GET',
                GraphRoot::url($account) . '/mailFolders/' . rawurlencode($folderId) . '?$select=totalItemCount,childFolderCount',
            )->toArray();
        } catch (GraphApiException $e) {
            if (404 === $e->getStatus()) {
                return null;
            }

            throw $e;
        }

        return (int) ($folder['totalItemCount'] ?? 0) + (int) ($folder['childFolderCount'] ?? 0);
    }

    // ── Subscriptions (push) ─────────────────────────────────────────────────

    /**
     * Create a change subscription over the mailbox.
     *
     * Graph validates $notificationUrl synchronously during this call: it POSTs
     * a validationToken and expects a 200 with the raw token echoed back within
     * 10 seconds. If the URL is not publicly reachable — which it will not be
     * behind a misconfigured reverse proxy — this throws, and the caller falls
     * back to polling.
     *
     * @return array<string,mixed>
     */
    public function createSubscription(
        Account            $account,
        string             $notificationUrl,
        string             $lifecycleNotificationUrl,
        string             $clientState,
        \DateTimeImmutable $expiresAt,
    ): array {
        return $this->request($account, 'POST', self::BASE . '/subscriptions', [
            'json' => [
                'changeType'               => 'created,updated,deleted',
                'notificationUrl'          => $notificationUrl,
                'lifecycleNotificationUrl' => $lifecycleNotificationUrl,
                'resource'                 => GraphRoot::path($account) . '/messages',
                'clientState'              => $clientState,
                'expirationDateTime'       => $expiresAt->format(\DATE_ATOM),
            ],
        ])->toArray();
    }

    /**
     * Push the expiry out. Subscriptions must be renewed before they lapse;
     * once expired they cannot be revived and a new one must be created.
     *
     * @return array<string,mixed>
     */
    public function renewSubscription(Account $account, string $subscriptionId, \DateTimeImmutable $expiresAt): array
    {
        return $this->request($account, 'PATCH', self::BASE . '/subscriptions/' . rawurlencode($subscriptionId), [
            'json' => ['expirationDateTime' => $expiresAt->format(\DATE_ATOM)],
        ])->toArray();
    }

    public function deleteSubscription(Account $account, string $subscriptionId): void
    {
        $this->request($account, 'DELETE', self::BASE . '/subscriptions/' . rawurlencode($subscriptionId))
            ->getContent();
    }

    // ── Maintenance ──────────────────────────────────────────────────────────

    /**
     * Convert stored ids between formats — the repair tool for rows written
     * before immutable ids were enabled, or by a code path that missed the
     * Prefer header. Accepts up to 1000 ids per call.
     *
     * @param list<string> $ids
     * @return array<string,string>  inputId => targetId
     */
    public function translateExchangeIds(
        Account $account,
        array   $ids,
        string  $sourceFormat = 'restId',
        string  $targetFormat = 'restImmutableEntryId',
    ): array {
        if (count($ids) === 0) {
            return [];
        }

        $response = $this->request($account, 'POST', GraphRoot::url($account) . '/translateExchangeIds', [
            'json' => [
                'inputIds'             => array_values($ids),
                'sourceIdType'         => $sourceFormat,
                'targetIdType'         => $targetFormat,
            ],
        ])->toArray();

        $map = [];

        foreach ($response['value'] ?? [] as $entry) {
            $source = (string) ($entry['sourceId'] ?? '');
            $target = (string) ($entry['targetId'] ?? '');

            if ('' !== $source && '' !== $target) {
                $map[$source] = $target;
            }
        }

        return $map;
    }

    /**
     * Does this mailbox actually honour immutable ids?
     *
     * Graph echoes `Preference-Applied: IdType="ImmutableId"` when it does.
     * Personal accounts and shared mailboxes frequently do not. Probed once at
     * connect time and cached on the Account.
     */
    public function probeImmutableIds(Account $account): bool
    {
        $response = $this->request($account, 'GET', GraphRoot::url($account) . '/messages', [
            'query' => ['$top' => 1, '$select' => 'id'],
        ]);

        $applied = $response->getHeaders(false)['preference-applied'] ?? [];

        foreach ($applied as $value) {
            if (true === str_contains((string) $value, 'ImmutableId')) {
                return true;
            }
        }

        return false;
    }
// ── Profile (beta) ───────────────────────────────────────────────────────

    /**
     * All addresses Graph knows for this mailbox, via the beta Profile API.
     *
     * This is the only Graph surface that returns a personal account's extra
     * addresses — /me, proxyAddresses and otherMails omit them entirely. Beta,
     * so an empty/failed result is treated as "nothing extra to seed", never an
     * error. Note it still does NOT expose a friendly outlook.com alias — only
     * the custom-domain primary and the internal canonical outlook_… address —
     * so friendly aliases have to be added by hand.
     *
     * @return list<array{address: string, displayName: ?string, type: ?string}>
     */
    public function listProfileEmails(Account $account): array
    {
        // A beta /me endpoint: nothing to ask with an app-only token (#1085).
        if (true === GraphRoot::isAppOnly($account)) {
            return [];
        }

        $token = $this->tokenManager->getValidAccessToken($account);

        try {
            $response = $this->httpClient->request(
                'GET',
                'https://graph.microsoft.com/beta/me/profile/emails',
                ['auth_bearer' => $token],
            );

            if (200 !== $response->getStatusCode()) {
                return [];
            }

            $entries = $response->toArray(false)['value'] ?? [];
        } catch (\Throwable) {
            return [];
        }

        $emails = [];

        foreach ($entries as $entry) {
            $address = strtolower(trim((string) ($entry['address'] ?? '')));

            if ('' === $address) {
                continue;
            }

            $displayName = trim((string) ($entry['displayName'] ?? ''));

            $emails[] = [
                'address'     => $address,
                'displayName' => '' !== $displayName ? $displayName : null,
                'type'        => isset($entry['type']) ? (string) $entry['type'] : null,
            ];
        }

        return $emails;
    }
    // ── Private ──────────────────────────────────────────────────────────────

    /**
     * Follow @odata.nextLink until exhausted, accumulating `value` entries.
     *
     * @param array<string,mixed> $query
     * @return array{items: list<array<string,mixed>>, deltaLink: string|null}
     */
    private function collectPages(Account $account, string $url, array $query): array
    {
        $items     = [];
        $deltaLink = null;
        $next      = $url;
        $first     = true;

        while (null !== $next) {
            $options = [];

            // nextLink/deltaLink already carry every parameter they need.
            if (true === $first && count($query) > 0) {
                $options['query'] = $query;
            }

            $body = $this->request($account, 'GET', $next, $options)->toArray();
            $first = false;

            foreach ($body['value'] ?? [] as $item) {
                $items[] = $item;
            }

            $next = $body['@odata.nextLink'] ?? null;

            if (true === array_key_exists('@odata.deltaLink', $body)) {
                $deltaLink = (string) $body['@odata.deltaLink'];
            }
        }

        return [
            'items'     => $items,
            'deltaLink' => $deltaLink,
        ];
    }

    /**
     * Shared assembly + partial-failure handling for write batches.
     *
     * Identical throttle semantics to batchGetMessages(): a 200 on the outer
     * POST says nothing about the parts, so successes, throttled ids and hard
     * failures are separated for the caller.
     *
     * @param array<string, mixed>                     $payloads  graphId => request body
     * @param callable(string, mixed): array<string,mixed> $build   builds one sub-request
     * @param array<string,string>|null                 $resultIds out-param: graphId => returned id
     *
     * @return array{throttled: list<string>, failed: array<string,int>, refusals: array<string,string>}
     *               `failed` is graphId => HTTP status, as it has always been.
     *               `refusals` is graphId => the error CODE Graph gave, which
     *               was being thrown away — see the note on the loop below.
     */
    private function batchWrite(Account $account, array $payloads, callable $build, ?array &$resultIds = null): array
    {
        $throttled = [];
        $failed    = [];
        $refusals  = [];
        $resultIds = [];

        if (count($payloads) === 0) {
            return ['throttled' => [], 'failed' => [], 'refusals' => []];
        }

        foreach (array_chunk($payloads, self::BATCH_LIMIT, true) as $chunk) {
            $ids      = array_keys($chunk);
            $requests = [];

            foreach ($ids as $index => $graphId) {
                $sub = $build((string) $graphId, $chunk[$graphId]);

                $requests[] = [
                    'id'      => (string) $index,
                    'method'  => $sub['method'],
                    'url'     => $sub['url'],
                    'body'    => $sub['body'],
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Prefer'       => 'IdType="ImmutableId"',
                    ],
                ];
            }

            $response = $this->request($account, 'POST', self::BATCH, [
                'json' => ['requests' => $requests],
            ])->toArray();

            foreach ($response['responses'] ?? [] as $subResponse) {
                $index   = (int) ($subResponse['id'] ?? -1);
                $status  = (int) ($subResponse['status'] ?? 0);
                $graphId = $ids[$index] ?? null;

                if (null === $graphId) {
                    continue;
                }

                if ($status >= 200 && $status < 300) {
                    $returnedId = (string) ($subResponse['body']['id'] ?? '');

                    if ('' !== $returnedId) {
                        $resultIds[(string) $graphId] = $returnedId;
                    }

                    continue;
                }

                if (429 === $status || 503 === $status) {
                    $throttled[] = (string) $graphId;
                    continue;
                }

                $failed[(string) $graphId] = $status;

                // The CODE, not only the status, and this is the line that was
                // missing. A $batch answers 200 even when every sub-request
                // inside it was refused, so a refusal never becomes an
                // exception and never passes through any classification — it
                // arrives here, and everything except the bare status was
                // dropped on the floor.
                //
                // `error.code` is the machine-readable half: ErrorAccessDenied,
                // MailboxNotEnabledForRESTAPI, ErrorItemNotFound. Without it a
                // caller can say "a write was refused" and nothing more, which
                // is not enough to tell a user what to do about it.
                $code = $subResponse['body']['error']['code'] ?? null;

                if (true === is_string($code) && '' !== $code) {
                    $refusals[(string) $graphId] = $code;
                }
            }
        }

        return [
            'throttled' => $throttled,
            'failed'    => $failed,
            'refusals'  => $refusals,
        ];
    }

    /**
     * Every outbound call funnels through here so the bearer token and the
     * immutable-id Prefer header are applied uniformly.
     *
     * @param array<string,mixed> $options
     */
    private function request(Account $account, string $method, string $url, array $options = []): ResponseInterface
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $options['auth_bearer'] = $token;
        $options['headers']     = array_merge(
            ['Prefer' => 'IdType="ImmutableId"'],
            $options['headers'] ?? [],
        );

        $response = $this->httpClient->request($method, $url, $options);

        $this->assertSuccess($response);

        return $response;
    }

    private function assertSuccess(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return;
        }

        $body = $response->getContent(false);

        // An expired or invalidated delta token. The chain cannot be resumed;
        // the caller must restart enumeration for that folder.
        if (410 === $status) {
            throw new GraphResyncRequiredException($body);
        }

        if (429 === $status || 503 === $status) {
            $headers    = $response->getHeaders(false);
            $retryAfter = $headers['retry-after'][0] ?? null;
            $retryAfter = null !== $retryAfter && ctype_digit(trim($retryAfter)) ? (int) trim($retryAfter) : null;

            // Said in words, and not just the body. Outlook answers a throttled
            // personal mailbox with an EMPTY body, and that body used to be the
            // whole message: the log line read `"error": ""`, with nothing to
            // say what had happened or which limit it was. The request id is
            // what Microsoft asks for when one of these is to be looked into.
            $message = sprintf('Graph answered %d (throttled)', $status);

            if (null !== $retryAfter) {
                $message .= sprintf(', retry after %d s', $retryAfter);
            }

            $requestId = $headers['request-id'][0] ?? null;

            if (null !== $requestId && '' !== $requestId) {
                $message .= ', request-id ' . $requestId;
            }

            if ('' !== trim($body)) {
                $message .= ': ' . $body;
            }

            throw new GraphThrottledException($message, $retryAfter);
        }

        // Microsoft's side, not ours (#603). The same wording as any other
        // failure, so a search of old logs still finds these, and a class of
        // its own so the end of the retry ladder can tell an outage from a
        // fault. GraphRetryStrategy has already repeated a GET twice by now.
        if (true === in_array($status, GraphUnavailableException::STATUSES, true)) {
            throw new GraphUnavailableException(sprintf('Graph request failed with %d: %s', $status, $body), $status);
        }

        throw new GraphApiException(sprintf('Graph request failed with %d: %s', $status, $body), $status);
    }
}
