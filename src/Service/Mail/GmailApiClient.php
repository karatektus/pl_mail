<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Exception\GmailApiException;
use App\Domain\Exception\GmailPermanentException;
use App\Domain\Exception\GmailThrottledException;
use App\Domain\Helper\MessageIdHelper;
use App\Entity\Mail\Account;
use App\Service\Gmail\GmailQuotaPacer;
use App\Service\OAuth\OAuthTokenManager;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Thin wrapper around the Gmail REST API endpoints needed for sync.
 *
 * Intentionally slim: every method returns the decoded JSON array directly
 * so callers can deal with the data without knowing about HTTP.
 *
 * Docs: https://developers.google.com/gmail/api/reference/rest
 */
final class GmailApiClient
{
    private const BASE  = 'https://gmail.googleapis.com/gmail/v1/users/me';
    private const UPLOAD = 'https://gmail.googleapis.com/upload/gmail/v1/users/me';
    private const string BATCH = 'https://www.googleapis.com/batch/gmail/v1';

    /**
     * Gmail reports quota rejections as 403, not 429 — the status alone cannot
     * tell these apart from a permissions failure, so the reason in the body is
     * the only thing that can.
     */
    /**
     * Gmail's own ceiling on `ids` for batchModify and batchDelete.
     *
     * Documented by Google and enforced with `400 invalidArgument: Number of
     * ids cannot exceed 1000`. Not a tuning knob: sending 1001 is refused
     * outright, and the request is not partially applied.
     */
    private const int IDS_PER_BATCH = 1000;

    /**
     * How many messages.get go into one batch request. See getMessages() for
     * why it is not the fifty a caller hands over.
     */
    private const int MESSAGES_PER_REQUEST = 5;

    /**
     * Records per history.list page: the most Gmail accepts. See
     * historyPages().
     */
    private const int HISTORY_PAGE_SIZE = 500;

    private const array TRANSIENT_REASONS = [
        'rateLimitExceeded',
        'userRateLimitExceeded',
        'quotaExceeded',
    ];

    /**
     * The 403s that answer identically forever. Anything not listed here or in
     * TRANSIENT_REASONS stays unclassified on purpose: guessing wrong in the
     * permanent direction hides a real outage behind a dead-lettered job.
     */
    private const array PERMANENT_REASONS = [
        'insufficientPermissions',
        'dailyLimitExceeded',
        'accountSuspended',
    ];

    public function __construct(
        #[Target('gmail.client')]
        private readonly HttpClientInterface $httpClient,
        private readonly OAuthTokenManager  $tokenManager,
        private readonly GmailQuotaPacer    $pacer,
    ) {}

    // ── messages ─────────────────────────────────────────────────────────────

    /**
     * Send a message: the RFC 822 source as it is (#125).
     *
     * Through the upload endpoint, as a multipart upload of the metadata and
     * the message (#1205). The plain endpoint takes the message base64url'd
     * inside a JSON body, a third larger on the wire, and Google documents no
     * size it accepts; the upload endpoint is the one documented for messages
     * with attachments. The limit a send is held to before it gets here is
     * Gmail's own, read off its SMTP server (SendSizeLimit).
     *
     * Through assertSuccess() like every other call here, so a quota refusal
     * is a GmailThrottledException — reported to the pacer, and carrying how
     * long the account is being left alone — and a refusal that will not
     * clear is a GmailPermanentException. Not charged to the pacer: sends are
     * few, and pacing them is out of scope until it causes trouble.
     *
     * A network failure is left as the HttpClient's TransportException, for
     * GmailApiSender to tell "never left" from "answer lost".
     *
     * $threadId puts the mail in that Gmail thread. Gmail does not work it out
     * from In-Reply-To and References for a send the way it does for mail it
     * receives: without the id a reply starts a thread of its own, and the
     * other side's answer follows it there (#676).
     *
     * Answers the Gmail id of the sent message, or null if Gmail named none.
     */
    public function sendMime(Account $account, string $mime, ?string $threadId = null): ?string
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $metadata = [];

        if (null !== $threadId && '' !== $threadId) {
            $metadata['threadId'] = $threadId;
        }

        // A boundary the message cannot contain: random, and checked anyway.
        do {
            $boundary = 'plmail-' . bin2hex(random_bytes(16));
        } while (true === str_contains($mime, $boundary));

        $body = sprintf("--%s\r\n", $boundary)
            . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
            . json_encode((object) $metadata, JSON_THROW_ON_ERROR) . "\r\n"
            . sprintf("--%s\r\n", $boundary)
            . "Content-Type: message/rfc822\r\n\r\n"
            . $mime . "\r\n"
            . sprintf("--%s--\r\n", $boundary);

        $response = $this->httpClient->request('POST', self::UPLOAD . '/messages/send', [
            'auth_bearer' => $token,
            'query'       => ['uploadType' => 'multipart'],
            'headers'     => ['Content-Type' => sprintf('multipart/related; boundary=%s', $boundary)],
            'body'        => $body,
        ]);

        $this->assertSuccess($account, $response, 'messages.send');

        // The mail has left. An answer that will not decode is a missing id,
        // not a failure: thrown from here it would be taken for a send that
        // did not go, and the mail sent again.
        try {
            $id = $response->toArray(false)['id'] ?? null;
        } catch (HttpException) {
            return null;
        }

        return true === is_string($id) && '' !== $id ? $id : null;
    }

    /**
     * The Message-ID header of one message, as Gmail holds it: bare, or null
     * when it has none.
     *
     * For a message plMail has just sent (#702): Gmail replaces the
     * Message-ID of mail sent through messages.send, and the send's answer
     * carries only the Gmail id, so the header is read back with this.
     * format=metadata with the one header asked for, the smallest answer
     * messages.get gives.
     */
    public function getMessageIdHeader(Account $account, string $gmailId): ?string
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('GET', self::BASE . '/messages/' . urlencode($gmailId), [
            'auth_bearer' => $token,
            'query'       => ['format' => 'metadata', 'metadataHeaders' => 'Message-ID'],
        ]);

        foreach ($this->decode($account, $response, 'messages.get')['payload']['headers'] ?? [] as $header) {
            if (true === is_array($header) && 'message-id' === strtolower((string) ($header['name'] ?? ''))) {
                $value = MessageIdHelper::normalise((string) ($header['value'] ?? ''));

                return '' !== $value ? $value : null;
            }
        }

        return null;
    }

    /**
     * Whether Sent holds a message with this Message-ID — how a send whose
     * answer was lost is settled before it is tried again (#125).
     */
    public function hasSentMessage(Account $account, string $messageId): bool
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('GET', self::BASE . '/messages', [
            'auth_bearer' => $token,
            'query'       => [
                'q'          => 'in:sent rfc822msgid:' . $messageId,
                'maxResults' => 1,
            ],
        ]);

        $body = $this->decode($account, $response, 'messages.list');

        return [] !== ($body['messages'] ?? []);
    }


    /**
     * List message IDs (and optional thread IDs) matching a query.
     *
     * Returns the raw `messages` array from the API response.
     * Handles pagination automatically and returns all pages concatenated.
     *
     * Every page is paid for: there is no early stop, because nothing asks for
     * a slice of a mailbox any more. Gmail lists newest-first, so a caller that
     * dies partway through has still seen the newest mail first.
     *
     * @param array<string,string|int> $params  e.g. ['maxResults' => 500]
     * @return list<array{id: string, threadId: string}>
     */
    public function listMessages(Account $account, array $params = []): array
    {
        $messages = [];
        $page     = null;

        do {
            $listed = $this->listMessagesPage($account, $params, $page);
            $page   = $listed['nextPageToken'];

            foreach ($listed['messages'] as $m) {
                $messages[] = $m;
            }
        } while (null !== $page);

        return $messages;
    }

    /**
     * One page of a message listing, and the token for the page after it.
     *
     * listMessages() above walks every page before it answers, which for a
     * mailbox of twenty thousand is forty requests and several minutes inside
     * whichever job asked — the first thing a new account did, before a single
     * message was fetched (#42). An import asks for a page, acts on it, and
     * comes back for the next.
     *
     * @param array<string, mixed> $params
     *
     * @return array{messages: list<array<string, mixed>>, nextPageToken: ?string}
     */
    public function listMessagesPage(Account $account, array $params = [], ?string $pageToken = null): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        if (null !== $pageToken) {
            $params['pageToken'] = $pageToken;
        }

        $this->pacer->spend($account, GmailQuotaPacer::UNITS_PER_LIST_PAGE);

        $response = $this->httpClient->request('GET', self::BASE . '/messages', [
            'auth_bearer' => $token,
            'query'       => $params,
        ]);

        $body = $this->decode($account, $response, 'messages.list');
        $next = $body['nextPageToken'] ?? null;

        return [
            'messages'      => array_values($body['messages'] ?? []),
            'nextPageToken' => is_string($next) && '' !== $next ? $next : null,
        ];
    }

    /**
     * Fetch multiple messages (format=full) using the Gmail Batch API.
     *
     * Packs individual messages.get sub-requests into multipart/mixed HTTP
     * POSTs, a few to each. This avoids hammering the per-user per-second
     * quota with individual concurrent requests and dramatically reduces
     * round-trips for large initial syncs.
     *
     * Every requested id is accounted for in the result:
     *   - payloads:  id → decoded message resource (200 parts)
     *   - retryable: ids whose part failed transiently (429/403/5xx) or was
     *                missing from the response — the caller must re-queue them
     *   - gone:      ids Gmail says do not exist (404/410), with that status.
     *                Only these two are Gmail's word about the message itself
     *   - doubtful:  ids answered with anything else — a 400, a 408, a 200 whose
     *                body could not be read — with the status. Worth asking
     *                for again, though not for ever: the caller counts
     *
     * A part refused for the account's sake (401, or a 403 that only
     * re-consent or Google lifts) is in none of them. A refused token is
     * replaced once and those parts asked for again; a refusal that outlives
     * that throws, like the whole request being refused would. It all used to
     * be `gone`, and one refused token wrote off every message asked for
     * with it, for good (#843). Google checks the token per part, so a batch
     * with a dead one is answered 200 with a 401 in each.
     *
     * If part of the batch did arrive it is returned instead of thrown away,
     * and the refused ids are `retryable`: they come round on their own, where
     * the same refusal finds nothing beside it and throws.
     *
     * A whole-batch failure THROWS instead of returning empty — returning
     * empty would let the Messenger message ack and silently drop every id
     * in the batch.
     *
     * EXCEPT A QUOTA REFUSAL, which is not a failure. Whether Google refuses
     * the whole request or some of its parts, the answer is the same: those
     * ids come back as `retryable`, and the pacer has been told, so the
     * caller can ask it how long to wait before trying them again.
     *
     * @param list<string> $messageIds  Maximum 50 per call (enforced by caller via BATCH_SIZE)
     * @return array{payloads: array<string,array<string,mixed>>, retryable: list<string>, gone: array<string,int>, doubtful: array<string,int>}
     */
    public function getMessages(Account $account, array $messageIds): array
    {
        $fetched = [
            'payloads'  => [],
            'retryable' => [],
            'gone'      => [],
            'doubtful'  => [],
        ];

        $tokenReplaced = false;

        // A FEW AT A TIME, with the pacer asked before each few.
        //
        // The limit is "units a minute", but Google does not let a minute's
        // worth be spent in a second: fifty messages in one request are half
        // a minute's worth at once on a project allowed 6,000 a minute, and
        // Google refused part of every such batch — one batch, a refusal, a
        // minute's wait, and the next batch refused the same way (#90). Five
        // messages are three seconds' worth there, which is a burst Google
        // lets through, and the pacer's wait between requests is what keeps
        // the rate under the limit.
        $chunks = array_chunk(array_values($messageIds), self::MESSAGES_PER_REQUEST);

        foreach ($chunks as $index => $chunk) {
            $token = $this->tokenManager->getValidAccessToken($account);
            $part  = $this->getMessagesInOneRequest($account, $chunk, $token);

            if (false === $tokenReplaced && false === $part['refused'] && 401 === $part['denial']?->getStatus()) {
                // Not put back for later: the stored token looks valid until
                // its expiry, so every later try would send the same one.
                $tokenReplaced = true;
                $token         = $this->tokenManager->replaceRejectedToken($account, $token);
                $again         = $this->getMessagesInOneRequest($account, $part['denied'], $token);

                $part = [
                    'payloads'  => $part['payloads'] + $again['payloads'],
                    'retryable' => [...$part['retryable'], ...$again['retryable']],
                    'gone'      => $part['gone'] + $again['gone'],
                    'doubtful'  => $part['doubtful'] + $again['doubtful'],
                    'refused'   => $again['refused'],
                    'denied'    => $again['denied'],
                    'denial'    => $again['denial'],
                ];
            }

            $fetched['payloads'] += $part['payloads'];
            $fetched['retryable'] = [...$fetched['retryable'], ...$part['retryable'], ...$part['denied']];
            $fetched['gone']     += $part['gone'];
            $fetched['doubtful'] += $part['doubtful'];

            // Not while the quota is refusing too: that clears by itself, and
            // the token has not been replaced yet.
            if (false === $part['refused'] && null !== $part['denial'] && [] === $fetched['payloads']) {
                throw $part['denial'];
            }

            if (true === $part['refused'] || null !== $part['denial']) {
                // Not asked for at all: what is left would only be refused
                // too, and counted against the minute all the same.
                foreach (array_slice($chunks, $index + 1) as $rest) {
                    $fetched['retryable'] = [...$fetched['retryable'], ...$rest];
                }

                break;
            }
        }

        return $fetched;
    }

    /**
     * @param list<string> $messageIds at most MESSAGES_PER_REQUEST
     *
     * @return array{payloads: array<string,array<string,mixed>>, retryable: list<string>, gone: array<string,int>, doubtful: array<string,int>, refused: bool, denied: list<string>, denial: ?GmailApiException}
     */
    private function getMessagesInOneRequest(Account $account, array $messageIds, string $token): array
    {
        $this->pacer->spend($account, GmailQuotaPacer::UNITS_PER_MESSAGE * count($messageIds));

        $boundary = 'plmail_batch_' . bin2hex(random_bytes(8));
        $body     = $this->buildBatchBody($messageIds, $boundary);

        $response = $this->httpClient->request('POST', self::BATCH, [
            'auth_bearer' => $token,
            'headers'     => [
                'Content-Type' => 'multipart/mixed; boundary="' . $boundary . '"',
            ],
            'body' => $body,
        ]);

        try {
            // Classified first, so the whole request being refused on quota
            // is recognised as that and not as "the batch request failed".
            $this->assertSuccess($account, $response, 'messages.get(batch)');

            $rawBody = $response->getContent();
        } catch (GmailThrottledException) {
            return [
                'payloads'  => [],
                'retryable' => array_values($messageIds),
                'gone'      => [],
                'doubtful'  => [],
                'refused'   => true,
                'denied'    => [],
                'denial'    => null,
            ];
        } catch (GmailApiException $e) {
            // Refused as a whole, which is every part refused at once.
            if (401 !== $e->getStatus()) {
                throw $e;
            }

            return [
                'payloads'  => [],
                'retryable' => [],
                'gone'      => [],
                'doubtful'  => [],
                'refused'   => false,
                'denied'    => array_values($messageIds),
                'denial'    => $e,
            ];
        } catch (HttpException $e) {
            throw new \RuntimeException(
                'Gmail batch request failed: ' . $e->getMessage(),
                0,
                $e,
            );
        }

        $parsed    = $this->parseBatchResponse($rawBody);

        if (null !== $parsed['refusal']) {
            $this->pacer->refused($account, $parsed['refusal']['limitName'], $parsed['refusal']['limitValue']);
        }

        $result = [
            'payloads'  => $parsed['payloads'],
            'retryable' => [],
            'gone'      => [],
            'doubtful'  => [],
            'refused'   => null !== $parsed['refusal'],
            'denied'    => [],
            'denial'    => null,
        ];

        foreach ($messageIds as $id) {
            if (true === isset($result['payloads'][$id])) {
                continue;
            }

            $status = $parsed['statuses'][$id] ?? null;
            $denial = $parsed['denials'][$id] ?? null;

            // Refused for who is asking, which says nothing about the message.
            if (null !== $denial) {
                $result['denied'][] = $id;
                $result['denial'] ??= $denial;
                continue;
            }

            // A null status is a part missing or unparseable — assume transient.
            // Every 5xx is the server's bad moment, not only the well-known ones.
            if (null === $status || 403 === $status || 429 === $status || $status >= 500) {
                $result['retryable'][] = $id;
                continue;
            }

            if (404 === $status || 410 === $status) {
                $result['gone'][$id] = $status;
                continue;
            }

            $result['doubtful'][$id] = $status;
        }

        return $result;
    }

    /**
     * Fetch a single message in full format.
     *
     * @return array<string,mixed>
     */
    public function getMessage(Account $account, string $messageId): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request(
            'GET',
            self::BASE . '/messages/' . urlencode($messageId),
            [
                'auth_bearer' => $token,
                'query'       => ['format' => 'full'],
            ],
        );

        return $this->decode($account, $response, 'messages.get');
    }

    /**
     * Fetch the original RFC822 bytes of a message.
     *
     * A separate call from getMessage(): format=raw returns the whole message
     * base64url-encoded and omits the parsed payload the sync path needs, so
     * the two cannot be combined. Only called on demand, never during sync.
     */
    public function getRawMessage(Account $account, string $messageId): string
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request(
            'GET',
            self::BASE . '/messages/' . urlencode($messageId),
            [
                'auth_bearer' => $token,
                'query'       => ['format' => 'raw'],
            ],
        );

        $body = $this->decode($account, $response, 'messages.get(raw)');
        $raw  = (string) ($body['raw'] ?? '');

        if ('' === $raw) {
            return '';
        }

        // Gmail uses base64url, which strtr() converts to standard base64.
        return (string) base64_decode(strtr($raw, '-_', '+/'), true);
    }

    // ── history ───────────────────────────────────────────────────────────────

    /**
     * The history records since a given historyId, one page at a time.
     *
     * A generator, and not the list it used to return (#1185). That list held
     * every record of the window until the last page had come in, and after a
     * mass action in Gmail — a category trashed, then Trash emptied — the
     * window holds hundreds of thousands of them, each a nested array. The
     * sync child grew past the machine's memory, was killed, and started again
     * from the same cursor at the next schedule, so the account never received
     * mail again. A page at a time, the caller holds at most one page.
     *
     * Each page carries the cursor that is safe to store once it has been
     * dealt with. Gmail returns the records in increasing historyId order, so
     * on every page but the last that is the id of the page's last record:
     * everything up to it has been seen, and a sync that dies on the next page
     * resumes there rather than at the start of the window. The response's own
     * `historyId` is the mailbox's current one, not the page's, and is safe
     * only on the last page — stored earlier, the records of the pages still
     * to come would be skipped for good.
     *
     * Nothing is requested until the caller starts iterating, so an expired
     * cursor's 404 comes out of the first iteration, not out of this call.
     *
     * @param array<string,string|int> $params
     * @return \Generator<int, array{history: list<array<string,mixed>>, cursor: string}>
     */
    public function historyPages(Account $account, string $startHistoryId, array $params = []): \Generator
    {
        $token  = $this->tokenManager->getValidAccessToken($account);
        $page   = null;
        $cursor = $startHistoryId;

        do {
            // The largest page Gmail allows. A page is bounded memory either
            // way; the default of 100 only multiplies the round trips through
            // a window of hundreds of thousands of records by five.
            $query = array_merge(['maxResults' => self::HISTORY_PAGE_SIZE], $params, ['startHistoryId' => $startHistoryId]);

            if (null !== $page) {
                $query['pageToken'] = $page;
            }

            $response = $this->httpClient->request('GET', self::BASE . '/history', [
                'auth_bearer' => $token,
                'query'       => $query,
            ]);

            $body    = $this->decode($account, $response, 'history.list');
            $page    = $body['nextPageToken'] ?? null;
            $history = array_values($body['history'] ?? []);

            unset($body['history']);

            if (null === $page) {
                if (true === isset($body['historyId'])) {
                    $cursor = (string) $body['historyId'];
                }
            } elseif ([] !== $history && true === isset($history[array_key_last($history)]['id'])) {
                $cursor = (string) $history[array_key_last($history)]['id'];
            }

            yield [
                'history' => $history,
                'cursor'  => $cursor,
            ];
        } while (null !== $page);
    }

    // ── watch / push ──────────────────────────────────────────────────────────

    /**
     * @return array{historyId: string, expiration: string, resourceName: string}
     */
    public function watch(Account $account, string $topicName, string $labelId = 'INBOX'): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('POST', self::BASE . '/watch', [
            'auth_bearer' => $token,
            'json'        => [
                'topicName'           => $topicName,
                'labelIds'            => [$labelId],
                'labelFilterBehavior' => 'INCLUDE',
            ],
        ]);

        return $this->decode($account, $response, 'watch');
    }

    /**
     * Stop an active watch registration.
     */
    public function stopWatch(Account $account): void
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $this->httpClient->request('POST', self::BASE . '/stop', [
            'auth_bearer' => $token,
        ]);
    }

    // ── profile ───────────────────────────────────────────────────────────────

    /**
     * @return array<string,mixed>
     */
    public function getProfile(Account $account): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('GET', self::BASE . '/profile', [
            'auth_bearer' => $token,
        ]);

        return $this->decode($account, $response, 'getProfile');
    }

    /**
     * The address of the mailbox an access token opens, or null when Gmail
     * would not say.
     *
     * For a token that is not on an account yet: a reconnect asks this before
     * it writes anything (OAuthAccountLinker::relink()), so there is no
     * account to refresh against, and nothing to report to the pacer either.
     * Any failure is null — the token lacking the mail scope, Gmail refusing,
     * the network — because the only caller treats "could not prove it" as
     * "refuse", which is the safe answer to all of them.
     */
    public function mailboxAddressForToken(string $accessToken): ?string
    {
        try {
            $response = $this->httpClient->request('GET', self::BASE . '/profile', [
                'auth_bearer' => $accessToken,
            ]);

            if (200 !== $response->getStatusCode()) {
                return null;
            }

            $address = $response->toArray(false)['emailAddress'] ?? null;
        } catch (HttpException) {
            return null;
        }

        return true === is_string($address) && '' !== trim($address) ? trim($address) : null;
    }

    /**
     * All send-as addresses for a Gmail account — the primary plus any verified
     * custom send-as aliases — from the settings API. This is Gmail's analogue
     * of the Graph profile emails. Covered by the https://mail.google.com/ scope
     * we already hold; an empty/failed result is treated as "nothing to seed".
     *
     * @return list<array{address: string, displayName: ?string, isDefault: bool}>
     */
    public function listSendAs(Account $account): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        try {
            $response = $this->httpClient->request('GET', self::BASE . '/settings/sendAs', [
                'auth_bearer' => $token,
            ]);

            if (200 !== $response->getStatusCode()) {
                return [];
            }

            $entries = $response->toArray(false)['sendAs'] ?? [];
        } catch (HttpException) {
            return [];
        }

        $result = [];

        foreach ($entries as $entry) {
            $address = strtolower(trim((string) ($entry['sendAsEmail'] ?? '')));

            if ('' === $address) {
                continue;
            }

            $displayName = trim((string) ($entry['displayName'] ?? ''));

            $result[] = [
                'address'     => $address,
                'displayName' => '' !== $displayName ? $displayName : null,
                'isDefault'   => true === ($entry['isDefault'] ?? false),
            ];
        }

        return $result;
    }

    /**
     * Download a single attachment's bytes.
     */
    public function getAttachment(Account $account, string $messageId, string $attachmentId): string
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request(
            'GET',
            self::BASE . '/messages/' . urlencode($messageId) . '/attachments/' . urlencode($attachmentId),
            ['auth_bearer' => $token],
        );

        $body = $this->decode($account, $response, 'attachments.get');
        $data = (string) ($body['data'] ?? '');

        return base64_decode(strtr($data, '-_', '+/'));
    }


    // ── Batch helpers ─────────────────────────────────────────────────────────

    /**
     * Build the multipart/mixed body for a Gmail Batch API request.
     *
     * Each sub-request is a self-contained HTTP/1.1 GET for messages.get
     * (format=full). The boundary wraps every part.
     *
     * @param list<string> $messageIds
     */
    private function buildBatchBody(array $messageIds, string $boundary): string
    {
        $parts = [];

        foreach ($messageIds as $id) {
            $path = '/gmail/v1/users/me/messages/' . urlencode($id) . '?format=full';

            $parts[] = implode("\r\n", [
                '--' . $boundary,
                'Content-Type: application/http',
                'Content-Id: <' . $id . '>',
                '',
                'GET ' . $path . ' HTTP/1.1',
                'Host: gmail.googleapis.com',
                '',
                '',
            ]);
        }

        return implode('', $parts) . '--' . $boundary . '--';
    }

    /**
     * Parse a multipart/mixed batch response body.
     *
     * Each part carries a Content-ID echoing the sub-request id (Google
     * prefixes it with "response-") and an inner HTTP/1.1 envelope followed
     * by a JSON body. 200 parts are decoded into payloads; every part's
     * status is recorded so the caller can classify failures per id.
     *
     * `refusal` is the first part Google refused on quota, read the way a
     * refused response of its own would be; null when no part was. `denials`
     * are the parts refused for the account's sake, as the exception the same
     * answer to a request of its own throws.
     *
     * @return array{payloads: array<string,array<string,mixed>>, statuses: array<string,int>, denials: array<string,GmailApiException>, refusal: ?array{limitName: string, limitValue: ?int}}
     */
    private function parseBatchResponse(string $rawBody): array
    {
        // The batch response boundary appears on the first non-empty line,
        // preceded by "--". Leading \r\n before the first boundary is normal.
        // Match anywhere in the first 512 bytes to be safe.
        $head = substr($rawBody, 0, 512);

        // Every character RFC 2046 allows in one bar the space: a boundary cut
        // short at an "=" matches no delimiter, and the whole response is then
        // read as one part.
        if (1 !== preg_match('/--([a-zA-Z0-9\'()+_,\-.\/:=?]+)/', $head, $m)) {
            return [
                'payloads' => [],
                'statuses' => [],
                'denials'  => [],
                'refusal'  => null,
            ];
        }

        $boundary = $m[1];
        $payloads = [];
        $statuses = [];
        $denials  = [];
        $refusal  = null;

        // Split on the boundary lines, drop the preamble and epilogue.
        $parts = preg_split('/\r?\n--' . preg_quote($boundary, '/') . '(?:--)?(?:\r?\n|$)/', $rawBody);

        if (false === $parts) {
            return [
                'payloads' => [],
                'statuses' => [],
                'denials'  => [],
                'refusal'  => null,
            ];
        }

        foreach ($parts as $part) {
            $part = ltrim($part, "\r\n");

            if ('' === $part) {
                continue;
            }

            // Which sub-request is this? Google echoes our Content-Id with a
            // "response-" prefix.
            $contentId = null;

            if (1 === preg_match('/^Content-ID:\s*<?(?:response-)?([^>\r\n]+)>?/mi', $part, $cm)) {
                $contentId = trim($cm[1]);
            }

            // Inner HTTP status line.
            $status = null;

            if (1 === preg_match('/HTTP\/[\d.]+\s+(\d{3})/', $part, $sm)) {
                $status = (int) $sm[1];
            }

            // JSON body — everything from the first brace on.
            $jsonStart = strpos($part, '{');
            $json      = false !== $jsonStart ? substr($part, $jsonStart) : '';

            if (200 === $status && '' !== $json) {
                $decoded = $this->decodePart($json);

                if (null !== $decoded && true === isset($decoded['id'])) {
                    $gmailId            = (string) $decoded['id'];
                    $payloads[$gmailId] = $decoded;
                    $statuses[$gmailId] = 200;
                    continue;
                }
            }

            if (null !== $contentId && null !== $status) {
                $statuses[$contentId] = $status;
                $denial               = $this->denial($status, $json);

                if (null !== $denial) {
                    $denials[$contentId] = $denial;
                }
            }

            if (null === $refusal && true === in_array($status, [403, 429], true)) {
                $failure = $this->describeErrorBody($json);

                if (429 === $status || true === in_array($failure['reason'], self::TRANSIENT_REASONS, true)) {
                    $refusal = ['limitName' => $failure['limitName'], 'limitValue' => $failure['limitValue']];
                }
            }
        }

        return [
            'payloads' => $payloads,
            'statuses' => $statuses,
            'denials'  => $denials,
            'refusal'  => $refusal,
        ];
    }

    /**
     * A batch part's status, when it is about the account and not the message.
     *
     * An unrecognised 403 is not one: see PERMANENT_REASONS on why it stays
     * unclassified.
     */
    private function denial(int $status, string $json): ?GmailApiException
    {
        if (401 !== $status && 403 !== $status) {
            return null;
        }

        $failure = $this->describeErrorBody($json);
        $reason  = $failure['reason'];
        $message = sprintf('Gmail messages.get(batch part) failed with %d%s: %s', $status, '' !== $reason ? ' (' . $reason . ')' : '', $failure['message']);

        if (401 === $status) {
            return new GmailApiException($message, $status, $reason);
        }

        return true === in_array($reason, self::PERMANENT_REASONS, true)
            ? new GmailPermanentException($message, $status, $reason)
            : null;
    }

    /**
     * A message's JSON, read even where a character in it is broken: one bad
     * byte, or a snippet cut in the middle of an emoji, is not a reason to
     * have no message at all.
     *
     * Half an emoji is an unpaired surrogate escape, which json_decode()
     * refuses with no flag to say otherwise, so those are replaced first. Walked
     * escape by escape, because "\\ud83d" after an escaped backslash is text.
     *
     * @return array<string,mixed>|null
     */
    private function decodePart(string $json): ?array
    {
        $decoded = json_decode($json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);

        if (JSON_ERROR_UTF16 === json_last_error()) {
            $repaired = preg_replace_callback(
                '/\\\\(?:(ud[89ab][0-9a-f]{2}\\\\ud[c-f][0-9a-f]{2})|(ud[89a-f][0-9a-f]{2})|.)/is',
                static fn (array $escape): string => '' !== ($escape[2] ?? '') ? '\ufffd' : $escape[0],
                $json,
            );

            $decoded = json_decode($repaired ?? $json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return true === is_array($decoded) ? $decoded : null;
    }

    // ── labels ────────────────────────────────────────────────────────────────

    /**
     * @return list<array<string,mixed>>  raw `labels` array from labels.list
     */
    public function listLabels(Account $account): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('GET', self::BASE . '/labels', [
            'auth_bearer' => $token,
        ]);

        $body = $this->decode($account, $response, 'labels.list');

        return $body['labels'] ?? [];
    }

    /**
     * Create a label, optionally with a colour.
     *
     * Safe to send a colour here because a label being created has none at
     * Gmail to lose — the drift a 89-to-9 map can cause needs a round trip,
     * and creation never makes one. The pair comes from
     * GmailLabelColorMapper: Gmail rejects any hex outside its own palette,
     * and takes background and text together or not at all.
     *
     * @param array{backgroundColor: string, textColor: string}|null $color
     *
     * @return array<string,mixed>  the created label resource (id, name, …)
     */
    public function createLabel(Account $account, string $name, ?array $color = null): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $payload = [
            'name'                  => $name,
            'labelListVisibility'   => 'labelShow',
            'messageListVisibility' => 'show',
        ];

        if (null !== $color) {
            $payload['color'] = $color;
        }

        $response = $this->httpClient->request('POST', self::BASE . '/labels', [
            'auth_bearer' => $token,
            'json'        => $payload,
        ]);

        return $this->decode($account, $response, 'labels.create');
    }

    /**
     * Rename an existing label. Gmail carries hierarchy in the name itself
     * ("Work/Invoices"), so a move to a different parent is also a rename.
     *
     * @return array<string,mixed>  the updated label resource
     */
    public function patchLabel(Account $account, string $labelId, string $name): array
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('PATCH', self::BASE . '/labels/' . rawurlencode($labelId), [
            'auth_bearer' => $token,
            'json'        => ['name' => $name],
        ]);

        return $this->decode($account, $response, 'labels.patch');
    }

    /**
     * Delete a label. Gmail removes it from every message it was on; the
     * messages themselves survive.
     *
     * The response is 204 with no body, so it is asserted rather than decoded.
     * A label that is already gone counts as done: the caller's job is to make
     * the label not exist, and failing here would only requeue a delete that
     * can never succeed.
     */
    public function deleteLabel(Account $account, string $labelId): void
    {
        $token = $this->tokenManager->getValidAccessToken($account);

        $response = $this->httpClient->request('DELETE', self::BASE . '/labels/' . rawurlencode($labelId), [
            'auth_bearer' => $token,
        ]);

        if (true === in_array($response->getStatusCode(), [404, 410], true)) {
            return;
        }

        $this->assertSuccess($account, $response, 'labels.delete');
    }

    /**
     * Mutate labels on up to 1000 messages in one call.
     *
     * Gmail answers 204 with no body, so nothing here needs decoding — but the
     * response still has to be asserted. Left unread, the request object is
     * simply discarded and the call cannot fail: archiving a thread while Gmail
     * was rate-limiting us dropped the push on the floor, with no exception for
     * the handler to catch and nothing in the log to say the change never
     * reached Google.
     *
     * @param list<string> $gmailMessageIds
     * @param list<string> $addLabelIds
     * @param list<string> $removeLabelIds
     */
    public function batchModify(Account $account, array $gmailMessageIds, array $addLabelIds, array $removeLabelIds): void
    {
        if (count($gmailMessageIds) === 0) {
            return;
        }

        $token = $this->tokenManager->getValidAccessToken($account);

        // CHUNKED, because Gmail refuses more than a thousand ids in one call:
        // `400 invalidArgument: Number of ids cannot exceed 1000`. Nothing here
        // capped it, so a user selecting a whole view and marking it read sent
        // every id at once — five thousand of them in the case that found this
        // — and the call was refused outright. Messenger then retried the
        // identical request three times, because a 400 was not classified as
        // permanent either.
        //
        // The result was a mark-as-read that changed the rows locally, never
        // reached Gmail, and was quietly reverted by the next sync. From the
        // outside: a button that did nothing, twice, with the reason only in a
        // log the user cannot read.
        //
        // The Graph client has chunked from the start — see BATCH_LIMIT there.
        // This one simply never learned.
        foreach (array_chunk($gmailMessageIds, self::IDS_PER_BATCH) as $chunk) {
            $payload = ['ids' => $chunk];

            if (count($addLabelIds) > 0) {
                $payload['addLabelIds'] = $addLabelIds;
            }

            if (count($removeLabelIds) > 0) {
                $payload['removeLabelIds'] = $removeLabelIds;
            }

            $response = $this->httpClient->request('POST', self::BASE . '/messages/batchModify', [
                'auth_bearer' => $token,
                'json'        => $payload,
            ]);

            $this->assertSuccess($account, $response, 'messages.batchModify');
        }
    }

    /**
     * Destroy these messages at Google, for good.
     *
     * `messages.batchDelete` is not `messages.trash`: there is no undo, the mail
     * does not appear in Bin, and Gmail's own interface warns before offering
     * it. plMail only reaches this from an explicit "delete forever", never
     * from the ordinary Delete — see MessagePurger.
     *
     * It needs the full https://mail.google.com/ scope. An account connected
     * before that scope was requested, or one where the user declined it, gets
     * a 403 with reason `insufficientPermissions`, which assertSuccess()
     * classifies as unrecoverable — so it fails loudly into the log rather than
     * retrying forever, and the caller decides what to tell the user. Quietly
     * falling back to trash() would be worse than either: the message would
     * still be at Google while plMail had already destroyed its own copy and
     * told the user it was gone.
     *
     * @param list<string> $gmailMessageIds
     */
    public function batchDelete(Account $account, array $gmailMessageIds): void
    {
        if (count($gmailMessageIds) === 0) {
            return;
        }

        $token = $this->tokenManager->getValidAccessToken($account);

        // Chunked for the same reason batchModify is, and it matters more here:
        // emptying a large bin is exactly the operation that exceeds a thousand
        // ids, and a refused batchDelete leaves mail at Google that plMail has
        // already destroyed its own copy of.
        foreach (array_chunk($gmailMessageIds, self::IDS_PER_BATCH) as $chunk) {
            $response = $this->httpClient->request('POST', self::BASE . '/messages/batchDelete', [
                'auth_bearer' => $token,
                'json'        => ['ids' => $chunk],
            ]);

            $this->assertSuccess($account, $response, 'messages.batchDelete');
        }
    }

    // ── Failure handling ──────────────────────────────────────────────────────

    /**
     * Classify the response, then decode it.
     *
     * Every single-shot call goes through here rather than calling toArray()
     * directly. toArray() raises Symfony's own HTTP exception, whose message is
     * just `HTTP/2 403 returned for "…"` — the body, and with it Google's
     * reason, is thrown away. That is how a Gmail rate limit spent production
     * looking like a scope problem.
     *
     * @return array<string,mixed>
     */
    private function decode(Account $account, ResponseInterface $response, string $operation): array
    {
        $this->assertSuccess($account, $response, $operation);

        // throw=false so this stays the only place that decides what a failure
        // means. Left at true, a status assertSuccess() deliberately let past
        // would still raise the bare HTTP exception this exists to replace.
        return $response->toArray(false);
    }

    /**
     * Turn a non-2xx Gmail response into an exception Messenger can act on.
     *
     * The split is between quota rejections, which clear on their own, and
     * refusals that will not: retrying insufficientPermissions buries the log
     * line that explains the failure, and retrying dailyLimitExceeded spends
     * quota the account has already run out of.
     *
     * Everything else — 5xx, 404, an unrecognised reason — is left
     * unclassified, so the transport's default strategy applies exactly as it
     * did before. The status stays in the message text as well as on the
     * exception because it is the only part of a failure that always survives
     * into a log line.
     *
     * A quota rejection is also reported to the pacer before it is thrown,
     * which is what makes it known to every other job for this account and
     * not only to the one that met it. See GmailQuotaPacer::refused().
     */
    private function assertSuccess(Account $account, ResponseInterface $response, string $operation): void
    {
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return;
        }

        $failure = $this->describeFailure($response);
        $reason  = $failure['reason'];

        $message = sprintf(
            'Gmail %s failed with %d%s: %s',
            $operation,
            $status,
            '' !== $reason ? ' (' . $reason . ')' : '',
            '' !== $failure['message'] ? $failure['message'] : '(no message in body)',
        );

        // 429 is in here for completeness only — Gmail answers 403 for quota,
        // which is the entire reason the reason has to be read.
        if (429 === $status || (403 === $status && true === in_array($reason, self::TRANSIENT_REASONS, true))) {
            $retryAfter = $this->retryAfterSeconds($response);

            $this->pacer->refused($account, $failure['limitName'], $failure['limitValue'], $retryAfter);

            // The pacer's answer rather than the header's: it is the header
            // when there was one, and otherwise how long the account is being
            // left alone, which is when a retry is worth making.
            throw new GmailThrottledException(
                $message,
                $status,
                $reason,
                max(1, $this->pacer->waitSeconds($account)),
            );
        }

        if (403 === $status && true === in_array($reason, self::PERMANENT_REASONS, true)) {
            throw new GmailPermanentException($message, $status, $reason);
        }

        // A 400 is OUR mistake, and the same request will be refused the same
        // way for ever. Retrying one is not caution, it is three more copies of
        // an identical log line burying the one that says what is wrong — which
        // is precisely what "Number of ids cannot exceed 1000" did, at retry
        // #1, #2 and #3, while the fix was to send fewer ids.
        //
        // Narrow on purpose: 400 only, and not the whole 4xx range. A 401 is a
        // token that may refresh, a 404 can be a race with a delete, and a 429
        // is throttling — all handled above or genuinely worth another attempt.
        if (400 === $status) {
            throw new GmailPermanentException($message, $status, $reason);
        }

        throw new GmailApiException($message, $status, $reason);
    }

    /**
     * Pull Google's `reason` and human message out of an error body.
     *
     * Written to survive a body that is empty, truncated or an HTML error page
     * from a proxy in front of the API — none of which are hypothetical, and
     * all of which would otherwise turn a clean 403 into a JsonException that
     * says nothing about what went wrong.
     *
     * @return array{reason: string, message: string, limitName: string, limitValue: ?int}
     */
    private function describeFailure(ResponseInterface $response): array
    {
        try {
            $raw = $response->getContent(false);
        } catch (HttpException) {
            // The body never arrived — a truncated or reset stream. The status
            // is still worth reporting on its own.
            return ['reason' => '', 'message' => '', 'limitName' => '', 'limitValue' => null];
        }

        return $this->describeErrorBody($raw);
    }

    /**
     * The same reading of an error body, for the two places one turns up: a
     * response of its own, and one part of a batch response.
     *
     * ## The limit, when the refusal names it
     *
     * A quota rejection carries, beside the reason, an ErrorInfo detail whose
     * metadata says which limit was hit and what it is:
     *
     *     "details": [{"@type": "type.googleapis.com/google.rpc.ErrorInfo",
     *                  "reason": "RATE_LIMIT_EXCEEDED",
     *                  "metadata": {"quota_limit": "…PerMinutePerUser",
     *                               "quota_limit_value": "6000", …}}]
     *
     * That number is the only place this application can learn its own quota
     * from — see GmailQuotaPacer. A body without the detail still names the
     * limit in its sentence ("… and limit 'Units per minute per user' of
     * service …"), which is enough to know WHICH limit and not what it is.
     *
     * @return array{reason: string, message: string, limitName: string, limitValue: ?int}
     */
    private function describeErrorBody(string $raw): array
    {
        $decoded = json_decode($raw, true);
        $error   = true === is_array($decoded) ? ($decoded['error'] ?? null) : null;

        if (false === is_array($error)) {
            // Not a Google error envelope — an empty body, a truncated one, or
            // an HTML page from a proxy in front of the API. A short excerpt
            // beats discarding it: the proxy page at least names the proxy.
            return ['reason' => '', 'message' => trim(substr($raw, 0, 200)), 'limitName' => '', 'limitValue' => null];
        }

        $errors = $error['errors'] ?? null;
        $first  = true === is_array($errors) ? ($errors[0] ?? null) : null;
        $reason = true === is_array($first) ? ($first['reason'] ?? null) : null;

        // errors[].reason is the classic form; error.status ("RESOURCE_EXHAUSTED",
        // "PERMISSION_DENIED") is what newer Google endpoints send instead.
        $reason ??= $error['status'] ?? null;
        $detail   = $error['message'] ?? null;
        $message  = true === is_scalar($detail) ? (string) $detail : '';

        $limitName  = '';
        $limitValue = null;

        foreach (true === is_array($error['details'] ?? null) ? $error['details'] : [] as $entry) {
            $metadata = true === is_array($entry) ? ($entry['metadata'] ?? null) : null;

            if (false === is_array($metadata)) {
                continue;
            }

            if (true === is_scalar($metadata['quota_limit'] ?? null)) {
                $limitName = (string) $metadata['quota_limit'];
            }

            if (true === is_numeric($metadata['quota_limit_value'] ?? null)) {
                $limitValue = (int) $metadata['quota_limit_value'];
            }
        }

        if ('' === $limitName && 1 === preg_match("/limit '([^']+)'/", $message, $named)) {
            // "Units per minute per user" → "unitsperminuteperuser", so both
            // spellings answer the one question asked of them: per user or not.
            $limitName = str_replace(' ', '', $named[1]);
        }

        return [
            'reason'     => true === is_scalar($reason) ? (string) $reason : '',
            'message'    => $message,
            'limitName'  => $limitName,
            'limitValue' => $limitValue,
        ];
    }

    /**
     * Retry-After in seconds, when Gmail bothered to send one.
     *
     * It usually does not on a 403 quota rejection, which is why
     * GmailThrottledException carries its own fallback. The header also has an
     * HTTP-date form; that is ignored rather than parsed, because Google sends
     * the delta form and a misparsed date would produce a nonsense delay.
     */
    private function retryAfterSeconds(ResponseInterface $response): ?int
    {
        try {
            $header = $response->getHeaders(false)['retry-after'][0] ?? null;
        } catch (HttpException) {
            return null;
        }

        if (null === $header || false === ctype_digit(trim($header))) {
            return null;
        }

        return (int) trim($header);
    }
}
