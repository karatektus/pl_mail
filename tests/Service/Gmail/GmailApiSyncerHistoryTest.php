<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Exception\GmailApiException;
use App\Domain\Exception\GmailPermanentException;
use App\Domain\Exception\GmailThrottledException;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SyncGmailMessageBatchMessage;
use App\Repository\Mail\GmailSkippedMessage\GmailSkippedMessageRepository;
use App\Repository\Mail\Message\MessageImapRepository;
use App\Repository\Mail\Message\MessageProviderIdRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Gmail\GmailApiSyncer;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\MessageEraser;
use App\Service\OAuth\OAuthTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * When an incremental sync gives up on its cursor and re-lists the mailbox.
 *
 * The bug behind these tests: the decision was
 * str_contains($e->getMessage(), '404'). Gmail's error bodies are prose — a
 * quota message quoting a limit, a proxy's error page, a label id — so any
 * failure whose wording happened to contain those three digits threw away a
 * working historyId and re-listed the entire mailbox, on an account that was
 * only being rate-limited and would have been fine a minute later.
 *
 * GmailApiClient is final, so it is built for real against a MockHttpClient
 * rather than doubled, matching GmailApiSyncerBackfillTest.
 */
final class GmailApiSyncerHistoryTest extends TestCase
{
    /** @var list<string> requested URLs, so a re-sync is provable */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->requests = [];
    }

    public function testAnExpiredHistoryIdRestartsFromScratch(): void
    {
        // 404 is what Gmail answers once startHistoryId falls off the back of
        // the history it keeps. The cursor is unrecoverable, so re-listing is
        // the only way back.
        $account = $this->account();

        $this->syncer($this->response(404, [
            'error' => ['code' => 404, 'errors' => [['reason' => 'notFound']], 'message' => 'Requested entity was not found.'],
        ]))->syncIncremental($account);

        self::assertTrue($this->profileWasFetched(), 'an expired cursor must trigger a full re-sync');
        self::assertSame('999', $account->gmailHistoryId, 'the fresh cursor replaces the dead one');

        // AND THE MAILBOX IS ACTUALLY RE-LISTED.
        //
        // This is the assertion the test's own name promised and did not make.
        // Fetching a fresh historyId proves only that /profile was called; the
        // listing that should follow opens with
        // `if (false === needsBackfill())`, and needsBackfill() is
        // `0 !== backfillTarget`. Every account that has finished its first
        // sync carries a target of 0 for ever — settleBackfill() writes it once
        // and nothing unsets it — so on every steady-state account the recovery
        // ended at the /profile call.
        //
        // Everything that happened between the dead cursor and the new one was
        // therefore never enumerated by anything. A Gmail account has no folder
        // to re-list and no periodic sweep, so that mail was missing or stale
        // in plMail permanently, on an app reporting full health.
        //
        // Asserted on the LISTING rather than on needsBackfill() afterwards:
        // the backfill runs and then settles the target back to 0, so the end
        // state looks identical either way. What differs is whether a listing
        // request was made at all.
        self::assertTrue($this->mailboxWasListed(), 'the gap window was never re-listed, so it is lost');
    }

    public function testAGoneHistoryIdRestartsToo(): void
    {
        $account = $this->account();

        $this->syncer($this->response(410, [
            'error' => ['code' => 410, 'message' => 'Gone'],
        ]))->syncIncremental($account);

        self::assertTrue($this->profileWasFetched());
    }

    public function testAQuotaRejectionThatMentions404KeepsTheCursor(): void
    {
        // The regression this file exists for. The wording is Gmail's own
        // phrasing for a quota rejection, and it names a status in prose;
        // matching on the text answers a rate limit by re-listing the mailbox
        // and losing a cursor that was still perfectly good.
        $account = $this->account();

        $syncer = $this->syncer($this->response(403, [
            'error' => [
                'code'    => 403,
                'errors'  => [['reason' => 'userRateLimitExceeded']],
                'message' => 'User Rate Limit Exceeded. Retry after checking https://developers.google.com/gmail/api/guides/handle-errors#code-404',
            ],
        ]));

        try {
            $syncer->syncIncremental($account);
            self::fail('a rate limit must not be mistaken for an expired cursor');
        } catch (GmailThrottledException $e) {
            self::assertSame(403, $e->getStatus());
        }

        self::assertFalse($this->profileWasFetched(), 'a rate limit must not re-list the mailbox');
        self::assertSame('12345', $account->gmailHistoryId, 'the cursor must survive');
    }

    public function testAPermissionsFailureKeepsTheCursorEvenSpelledWith404(): void
    {
        $account = $this->account();

        $syncer = $this->syncer($this->response(403, [
            'error' => [
                'code'    => 403,
                'errors'  => [['reason' => 'insufficientPermissions']],
                'message' => 'Request had insufficient authentication scopes (404 scopes granted).',
            ],
        ]));

        $this->expectException(GmailPermanentException::class);

        try {
            $syncer->syncIncremental($account);
        } finally {
            self::assertFalse($this->profileWasFetched());
            self::assertSame('12345', $account->gmailHistoryId);
        }
    }

    public function testAServerErrorPropagatesInsteadOfReListing(): void
    {
        // A 500 is transient; re-listing the whole mailbox is the most
        // expensive possible reaction to it.
        $account = $this->account();

        $syncer = $this->syncer($this->response(500, ['error' => ['code' => 500, 'message' => 'Backend Error']]));

        $this->expectException(GmailApiException::class);

        try {
            $syncer->syncIncremental($account);
        } finally {
            self::assertFalse($this->profileWasFetched());
        }
    }

    public function testAReadableHistoryAdvancesTheCursorWithoutReListing(): void
    {
        $account = $this->account();

        $this->syncer($this->response(200, ['history' => [], 'historyId' => '67890']))
            ->syncIncremental($account);

        self::assertFalse($this->profileWasFetched());
        self::assertSame('67890', $account->gmailHistoryId);
    }

    // ── what counts as a change push should have announced ──────────────────

    /**
     * The false alarm behind "instant delivery is registered but not
     * arriving". The watch asks Gmail about the inbox alone, and this feed
     * carries the whole mailbox: the copy of a sent message, a thread
     * archived, mail a filter kept out of the inbox. None of it is ever pushed,
     * so none of it may be recorded as a change push missed.
     */
    public function testOnlyInboxChangesCountAsEvidenceAgainstPush(): void
    {
        $account = $this->account();

        $this->syncer($this->response(200, [
            'history' => [
                ['messagesAdded' => [['message' => ['id' => 'sent-1', 'labelIds' => ['SENT']]]]],
                ['labelsRemoved' => [['message' => ['id' => 'archived-1', 'labelIds' => ['IMPORTANT']], 'labelIds' => ['INBOX']]]],
            ],
            'historyId' => '67890',
        ]))->syncIncremental($account);

        self::assertNull($account->gmailHistoryAdvancedAt, 'a sent copy and an archived thread are never pushed');

        $this->syncer($this->response(200, [
            'history'   => [['messagesAdded' => [['message' => ['id' => 'new-1', 'labelIds' => ['UNREAD', 'INBOX']]]]]],
            'historyId' => '67891',
        ]))->syncIncremental($account);

        self::assertNotNull($account->gmailHistoryAdvancedAt, 'new inbox mail is what push announces');
    }

    // ── deletions, which the feed used to be filtered out of ─────────────────

    /**
     * The gap: history.list was asked for `messageAdded` and nothing else, and
     * a feed filtered down to additions cannot report a deletion. Unlike IMAP
     * there is no folder to list and compare against, so the history feed is
     * the only account of what happened — and mail deleted in the Gmail web
     * interface stayed in plMail permanently.
     *
     * `messagesDeleted` means permanently gone rather than trashed: Gmail
     * models trashing as a TRASH label going on, so the only thing producing
     * this record is the mail actually ceasing to exist.
     */
    public function testAMessageDeletedInGmailIsErasedHere(): void
    {
        $account = $this->account();
        $row     = new Message();

        $erased = [];

        $this->syncer(
            $this->response(200, [
                'history'   => [['messagesDeleted' => [['message' => ['id' => 'gone-1']]]]],
                'historyId' => '67890',
            ]),
            rows: [$row],
            erased: $erased,
        )->syncIncremental($account);

        self::assertSame([$row], $erased, 'the row for a message Gmail destroyed goes with it');
        self::assertSame('67890', $account->gmailHistoryId);
    }

    /**
     * Gmail destroying its own copy says nothing about the copy on a Gmailify
     * sibling's IMAP server, which the merged row is. Erased, the mail was
     * gone from plMail for good: IMAP sync never fetches a UID below the
     * highest it has (#203). The row loses its Gmail identity and stays.
     */
    public function testASiblingsImapCopyIsDetachedNotErased(): void
    {
        $carrier = $this->account();
        $sibling = new Account();

        $imapCopy                      = new Message();
        $imapCopy->account             = $sibling;
        $imapCopy->addLocation(new \App\Entity\Mail\Mailbox(), null);
        $imapCopy->gmailId             = 'gone-1';
        $imapCopy->gmailCarrierAccount = $carrier;
        $imapCopy->gmailLabelIds       = ['INBOX'];

        // Built from the Gmail copy, with no IMAP folder: Gmail is its only
        // source, and it goes with Gmail's copy as before.
        $gmailOnly                      = new Message();
        $gmailOnly->account             = $sibling;
        $gmailOnly->gmailId             = 'gone-2';
        $gmailOnly->providerThreadKey   = 'gmail-thread';
        $gmailOnly->gmailCarrierAccount = $carrier;

        $erased = [];

        $this->syncer(
            $this->response(200, [
                'history'   => [['messagesDeleted' => [
                    ['message' => ['id' => 'gone-1']],
                    ['message' => ['id' => 'gone-2']],
                ]]],
                'historyId' => '67890',
            ]),
            rows: [$imapCopy, $gmailOnly],
            erased: $erased,
        )->syncIncremental($carrier);

        self::assertSame([$gmailOnly], $erased, 'only the row Gmail is the source of is erased');
        self::assertNull($imapCopy->gmailId);
        self::assertNull($imapCopy->gmailCarrierAccount);
        self::assertNull($imapCopy->gmailLabelIds);
    }

    /** @return iterable<string, array{string, string}> what each protocol's own copy is known by */
    public static function ownCopiesWithoutAFolder(): iterable
    {
        yield 'JMAP'    => ['jmapId', 'jmap-1'];
        yield 'Outlook' => ['graphId', 'graph-1'];
        yield 'POP3'    => ['messageId', 'pop3@example.test'];
    }

    /**
     * Only an IMAP folder made a row the account's own, so deleting the mail in
     * Gmail took the only copy a POP3, JMAP or Outlook account had in plMail.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ownCopiesWithoutAFolder')]
    public function testACopyFetchedWithoutImapIsDetachedNotErased(string $property, string $value): void
    {
        $carrier = $this->account();

        $copy                      = new Message();
        $copy->account             = new Account();
        $copy->gmailId             = 'gone-1';
        $copy->gmailCarrierAccount = $carrier;
        $copy->{$property}         = $value;
        // JMAP and Graph file into conversations of their own; POP3 has none.
        $copy->providerThreadKey   = 'messageId' === $property ? null : 'their-thread';

        $erased = [];

        $this->syncer(
            $this->response(200, [
                'history'   => [['messagesDeleted' => [['message' => ['id' => 'gone-1']]]]],
                'historyId' => '67890',
            ]),
            rows: [$copy],
            erased: $erased,
        )->syncIncremental($carrier);

        self::assertSame([], $erased);
        self::assertNull($copy->gmailCarrierAccount);
    }

    /**
     * The history feed is per account and plMail files a message against
     * whichever of the owner's accounts it was addressed to, so an id with no
     * row here is ordinary rather than a fault.
     */
    public function testADeletionForAMessageWeDoNotHoldIsIgnored(): void
    {
        $erased = [];

        $this->syncer(
            $this->response(200, [
                'history'   => [['messagesDeleted' => [['message' => ['id' => 'gone-1']]]]],
                'historyId' => '67890',
            ]),
            rows: [],
            erased: $erased,
        )->syncIncremental($this->account());

        self::assertSame([], $erased);
    }

    /**
     * A message added and then deleted inside one history window is not
     * fetched. Gmail replays the window in order and both entries are in it;
     * asking for a message Google has already destroyed is a round trip that
     * can only end in a 404.
     */
    public function testAMessageAddedAndDeletedInOneWindowIsNeverFetched(): void
    {
        $dispatched = [];

        $this->syncer(
            $this->response(200, [
                'history' => [
                    ['messagesAdded'   => [['message' => ['id' => 'short-lived']]]],
                    ['messagesDeleted' => [['message' => ['id' => 'short-lived']]]],
                ],
                'historyId' => '67890',
            ]),
            rows: [],
            erased: $ignored,
            dispatched: $dispatched,
        )->syncIncremental($this->account());

        self::assertSame([], $dispatched, 'nothing is queued for a message that no longer exists');
    }

    /**
     * A deletion of some older message must not cost the window a new one.
     * array_search() answered false for an id that was never added, and
     * unset($refs[false]) removed the first addition instead.
     */
    public function testAnUnrelatedDeletionDoesNotDropANewMessage(): void
    {
        $dispatched = [];

        $this->syncer(
            $this->response(200, [
                'history' => [
                    ['messagesAdded'   => [['message' => ['id' => 'brand-new']]]],
                    ['messagesDeleted' => [['message' => ['id' => 'old-one']]]],
                ],
                'historyId' => '67890',
            ]),
            rows: [],
            erased: $ignored,
            dispatched: $dispatched,
        )->syncIncremental($this->account());

        self::assertSame(['brand-new'], $dispatched);
    }

    // ── label changes, which are how Gmail says a message moved ──────────────

    /**
     * Gmail has no folders to compare, so a label going on or coming off is the
     * whole of what a move is — and archiving is the removal of INBOX and
     * nothing else. Asking the feed only about additions could never see it.
     *
     * The id is queued for a re-read rather than the change being applied from
     * the record: what plMail needs is the set the message now has, which the
     * batch handler applies authoritatively in one place.
     */
    public function testALabelChangeQueuesTheMessageForAReRead(): void
    {
        $dispatched = [];

        $this->syncer(
            $this->response(200, [
                'history' => [[
                    'labelsRemoved' => [[
                        'message'  => ['id' => 'already-here'],
                        'labelIds' => ['INBOX'],
                    ]],
                ]],
                'historyId' => '67890',
            ]),
            synced: ['already-here'],
            dispatched: $dispatched,
        )->syncIncremental($this->account());

        self::assertSame(['already-here'], $dispatched);
    }

    /**
     * And it has to bypass the new-message filter to get there. A relabelled
     * message is stored *by definition* — that is what makes it relabellable —
     * so the filter that keeps plMail from re-fetching mail it already holds
     * would otherwise drop exactly the ids that need re-reading.
     */
    public function testARelabelledMessageIsFetchedEvenThoughItIsAlreadyStored(): void
    {
        $dispatched = [];

        $this->syncer(
            $this->response(200, [
                'history' => [
                    ['messagesAdded'  => [['message' => ['id' => 'already-here']]]],
                    ['labelsAdded'    => [['message' => ['id' => 'already-here']]]],
                ],
                'historyId' => '67890',
            ]),
            synced: ['already-here'],
            dispatched: $dispatched,
        )->syncIncremental($this->account());

        self::assertSame(['already-here'], $dispatched, 'queued once, by the label change rather than the addition');
    }

    /**
     * A message deleted in the same window is not re-read for its labels
     * either. It has no labels any more.
     */
    public function testARelabelledMessageThatIsAlsoDeletedIsNotFetched(): void
    {
        $dispatched = [];

        $this->syncer(
            $this->response(200, [
                'history' => [
                    ['labelsAdded'     => [['message' => ['id' => 'doomed']]]],
                    ['messagesDeleted' => [['message' => ['id' => 'doomed']]]],
                ],
                'historyId' => '67890',
            ]),
            synced: ['doomed'],
            dispatched: $dispatched,
        )->syncIncremental($this->account());

        self::assertSame([], $dispatched);
    }

    // ── a window of many pages (#1185) ───────────────────────────────────────

    /**
     * The whole window used to be read into memory before any of it was
     * applied. After a mass action in Gmail it held hundreds of thousands of
     * records, the sync child was killed for its memory, and the cursor never
     * moved: every run hit the same wall and the account received no mail
     * again. Each page is now applied and its cursor stored before the next
     * one is asked for.
     */
    public function testEachPageIsAppliedAndItsCursorStoredBeforeTheNext(): void
    {
        $account    = $this->account();
        $dispatched = [];
        $cursors    = [];

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('flush')->willReturnCallback(
            static function () use ($account, &$cursors): void {
                $cursors[] = $account->gmailHistoryId;
            },
        );

        $this->syncer(
            [
                $this->response(200, [
                    'history'       => [
                        ['id' => '20001', 'messagesAdded' => [['message' => ['id' => 'new-1']]]],
                        ['id' => '20002', 'labelsAdded' => [['message' => ['id' => 'moved-1']]]],
                    ],
                    'historyId'     => '99999',
                    'nextPageToken' => 'p2',
                ]),
                $this->response(200, [
                    'history'   => [['id' => '20003', 'messagesAdded' => [['message' => ['id' => 'new-2']]]]],
                    'historyId' => '99999',
                ]),
            ],
            dispatched: $dispatched,
            em: $em,
        )->syncIncremental($account);

        self::assertSame(['new-1', 'moved-1', 'new-2'], $dispatched);
        self::assertSame(
            ['20002', '99999'],
            $cursors,
            'a page that is not the last is stored at its last record, never at the mailbox\'s current historyId',
        );
        self::assertSame('99999', $account->gmailHistoryId);

        $historyRequests = array_values(array_filter($this->requests, static fn (string $url): bool => str_contains($url, '/history')));
        self::assertCount(2, $historyRequests);
        self::assertStringContainsString('maxResults=500', $historyRequests[0]);
        self::assertStringContainsString('pageToken=p2', $historyRequests[1]);
    }

    /**
     * An erase loads each message's conversation and the rest of its
     * messages, and the flush lets go of the removed rows only. Kept for the
     * whole run, a window of a hundred thousand deletions grew the process
     * again by another road. After a page that erased mail the manager is
     * emptied, and the account found again so the next page's cursor is
     * stored on a managed object rather than a detached one nothing writes.
     */
    public function testAPageThatErasedMailEmptiesTheManagerAndFindsTheAccountAgain(): void
    {
        $account  = $this->account();
        $reloaded = $this->account();
        $erased   = [];
        $clears   = 0;

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('clear')->willReturnCallback(
            static function () use (&$clears): void {
                ++$clears;
            },
        );

        $accounts = $this->createStub(\App\Repository\Mail\Account\AccountRepository::class);
        $accounts->method('find')->willReturn($reloaded);

        $dispatched = [];

        $this->syncer(
            [
                $this->response(200, [
                    'history'       => [['id' => '20001', 'messagesDeleted' => [['message' => ['id' => 'gone-1']]]]],
                    'historyId'     => '99999',
                    'nextPageToken' => 'p2',
                ]),
                $this->response(200, [
                    'history'   => [['id' => '20002', 'messagesAdded' => [['message' => ['id' => 'new-1']]]]],
                    'historyId' => '99999',
                ]),
            ],
            rows: [new Message()],
            erased: $erased,
            dispatched: $dispatched,
            em: $em,
            accounts: $accounts,
        )->syncIncremental($account);

        self::assertSame(1, $clears, 'emptied after the page that erased, not after the one that only added');
        self::assertSame('20001', $account->gmailHistoryId, 'the first page\'s cursor was flushed before the clear');
        self::assertSame('99999', $reloaded->gmailHistoryId, 'the last cursor goes on the account found again');
        self::assertSame(['new-1'], $dispatched);
    }

    /**
     * An account deleted while its sync ran is not found again, and there is
     * nothing to store the rest of the window on.
     */
    public function testAnAccountRemovedMidWindowEndsTheSync(): void
    {
        $dispatched = [];

        $this->syncer(
            [
                $this->response(200, [
                    'history'       => [['id' => '20001', 'messagesDeleted' => [['message' => ['id' => 'gone-1']]]]],
                    'historyId'     => '99999',
                    'nextPageToken' => 'p2',
                ]),
                $this->response(200, [
                    'history'   => [['id' => '20002', 'messagesAdded' => [['message' => ['id' => 'new-1']]]]],
                    'historyId' => '99999',
                ]),
            ],
            rows: [new Message()],
            erased: $ignored,
            dispatched: $dispatched,
        )->syncIncremental($this->account());

        self::assertSame([], $dispatched);
        self::assertCount(1, array_filter($this->requests, static fn (string $url): bool => str_contains($url, '/history')));
    }

    /**
     * A run that dies part way through a long window resumes after the last
     * page it finished, not at the start of the window it could never get to
     * the end of.
     */
    public function testAFailureOnALaterPageKeepsTheProgressOfTheEarlierOnes(): void
    {
        $account    = $this->account();
        $dispatched = [];

        $syncer = $this->syncer(
            [
                $this->response(200, [
                    'history'       => [['id' => '20001', 'messagesAdded' => [['message' => ['id' => 'new-1']]]]],
                    'historyId'     => '99999',
                    'nextPageToken' => 'p2',
                ]),
                $this->response(500, ['error' => ['code' => 500, 'message' => 'Backend Error']]),
            ],
            dispatched: $dispatched,
        );

        try {
            $syncer->syncIncremental($account);
            self::fail('a server error on the second page must propagate');
        } catch (GmailApiException $e) {
            self::assertSame(500, $e->getStatus());
        }

        self::assertSame(['new-1'], $dispatched);
        self::assertSame('20001', $account->gmailHistoryId, 'the next run starts after the first page');
        self::assertFalse($this->profileWasFetched(), 'a transient failure is not an expired cursor');
    }

    /**
     * Push evidence is collected over the whole window, so an inbox change on
     * an early page still counts when the last page has none.
     */
    public function testAnInboxChangeOnAnEarlierPageStillCountsAsPushEvidence(): void
    {
        $account = $this->account();

        $this->syncer([
            $this->response(200, [
                'history'       => [['id' => '20001', 'messagesAdded' => [['message' => ['id' => 'new-1', 'labelIds' => ['INBOX']]]]]],
                'historyId'     => '99999',
                'nextPageToken' => 'p2',
            ]),
            $this->response(200, [
                'history'   => [['id' => '20002', 'messagesAdded' => [['message' => ['id' => 'sent-1', 'labelIds' => ['SENT']]]]]],
                'historyId' => '99999',
            ]),
        ])->syncIncremental($account);

        self::assertNotNull($account->gmailHistoryAdvancedAt);
    }

    // ── Fixture ──────────────────────────────────────────────────────────────

    /** Whether the recovery went on to re-list the mailbox. */
    private function mailboxWasListed(): bool
    {
        foreach ($this->requests as $url) {
            if (true === str_contains($url, '/messages?') || true === str_contains($url, '/messages&')) {
                return true;
            }
        }

        return false;
    }

    private function profileWasFetched(): bool
    {
        foreach ($this->requests as $url) {
            if (true === str_contains($url, '/profile')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A syncer whose history.list answers $history and whose re-sync path — the
     * profile and the backlog listing — answers successfully, so the only thing
     * under test is which of the two the failure sends it down.
     */
    /**
     * @param MockResponse|list<MockResponse> $history
     * @param list<Message> $rows    what the repository holds for the ids the
     *                               feed names as deleted
     * @param list<string>  $synced  Gmail ids plMail already stores
     *
     * @param-out list<Message> $erased      whatever was erased
     * @param-out list<string>  $dispatched  the Gmail ids queued for fetching
     */
    private function syncer(
        MockResponse|array      $history,
        array                   $rows = [],
        array                   $synced = [],
        mixed                   &$erased = null,
        mixed                   &$dispatched = null,
        ?EntityManagerInterface $em = null,
        ?\App\Repository\Mail\Account\AccountRepository $accounts = null,
    ): GmailApiSyncer {
        $client = new MockHttpClient(function (string $method, string $url) use (&$history): ResponseInterface {
            $this->requests[] = $url;

            // One response for every request, or the pages in order with the
            // last one answering every request after it: a failure is retried
            // by the client and has to fail the same way each time.
            if (true === str_contains($url, '/history')) {
                if (false === is_array($history)) {
                    return $history;
                }

                return 1 < count($history) ? array_shift($history) : $history[0];
            }

            if (true === str_contains($url, '/profile')) {
                return new MockResponse(
                    json_encode(['emailAddress' => 'a@example.com', 'historyId' => '999'], JSON_THROW_ON_ERROR),
                    ['response_headers' => ['content-type' => 'application/json']],
                );
            }

            return new MockResponse(
                json_encode(['messages' => []], JSON_THROW_ON_ERROR),
                ['response_headers' => ['content-type' => 'application/json']],
            );
        });

        $tokenManager = $this->createStub(OAuthTokenManager::class);
        $tokenManager->method('getValidAccessToken')->willReturn('test-token');

        $messageRepository  = $this->createStub(MessageRepository::class);
        $messageProviderIds = $this->createStub(MessageProviderIdRepository::class);
        $messageProviderIds->method('findStoredGmailIdsForUser')->willReturnCallback(
            static fn (User $user, array $ids): array => array_values(array_intersect($synced, $ids)),
        );
        $messageProviderIds->method('findByGmailIdsForUser')->willReturn($rows);

        $erased     = [];
        $dispatched = [];

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(
            static function (object $envelope) use (&$dispatched): Envelope {
                if ($envelope instanceof SyncGmailMessageBatchMessage) {
                    foreach ($envelope->gmailIds as $gmailId) {
                        $dispatched[] = $gmailId;
                    }
                }

                return new Envelope($envelope);
            },
        );

        $eraser = $this->createStub(MessageEraser::class);
        $eraser->method('eraseAll')->willReturnCallback(
            static function (iterable $messages) use (&$erased): int {
                foreach ($messages as $message) {
                    $erased[] = $message;
                }

                return count($erased);
            },
        );

        return new GmailApiSyncer(
            new GmailApiClient($client, $tokenManager, new \App\Service\Gmail\GmailQuotaPacer(new \Symfony\Component\Clock\MockClock())),
            $messageRepository,
            $messageProviderIds,
            $em ?? $this->createStub(EntityManagerInterface::class),
            $bus,
            new NullLogger(),
            $eraser,
            new \App\Service\Mail\SyncOrigin(),
            $this->createStub(GmailSkippedMessageRepository::class),
            new \App\Service\Gmail\GmailifyLinks(
                $this->createStub(MessageImapRepository::class),
                new \App\Service\Gmail\GmailLabelPolicy(),
                new \App\Service\Label\ThreadLabelSynchronizer($this->createStub(EntityManagerInterface::class)),
                new \App\Jmap\State\StateManager(
                    $this->createStub(EntityManagerInterface::class),
                    new \App\Repository\Jmap\ChangeLog\ChangeLogRepository($this->createStub(\Doctrine\Persistence\ManagerRegistry::class)),
                ),
                $this->createStub(EntityManagerInterface::class),
            ),
            $accounts ?? $this->createStub(\App\Repository\Mail\Account\AccountRepository::class),
        );
    }

    /**
     * @param array<string,mixed> $json
     */
    private function response(int $status, array $json): MockResponse
    {
        return new MockResponse(json_encode($json, JSON_THROW_ON_ERROR), [
            'http_code'        => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /**
     * A SETTLED account, which is the only interesting kind here.
     *
     * backfillTarget is 0 on every account that has finished its first sync —
     * settleBackfill() writes it once and nothing unsets it — and that is
     * exactly the state in which the expired-cursor recovery used to do
     * nothing. A fixture without it would leave needsBackfill() true by
     * accident and the assertion above would pass on any code at all.
     */
    private function account(): Account
    {
        $account = new Account();
        $account->usr = new User();
        $account->gmailHistoryId = '12345';
        $account->backfillTarget = 0;

        return $account;
    }
}
