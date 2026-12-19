<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Exception\GmailApiException;
use App\Domain\Exception\GmailPermanentException;
use App\Domain\Exception\GmailThrottledException;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Gmail\GmailQuotaPacer;
use App\Service\Mail\GmailApiClient;
use App\Service\OAuth\OAuthTokenManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * How a Gmail failure reaches Messenger.
 *
 * The bug behind these tests: SyncAccountMessage died repeatedly on
 * `HTTP/2 403 returned for ".../labels"` and nobody could tell what the 403
 * meant, because toArray() raises before the body — the only place Google says
 * "userRateLimitExceeded" — is ever read. Gmail answers 403 rather than 429 for
 * quota, so the status genuinely cannot distinguish a rate limit from a
 * permissions failure.
 *
 * GmailApiClient is final, so it is built for real against a MockHttpClient
 * rather than doubled, matching GmailApiSyncerBackfillTest.
 */
final class GmailApiClientFailureTest extends TestCase
{
    public function testARateLimited403IsRetryableAndNamesTheReason(): void
    {
        $client = $this->client(403, [
            'error' => [
                'code'    => 403,
                'errors'  => [['reason' => 'userRateLimitExceeded', 'message' => 'User Rate Limit Exceeded']],
                'message' => 'User Rate Limit Exceeded',
            ],
        ]);

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailThrottledException $e) {
            self::assertInstanceOf(RecoverableExceptionInterface::class, $e, 'Messenger must retry this');
            self::assertSame('userRateLimitExceeded', $e->getReason());
            self::assertStringContainsString('userRateLimitExceeded', $e->getMessage());
            self::assertStringContainsString('User Rate Limit Exceeded', $e->getMessage());
            self::assertStringContainsString('labels.list', $e->getMessage());
        }
    }

    public function testARateLimited403DoesNotRetryHarderThanTheTransportAllows(): void
    {
        // RecoverableExceptionInterface retries past max_retries by default,
        // which against something already rate-limiting us is the one outcome
        // worse than failing.
        $client = $this->client(403, $this->quotaBody('rateLimitExceeded'));

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailThrottledException $e) {
            self::assertFalse($e->forceRetry());
        }
    }

    public function testTheBackoffIgnoresTheTransportsOneSecondBaseDelay(): void
    {
        // The async transport backs off 1s/2s/4s. A Gmail quota clears in
        // minutes, so deferring to that strategy is three more rejections.
        $client = $this->client(403, $this->quotaBody('userRateLimitExceeded'));

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailThrottledException $e) {
            self::assertSame(60000, $e->getRetryDelay());
        }
    }

    public function testRetryAfterIsHonouredWhenGmailSendsOne(): void
    {
        $client = $this->client(
            403,
            $this->quotaBody('rateLimitExceeded'),
            ['retry-after' => '120'],
        );

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailThrottledException $e) {
            self::assertSame(120, $e->getRetryAfterSeconds());
            self::assertSame(120000, $e->getRetryDelay());
        }
    }

    public function testAnHttpDateRetryAfterFallsBackInsteadOfBeingMisparsed(): void
    {
        $client = $this->client(
            403,
            $this->quotaBody('rateLimitExceeded'),
            ['retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT'],
        );

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailThrottledException $e) {
            // The minute the account is left alone for when Google names no
            // time of its own — not the date read as a number.
            self::assertSame(60, $e->getRetryAfterSeconds());
            self::assertSame(60000, $e->getRetryDelay());
        }
    }

    public function testAPermissions403IsNotRetried(): void
    {
        $client = $this->client(403, [
            'error' => [
                'code'    => 403,
                'errors'  => [['reason' => 'insufficientPermissions', 'message' => 'Insufficient Permission']],
                'message' => 'Insufficient Permission',
            ],
        ]);

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailPermanentException $e) {
            self::assertInstanceOf(UnrecoverableExceptionInterface::class, $e, 'Messenger must not retry this');
            self::assertStringContainsString('insufficientPermissions', $e->getMessage());
        }
    }

    public function testTheDailyLimitIsNotRetriedEither(): void
    {
        // Nothing resets before midnight Pacific, so a retry loop only spends
        // quota the account no longer has.
        $client = $this->client(403, $this->quotaBody('dailyLimitExceeded'));

        $this->expectException(GmailPermanentException::class);

        $client->listLabels($this->account());
    }

    public function testA429IsRetryableWhateverTheBodySays(): void
    {
        $client = $this->client(429, []);

        $this->expectException(GmailThrottledException::class);

        $client->listLabels($this->account());
    }

    public function testAnEmptyBodyStillProducesAStatusRatherThanAParseError(): void
    {
        $client = $this->client(403, null, [], '');

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailApiException $e) {
            self::assertNotInstanceOf(RecoverableExceptionInterface::class, $e, 'unknown reason must not force a retry');
            self::assertNotInstanceOf(UnrecoverableExceptionInterface::class, $e, 'unknown reason must not be written off');
            self::assertSame(403, $e->getStatus());
            self::assertSame('', $e->getReason());
            self::assertStringContainsString('403', $e->getMessage());
        }
    }

    public function testAnHtmlErrorPageIsReportedInsteadOfCrashing(): void
    {
        // A proxy in front of the API answers HTML, not JSON. json_decode has
        // to be allowed to fail without turning the 403 into a JsonException.
        $client = $this->client(403, null, [], '<html><body>502 Bad Gateway (edge-proxy-7)</body></html>');

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailApiException $e) {
            self::assertStringContainsString('edge-proxy-7', $e->getMessage());
        }
    }

    public function testA404CarriesItsStatusAndKeepsItInTheMessage(): void
    {
        // GmailApiSyncer::syncIncremental() reads getStatus() to spot an
        // expired historyId; the text keeps the status too, because that is
        // what survives into a log line.
        $client = $this->client(404, [
            'error' => ['code' => 404, 'errors' => [['reason' => 'notFound']], 'message' => 'Requested entity was not found.'],
        ]);

        try {
            // Nothing is requested until the pages are walked.
            iterator_to_array($client->historyPages($this->account(), '12345'));
            self::fail('a 404 must not be swallowed');
        } catch (GmailApiException $e) {
            self::assertSame(404, $e->getStatus());
            self::assertStringContainsString('404', $e->getMessage());
        }
    }

    public function testASuccessfulListingIsUnchanged(): void
    {
        $client = $this->client(200, [
            'labels' => [
                ['id' => 'INBOX', 'name' => 'INBOX', 'type' => 'system'],
                ['id' => 'Label_7', 'name' => 'Work/Invoices', 'type' => 'user'],
            ],
        ]);

        self::assertSame(
            ['INBOX', 'Label_7'],
            array_column($client->listLabels($this->account()), 'id'),
        );
    }

    public function testDeletingAnAlreadyDeletedLabelIsNotAFailure(): void
    {
        // The caller's job is to make the label not exist. Requeueing a delete
        // that can never succeed just dead-letters it three attempts later.
        $client = $this->client(404, ['error' => ['code' => 404, 'message' => 'Not Found']]);

        $client->deleteLabel($this->account(), 'Label_7');

        $this->expectNotToPerformAssertions();
    }

    public function testAThrottledLabelDeleteIsRetryable(): void
    {
        // 204-with-no-body used to mean the response was never read at all, so
        // a rate-limited delete looked exactly like a successful one.
        $client = $this->client(403, $this->quotaBody('rateLimitExceeded'));

        $this->expectException(GmailThrottledException::class);

        $client->deleteLabel($this->account(), 'Label_7');
    }

    public function testASuccessfulLabelDeleteReadsNoBody(): void
    {
        $client = $this->client(204, null, [], '');

        $client->deleteLabel($this->account(), 'Label_7');

        $this->expectNotToPerformAssertions();
    }

    public function testAThrottledBatchModifyIsRetryable(): void
    {
        // The response was never read at all, so this call could not fail:
        // archiving a thread during a rate limit dropped the push silently.
        $client = $this->client(403, $this->quotaBody('userRateLimitExceeded'));

        try {
            $client->batchModify($this->account(), ['m1', 'm2'], ['Label_7'], ['INBOX']);
            self::fail('a rate-limited batchModify must not look successful');
        } catch (GmailThrottledException $e) {
            self::assertInstanceOf(RecoverableExceptionInterface::class, $e);
            self::assertStringContainsString('messages.batchModify', $e->getMessage());
        }
    }

    public function testAPermanentlyRefusedBatchModifyIsUnrecoverable(): void
    {
        $client = $this->client(403, [
            'error' => [
                'code'    => 403,
                'errors'  => [['reason' => 'insufficientPermissions']],
                'message' => 'Request had insufficient authentication scopes.',
            ],
        ]);

        try {
            $client->batchModify($this->account(), ['m1'], ['Label_7'], []);
            self::fail('a refused batchModify must not look successful');
        } catch (GmailPermanentException $e) {
            self::assertInstanceOf(UnrecoverableExceptionInterface::class, $e);
            self::assertSame('insufficientPermissions', $e->getReason());
        }
    }

    /**
     * More than a thousand ids goes out as more than one request.
     *
     * Gmail refuses a batchModify carrying over a thousand ids —
     * `400 invalidArgument: Number of ids cannot exceed 1000` — and nothing
     * capped it. Selecting a whole view and marking it read sent every id in
     * one call; the live report that found this had five thousand four hundred
     * of them. The call was refused, the rows were already changed locally, and
     * the next sync quietly put them all back.
     *
     * Asserted by counting REQUESTS rather than by inspecting a body: the fault
     * was one request where there should have been six, and that is the thing
     * to pin.
     */
    public function testABatchModifyOverAThousandIdsIsSplit(): void
    {
        $requests = [];

        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = json_decode((string) ($options['body'] ?? '{}'), true);

            return new MockResponse('', ['http_code' => 204]);
        });

        $tokenManager = $this->createStub(OAuthTokenManager::class);
        $tokenManager->method('getValidAccessToken')->willReturn('test-token');

        $client = new GmailApiClient($http, $tokenManager, new \App\Service\Gmail\GmailQuotaPacer(new \Symfony\Component\Clock\MockClock()));

        $ids = array_map(static fn (int $n): string => 'm' . $n, range(1, 2500));

        $client->batchModify($this->account(), $ids, [], ['UNREAD']);

        self::assertCount(3, $requests, '2,500 ids should go out as three requests');
        self::assertCount(1000, $requests[0]['ids']);
        self::assertCount(1000, $requests[1]['ids']);
        self::assertCount(500, $requests[2]['ids']);

        // Every id, exactly once: a chunking bug that dropped or duplicated
        // would still produce three requests.
        $sent = array_merge($requests[0]['ids'], $requests[1]['ids'], $requests[2]['ids']);

        self::assertSame($ids, $sent);

        // And the labels ride along on each one, or the later chunks would be
        // no-ops that looked like successes.
        self::assertSame(['UNREAD'], $requests[2]['removeLabelIds']);
    }

    /**
     * A 400 is not retried.
     *
     * It is our own malformed request, and it will be refused identically for
     * ever. "Number of ids cannot exceed 1000" went round the retry ladder
     * three times, filling the log with copies of the one line that said what
     * was wrong.
     */
    public function testABadRequestIsPermanent(): void
    {
        $client = $this->client(400, [
            'error' => [
                'code'    => 400,
                'message' => 'Number of ids cannot exceed 1000',
                'errors'  => [['reason' => 'invalidArgument']],
            ],
        ]);

        $this->expectException(GmailPermanentException::class);

        $client->batchModify($this->account(), ['m1'], [], ['UNREAD']);
    }

    public function testASuccessfulBatchModifyReadsNoBody(): void
    {
        // Gmail answers 204 with nothing in it; asserting the status must not
        // turn that into a parse error.
        $client = $this->client(204, null, [], '');

        $client->batchModify($this->account(), ['m1'], ['Label_7'], ['INBOX']);

        $this->expectNotToPerformAssertions();
    }

    public function testAnEmptyBatchModifyStillCostsNothing(): void
    {
        // No ids means no request, so the failing response is never reached.
        $client = $this->client(403, $this->quotaBody('rateLimitExceeded'));

        $client->batchModify($this->account(), [], ['Label_7'], []);

        $this->expectNotToPerformAssertions();
    }

    // ── What a refusal teaches (#90) ─────────────────────────────────────────

    /**
     * The limit is not configured anywhere: the refusal names it, and that is
     * where the pacer has it from.
     */
    public function testARefusalTellsThePacerTheLimitItWasRefusedUnder(): void
    {
        $pacer  = new GmailQuotaPacer(new MockClock());
        $client = $this->clientWith($pacer, new MockResponse(json_encode($this->perUserQuotaBody(6000), JSON_THROW_ON_ERROR), ['http_code' => 403]));

        self::assertSame(GmailQuotaPacer::HIGHEST_LIMIT, $pacer->limit());

        try {
            $client->listLabels($this->account());
            self::fail('a 403 must not be swallowed');
        } catch (GmailThrottledException) {
        }

        self::assertSame(6000, $pacer->limit());
        self::assertSame(60, $pacer->waitSeconds($this->account()));
    }

    /**
     * Google refusing some of a batch is the ordinary way an import meets its
     * quota. Those ids are handed back to be asked for again and the pacer is
     * told; nothing is thrown.
     */
    public function testARefusedPartOfABatchIsHandedBackAndReportedToThePacer(): void
    {
        $refusal = json_encode($this->perUserQuotaBody(6000), JSON_THROW_ON_ERROR);

        $body = implode("\r\n", [
            '--batch_x',
            'Content-Type: application/http',
            'Content-ID: <response-m1>',
            '',
            'HTTP/1.1 200 OK',
            'Content-Type: application/json',
            '',
            '{"id": "m1", "labelIds": ["INBOX"]}',
            '--batch_x',
            'Content-Type: application/http',
            'Content-ID: <response-m2>',
            '',
            'HTTP/1.1 403 Forbidden',
            'Content-Type: application/json',
            '',
            $refusal,
            '--batch_x--',
        ]);

        $pacer  = new GmailQuotaPacer(new MockClock());
        $client = $this->clientWith($pacer, new MockResponse($body, ['http_code' => 200]));

        $fetched = $client->getMessages($this->account(), ['m1', 'm2']);

        self::assertSame(['m1'], array_keys($fetched['payloads']));
        self::assertSame(['m2'], $fetched['retryable']);
        self::assertSame([], $fetched['gone']);
        self::assertSame(6000, $pacer->limit());
        self::assertGreaterThan(0, $pacer->waitSeconds($this->account()));
    }

    /**
     * Fifty messages in one request are a thousand units in one second, which
     * Google refuses on a project allowed 6,000 a minute. They go out ten to
     * a request, and when one request is refused the rest are not sent.
     */
    public function testABatchGoesOutAFewMessagesAtATimeAndStopsAtARefusal(): void
    {
        $requests = 0;
        $refusal  = json_encode($this->perUserQuotaBody(6000), JSON_THROW_ON_ERROR);

        $http = new MockHttpClient(function () use (&$requests, $refusal): MockResponse {
            ++$requests;

            return 2 === $requests
                ? new MockResponse($refusal, ['http_code' => 403])
                : new MockResponse("--batch_x\r\n--batch_x--", ['http_code' => 200]);
        });

        $tokenManager = $this->createStub(OAuthTokenManager::class);
        $tokenManager->method('getValidAccessToken')->willReturn('test-token');

        $ids     = array_map(static fn (int $n): string => 'm' . $n, range(1, 35));
        $fetched = new GmailApiClient($http, $tokenManager, new GmailQuotaPacer(new MockClock()))
            ->getMessages($this->account(), $ids);

        self::assertSame(2, $requests, 'the third and fourth requests are never made');
        self::assertSame($ids, $fetched['retryable'], 'every id is handed back: none fetched, none lost');
    }

    /** The whole request refused is the same answer as every part refused. */
    public function testAWhollyRefusedBatchIsHandedBackRatherThanThrown(): void
    {
        $pacer  = new GmailQuotaPacer(new MockClock());
        $client = $this->clientWith($pacer, new MockResponse(json_encode($this->quotaBody('rateLimitExceeded'), JSON_THROW_ON_ERROR), ['http_code' => 403]));

        $fetched = $client->getMessages($this->account(), ['m1', 'm2']);

        self::assertSame([], $fetched['payloads']);
        self::assertSame(['m1', 'm2'], $fetched['retryable']);
        self::assertGreaterThan(0, $pacer->waitSeconds($this->account()));
    }

    /**
     * What Gmail would not hand over comes back with the status it answered,
     * so a message deleted before it was fetched (404) can be told from a
     * request Gmail would not take (400).
     */
    public function testAnUnfetchableMessageComesBackWithItsStatus(): void
    {
        $part = static fn (string $id, string $status): string => implode("\r\n", [
            '--batch_x',
            'Content-Type: application/http',
            'Content-ID: <response-' . $id . '>',
            '',
            'HTTP/1.1 ' . $status,
            'Content-Type: application/json',
            '',
            '{"error": {"code": ' . (int) $status . '}}',
        ]);

        $body = implode("\r\n", [$part('m1', '404 Not Found'), $part('m2', '400 Bad Request'), '--batch_x--']);

        $fetched = $this->clientWith(new GmailQuotaPacer(new MockClock()), new MockResponse($body, ['http_code' => 200]))
            ->getMessages($this->account(), ['m1', 'm2']);

        self::assertSame(['m1' => 404], $fetched['gone']);
        self::assertSame(['m2' => 400], $fetched['doubtful']);
        self::assertSame([], $fetched['retryable']);
    }

    // ── A batch refused for the account's sake (#843) ────────────────────────

    /**
     * Google checks the token per part, so a token it has ended early comes
     * back as a 200 with a 401 in each. The stored expiry still looks fine,
     * so without replacing it every later try would send the same token.
     */
    #[TestWith([200])]
    #[TestWith([401])]
    public function testARefusedTokenIsReplacedAndTheMessagesAskedForAgain(int $outer): void
    {
        $sent = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent, $outer): MockResponse {
            $sent[] = implode(' ', $options['headers']);

            if (1 === count($sent)) {
                return 401 === $outer
                    ? new MockResponse('{"error": {"code": 401}}', ['http_code' => 401])
                    : $this->batch([['m1', '401 Unauthorized', '{"error": {"code": 401}}']]);
            }

            return $this->batch([['m1', '200 OK', '{"id": "m1"}']]);
        });

        $fetched = $this->clientOver($http, 'fresh-token')->getMessages($this->account(), ['m1']);

        self::assertSame(['m1'], array_keys($fetched['payloads']));
        self::assertSame([], $fetched['retryable']);
        self::assertCount(2, $sent);
        self::assertStringContainsString('Bearer test-token', $sent[0]);
        self::assertStringContainsString('Bearer fresh-token', $sent[1]);
    }

    public function testATokenRefusedAgainAfterBeingReplacedFailsTheBatch(): void
    {
        $requests = 0;
        $http     = new MockHttpClient(function () use (&$requests): MockResponse {
            ++$requests;

            return $this->batch([['m1', '401 Unauthorized', '{"error": {"code": 401}}']]);
        });

        try {
            $this->clientOver($http, 'fresh-token')->getMessages($this->account(), ['m1']);
            self::fail('a refused sign-in must not be swallowed');
        } catch (GmailApiException $e) {
            self::assertSame(401, $e->getStatus());
        }

        self::assertSame(2, $requests, 'the token is replaced once, not for ever');
    }

    /** What arrived beside the refusal is kept; throwing would fetch it again on every try. */
    public function testWhatArrivedBesideARefusalIsKept(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => $this->batch([
            ['m1', '200 OK', '{"id": "m1"}'],
            ['m2', '401 Unauthorized', '{"error": {"code": 401}}'],
        ]));

        $fetched = $this->clientOver($http, 'fresh-token')->getMessages($this->account(), ['m1', 'm2', 'm3', 'm4', 'm5', 'm6']);

        self::assertSame(['m1'], array_keys($fetched['payloads']));
        self::assertContains('m2', $fetched['retryable']);
        self::assertContains('m6', $fetched['retryable'], 'not asked for, and not lost');
        self::assertSame([], $fetched['gone']);
    }

    /** It answers the same way for ever, so it must not be put back every thirty seconds for ever. */
    public function testAPartRefusedForThePermissionFailsForGood(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => $this->batch([
            ['m1', '403 Forbidden', json_encode($this->quotaBody('insufficientPermissions'), JSON_THROW_ON_ERROR)],
        ]));

        $this->expectException(GmailPermanentException::class);

        $this->clientOver($http, 'fresh-token')->getMessages($this->account(), ['m1']);
    }

    /** The quota clears by itself; the account must not be failed on the same answer. */
    public function testAQuotaRefusalBesideARefusedTokenIsPutBack(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => $this->batch([
            ['m1', '401 Unauthorized', '{"error": {"code": 401}}'],
            ['m2', '403 Forbidden', json_encode($this->quotaBody('rateLimitExceeded'), JSON_THROW_ON_ERROR)],
        ]));

        $fetched = $this->clientOver($http, 'fresh-token')->getMessages($this->account(), ['m1', 'm2']);

        self::assertEqualsCanonicalizing(['m1', 'm2'], $fetched['retryable']);
    }

    // ── A batch that is hard to read (#843) ──────────────────────────────────

    #[TestWith(['{"id": "m1", "snippet": "a \ud83d b"}', "a \u{FFFD} b"])]
    #[TestWith(['{"id": "m1", "snippet": "a \udc4d b"}', "a \u{FFFD} b"])]
    #[TestWith(['{"id": "m1", "snippet": "\ud83d\udc4d \ud83d"}', "\u{1F44D} \u{FFFD}"])]
    #[TestWith(['{"id": "m1", "snippet": "\\\\ud83d \ud83d"}', "\\ud83d \u{FFFD}"])]
    #[TestWith(["{\"id\": \"m1\", \"snippet\": \"a \xC3 b\"}", "a \u{FFFD} b"])]
    public function testABrokenCharacterDoesNotCostTheMessage(string $json, string $snippet): void
    {
        $http    = new MockHttpClient($this->batch([['m1', '200 OK', $json]]));
        $fetched = $this->clientOver($http)->getMessages($this->account(), ['m1']);

        self::assertSame($snippet, $fetched['payloads']['m1']['snippet'] ?? null);
    }

    public function testAMessageThatCannotBeReadIsDoubtfulNotGone(): void
    {
        $http    = new MockHttpClient($this->batch([['m1', '200 OK', '{"id": "m1", "snip']]));
        $fetched = $this->clientOver($http)->getMessages($this->account(), ['m1']);

        self::assertSame([], $fetched['gone']);
        self::assertSame(['m1' => 200], $fetched['doubtful']);
    }

    public function testABoundaryWithPunctuationInItIsReadWhole(): void
    {
        $http    = new MockHttpClient($this->batch([['m1', '200 OK', '{"id": "m1"}'], ['m2', '200 OK', '{"id": "m2"}']], "batch_a=b'c.d:e"));
        $fetched = $this->clientOver($http)->getMessages($this->account(), ['m1', 'm2']);

        self::assertSame(['m1', 'm2'], array_keys($fetched['payloads']));
    }

    // ── Fixture ──────────────────────────────────────────────────────────────

    /** @param list<array{string, string, string}> $parts id, status line and body of each */
    private function batch(array $parts, string $boundary = 'batch_x'): MockResponse
    {
        $body = '';

        foreach ($parts as [$id, $status, $json]) {
            $body .= implode("\r\n", [
                '--' . $boundary,
                'Content-Type: application/http',
                'Content-ID: <response-' . $id . '>',
                '',
                'HTTP/1.1 ' . $status,
                'Content-Type: application/json',
                '',
                $json,
                '',
            ]);
        }

        return new MockResponse($body . '--' . $boundary . '--', ['http_code' => 200]);
    }

    private function clientOver(MockHttpClient $http, string $replacement = ''): GmailApiClient
    {
        $tokens = $this->createStub(OAuthTokenManager::class);
        $tokens->method('getValidAccessToken')->willReturn('test-token');
        $tokens->method('replaceRejectedToken')->willReturn($replacement);

        return new GmailApiClient($http, $tokens, new GmailQuotaPacer(new MockClock()));
    }

    private function clientWith(GmailQuotaPacer $pacer, MockResponse $response): GmailApiClient
    {
        $tokenManager = $this->createStub(OAuthTokenManager::class);
        $tokenManager->method('getValidAccessToken')->willReturn('test-token');

        return new GmailApiClient(new MockHttpClient($response), $tokenManager, $pacer);
    }

    /**
     * A per-user quota refusal as Google sends it, with the ErrorInfo detail
     * that names the limit and its value.
     *
     * @return array<string,mixed>
     */
    private function perUserQuotaBody(int $limit): array
    {
        return [
            'error' => [
                'code'    => 403,
                'errors'  => [['reason' => 'rateLimitExceeded', 'message' => 'Quota exceeded']],
                'message' => "Quota exceeded for quota metric 'Total Query Cost' and limit 'Units per minute per user' of service 'gmail.googleapis.com'.",
                'status'  => 'RESOURCE_EXHAUSTED',
                'details' => [[
                    '@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason'   => 'RATE_LIMIT_EXCEEDED',
                    'domain'   => 'googleapis.com',
                    'metadata' => [
                        'quota_limit'       => 'defaultPerMinutePerUser',
                        'quota_limit_value' => (string) $limit,
                        'quota_metric'      => 'gmail.googleapis.com/default',
                        'service'           => 'gmail.googleapis.com',
                    ],
                ]],
            ],
        ];
    }

    /**
     * @param array<string,mixed>|null $json     decoded body, or null to send $raw verbatim
     * @param array<string,string>     $headers
     */
    private function client(int $status, ?array $json, array $headers = [], string $raw = ''): GmailApiClient
    {
        $body = null !== $json ? json_encode($json, JSON_THROW_ON_ERROR) : $raw;

        $http = new MockHttpClient(new MockResponse($body, [
            'http_code' => $status,
            'response_headers' => array_merge(['content-type' => 'application/json'], $headers),
        ]));

        $tokenManager = $this->createStub(OAuthTokenManager::class);
        $tokenManager->method('getValidAccessToken')->willReturn('test-token');

        return new GmailApiClient($http, $tokenManager, new \App\Service\Gmail\GmailQuotaPacer(new \Symfony\Component\Clock\MockClock()));
    }

    /**
     * @return array<string,mixed>
     */
    private function quotaBody(string $reason): array
    {
        return [
            'error' => [
                'code'    => 403,
                'errors'  => [['reason' => $reason, 'message' => 'Quota exceeded']],
                'message' => 'Quota exceeded',
            ],
        ];
    }

    private function account(): Account
    {
        $account = new Account();
        $account->usr = new User();

        return $account;
    }
}
