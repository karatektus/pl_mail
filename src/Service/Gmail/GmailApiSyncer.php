<?php

declare(strict_types=1);

namespace App\Service\Gmail;

use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\GmailSkippedMessage\GmailSkippedMessageRepository;
use App\Domain\Exception\GmailApiException;
use App\Entity\Mail\Account;
use App\Infrastructure\Messaging\Message\SyncGmailMessageBatchMessage;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\Message\MessageProviderIdRepository;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\MessageEraser;
use App\Service\Mail\SyncOrigin;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Plans Gmail sync work and fans it out to SyncGmailMessageBatchMessage jobs.
 *
 * Label-based architecture: the planner operates on the Account directly —
 * Gmail accounts have no Mailbox rows anymore. Each batch handler resolves
 * a message's labelIds to Label entities via GmailLabelResolver and filters
 * out messages not addressed to the owning account via GmailAddressFilter.
 */
final class GmailApiSyncer
{
    /** The transport a mailbox's history is fetched on. See messenger.yaml. */
    public const string IMPORT_QUEUE = 'ingest_backlog';

    /** Message-list page size (API max is 500). */
    private const int PAGE_SIZE = 500;

    /**
     * Gmail message IDs per fan-out batch: one job's worth. The client sends
     * them a few to a request — see GmailApiClient::getMessages() — so this
     * is how much a worker takes on at a time.
     */
    private const int BATCH_SIZE = 50;

    /** How many of the Inbox's newest messages an import asks for by name, first. */
    private const int INBOX_SLICE = 200;

    /** Seconds before an unfinished backfill lists again. */
    private const int BACKFILL_COOLDOWN = 3600;

    /**
     * Seconds before it lists again when everything Gmail counts is already
     * accounted for. The hour is for batches still draining; once the
     * mailbox is all in, what is left is one listing to confirm it, and an
     * hour of "Importing · 100%" in front of it says something that is not
     * true.
     */
    private const int CONFIRM_COOLDOWN = 600;

    /** Hourly listings before an unfinished backfill stops retrying. */
    private const int BACKFILL_MAX_ATTEMPTS = 24;

    public function __construct(
        private readonly GmailApiClient         $apiClient,
        private readonly MessageRepository      $messageRepository,
        private readonly MessageProviderIdRepository $messageProviderIdRepository,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface    $bus,
        private readonly LoggerInterface        $logger,
        private readonly MessageEraser          $eraser,
        private readonly SyncOrigin             $origin,
        private readonly GmailSkippedMessageRepository $skipped,
        private readonly GmailifyLinks          $links,
        private readonly AccountRepository      $accounts,
    ) {}

    /**
     * Snapshot the historyId up front, then walk the backlog.
     *
     * The historyId is stored before any message is fetched, on purpose: it
     * marks where incremental sync should pick up, and anything Gmail adds
     * from here on must be seen by syncIncremental() rather than depend on
     * this run finishing. What it deliberately does NOT mean is "the backlog
     * is in" — that is backfill()'s own state, so an initial sync cut short
     * by a worker restart, a rate limit or a deploy resumes on the next run
     * instead of being written off as complete.
     */
    public function initialSync(Account $account): void
    {
        $profile          = $this->apiClient->getProfile($account);
        $currentHistoryId = (string) ($profile['historyId'] ?? '');

        if ('' !== $currentHistoryId) {
            $account->gmailHistoryId = $currentHistoryId;
            $this->em->flush();
        }

        $this->backfill($account);
    }

    /**
     * Walk the whole mailbox until every message has been fetched.
     *
     * Still runs on every sync rather than only the first, because an initial
     * sync cut short by a restart, a rate limit or a deploy has to be able to
     * resume. A settled account — one whose target is 0 — pays one cheap check
     * rather than a listing, so this is only expensive while there is genuinely
     * something left to fetch.
     */
    public function backfill(Account $account): void
    {
        // The whole listing in one call, onto the queue live mail uses. That
        // is right for the caller that still has one — a history cursor that
        // expired, where the mailbox is already here and the listing is there
        // to find what the gap lost — and it is exactly what a first import
        // must not do. MailImporter walks backfillPage() instead.
        while (GmailBackfillStep::More === $this->backfillPage($account, false)) {
            continue;
        }
    }

    /**
     * Note where incremental sync starts and how big the mailbox is, and stop.
     *
     * The first thing done for a new account, in place of initialSync(): that
     * one goes on to list the whole mailbox before it returns, which for a
     * large account was twelve minutes of one job on the queue everything else
     * was waiting on (#42). The listing is MailImporter's now, a page at a
     * time on the import queue, and this only has to leave the account in a
     * state where new mail is seen and the import knows what it is aiming at.
     */
    public function beginImport(Account $account): void
    {
        $profile          = $this->apiClient->getProfile($account);
        $currentHistoryId = (string) ($profile['historyId'] ?? '');

        if ('' !== $currentHistoryId) {
            $account->gmailHistoryId = $currentHistoryId;
        }

        if (true === isset($profile['messagesTotal'])) {
            $account->importTotal = (int) $profile['messagesTotal'];
        }

        $this->em->flush();
    }

    /**
     * The newest of the Inbox, ahead of everything else.
     *
     * The listing proper is of the whole mailbox, newest first with every
     * label mixed — and in a mailbox where the newest five hundred messages
     * are promotions and the archive of a mailing list, that is what arrived
     * first. One extra request asks for the Inbox by name, and its messages
     * are on the queue before the first page of the rest.
     *
     * They turn up again in the listing that follows and are queued a second
     * time. That is left alone: by then they are stored, and a batch of
     * stored ids is one lookup and no fetch.
     */
    public function importInboxFirst(Account $account): void
    {
        $listed = $this->apiClient->listMessagesPage($account, [
            'maxResults' => self::INBOX_SLICE,
            'labelIds'   => 'INBOX',
        ]);

        $this->dispatchBatches($account, $this->newGmailIds($account, $listed['messages']), true, true);
    }

    /**
     * One page of the listing: fetch what it names that is not here yet, and
     * say whether there is another.
     *
     * The state between pages is on the account — the token for the next page
     * and how much the pages so far have found — so each page can be a job of
     * its own and a worker restart loses one page, not the listing.
     *
     * @param bool $toImportQueue false only for backfill() above
     */
    public function backfillPage(Account $account, bool $toImportQueue = true): GmailBackfillStep
    {
        if (false === $account->needsBackfill()) {
            return GmailBackfillStep::Finished;
        }

        $pageToken = $account->backfillPageToken;

        if (null === $pageToken) {
            // A new listing. Batches are dispatched asynchronously, so one
            // that ended minutes ago is probably still draining. Listing again
            // now would find the same ids missing and dispatch them a second
            // time; an hour is long enough for the queue to have made visible
            // progress.
            //
            // Visible progress, not the end of it: a large mailbox on a low
            // quota takes most of a day, and each hourly listing in that time
            // names everything still outstanding again. Those batches are
            // marked `onlyMissing`, so what an earlier one has brought in by
            // the time a later one is handled costs a lookup and no fetch.
            $ranAt = $account->backfillRanAt;

            if (
                null !== $ranAt
                && $ranAt > new \DateTimeImmutable(sprintf('-%d seconds', self::BACKFILL_COOLDOWN))
                && (
                    $ranAt > new \DateTimeImmutable(sprintf('-%d seconds', self::CONFIRM_COOLDOWN))
                    || false === $this->isAccountedFor($account)
                )
            ) {
                return GmailBackfillStep::Waiting;
            }

            $this->logger->info('GmailApiSyncer: planning backfill', [
                'accountId' => $account->id,
                'account'   => $account->email,
                'completed' => $account->backfillTarget ?? 'never',
            ]);

            $account->backfillRanAt   = new \DateTimeImmutable();
            $account->backfillPending = 0;
            $this->em->flush();
        }

        // No labelIds filter — all mail — and Spam and Trash asked for by
        // name. The comment here said "inbox, sent, spam, trash", and the
        // request never included the last two: messages.list leaves both out
        // unless includeSpamTrash is set. getProfile's messagesTotal, which
        // the progress line counts towards, includes them, so an import of a
        // mailbox with a full Trash could never reach its own total.
        $listed = $this->apiClient->listMessagesPage(
            $account,
            ['maxResults' => self::PAGE_SIZE, 'includeSpamTrash' => 'true'],
            $pageToken,
        );

        $pending = $this->newGmailIds($account, $listed['messages']);

        $this->dispatchBatches($account, $pending, $toImportQueue, true);

        $found = $account->backfillPending + count($pending);

        if (null !== $listed['nextPageToken']) {
            $account->backfillPageToken = $listed['nextPageToken'];
            $account->backfillPending   = $found;
            $this->em->flush();

            return GmailBackfillStep::More;
        }

        $account->backfillPageToken = null;
        $account->backfillPending   = 0;

        $this->settleBackfill($account, $found);

        return true === $account->needsBackfill() ? GmailBackfillStep::Waiting : GmailBackfillStep::Finished;
    }

    /**
     * Decide whether the backfill has reached the end of the mailbox, and
     * record it if so.
     *
     * The obvious signal — a listing that turns up nothing unfetched — is the
     * common one, but it is not guaranteed to arrive. Messages the handler
     * declines to store (attributable to no known account: chats, drafts with
     * no recipient, mail bearing neither the account nor a sibling in its
     * headers) are listed forever and stored never, so waiting only for zero
     * would re-list the mailbox every hour for the lifetime of the account.
     *
     * Hence the attempt ceiling: a day of hourly runs is far longer than a
     * queue needs to drain, so anything still outstanding is not going to
     * arrive by listing again. It gets logged rather than retried silently.
     */
    private function settleBackfill(Account $account, int $pending): void
    {
        $attempts = $account->backfillAttempts + 1;

        if ($pending > 0 && $attempts < self::BACKFILL_MAX_ATTEMPTS) {
            $account->backfillAttempts = $attempts;
            $this->em->flush();

            return;
        }

        if ($pending > 0) {
            $this->logger->warning('GmailApiSyncer: backfill giving up on outstanding messages', [
                'accountId'   => $account->id,
                'outstanding' => $pending,
                'attempts'    => $attempts,
            ]);
        }

        // 0 is "the whole mailbox", which is the only stopping point there is
        // now. Recording it is what lets every later run skip the listing.
        $account->backfillTarget = 0;
        $account->backfillAttempts = 0;
        $this->em->flush();

        $this->logger->info('GmailApiSyncer: backfill complete', [
            'accountId' => $account->id,
        ]);
    }

    /**
     * Read history since the stored historyId, dispatch batches for newly-added
     * messages, and advance the stored historyId.
     */
    public function syncIncremental(Account $account): void
    {
        $startHistoryId = $account->gmailHistoryId;

        if (null === $startHistoryId) {
            $this->logger->warning('GmailApiSyncer: no historyId stored, running initial sync', [
                'accountId' => $account->id,
            ]);
            $this->initialSync($account);

            return;
        }

        try {
            // No filter at all, on either axis.
            //
            // No labelId, so additions are tracked across every label — that
            // part was always so. And no historyTypes either, which is the
            // change: it used to ask for `messageAdded` alone, and a history
            // feed filtered down to additions is a feed that cannot report a
            // deletion. Mail the user deleted in the Gmail web interface stayed
            // in plMail permanently, because nothing else ever looks: unlike
            // IMAP there is no folder to list and compare, the history feed is
            // the only account of what happened.
            //
            // Omitting the parameter rather than naming four types is
            // deliberate. history.list takes historyTypes as a repeated enum,
            // which a query array cannot express without Google reading
            // `historyTypes[0]=…` as a name it does not know; omitted, the API
            // returns every type, which is what is wanted anyway.
            //
            // A page at a time, and the cursor stored after each (#1185). The
            // whole window used to be read into memory first, and after a mass
            // action in Gmail it held hundreds of thousands of records: the
            // sync child was killed for its memory, the cursor never moved,
            // and the next run hit the same wall, so the account never
            // received mail again. Now one page is held at a time, and a run
            // that dies anyway resumes after the last page it finished
            // instead of at the start of the window.
            //
            // Applying a page twice is harmless, which is what makes the
            // per-page cursor safe: an erase finds nothing the second time and
            // a re-read is a re-read.
            $announced = false;
            $accountId = (int) $account->id;

            foreach ($this->apiClient->historyPages($account, $startHistoryId) as $page) {
                $loaded = $this->applyHistoryPage($account, $page['history']);

                // Only when the feed carried a change a working push had
                // already announced. That is what the health check reads this
                // column for: a change push should have announced and did not.
                //
                // Not on every run: history.list answers with a current
                // historyId on every call, including the overwhelmingly common
                // one where nothing has happened, and recording those would
                // say "the mailbox changed" every fifteen minutes forever. And
                // not on every record either: see announcedByPush().
                $announced = $announced || self::announcedByPush($page['history']);

                $account->gmailHistoryId = $page['cursor'];
                $this->em->flush();

                // Emptied after a page that erased mail, so the identity map
                // holds one page's entities at most (#1185). An erase loads the
                // message, its parts, its conversation and every other message
                // of that conversation, and the flush lets go of the removed
                // rows only: the conversations that remain, their messages and
                // labels stayed managed until the run ended, a page's worth at
                // a time, and a window of a hundred thousand deletions grew the
                // process again by another road.
                //
                // Everything, not everything but the account. Detaching the
                // rest by hand would leave the account pointing at a detached
                // owner, and Doctrine refuses the next flush of an entity that
                // reaches a detached one. The account is found again instead,
                // which is the contract this sync already has with its caller:
                // SyncAccountMessageHandler reloads the account after sync()
                // because a syncer clears the manager mid-run. The services
                // the next page goes through hold ids, not entities, for the
                // same reason (LabelResolver, StateManager).
                //
                // Only after a page that erased something. The other kinds of
                // record are answered with id lookups that load no entity, and
                // the common run — one page, nothing deleted — keeps the
                // account object it was handed.
                if (true === $loaded) {
                    $this->em->clear();

                    $account = $this->accounts->find($accountId);

                    // Removed while its sync ran: there is nothing left to
                    // store a cursor on.
                    if (null === $account) {
                        return;
                    }
                }
            }

            if (true === $announced) {
                $account->gmailHistoryAdvancedAt = new DateTimeImmutable();
                $this->em->flush();
            }
        } catch (GmailApiException $e) {
            // Matched on the status, not the message text. It used to be
            // str_contains($e->getMessage(), '404'), which fires on any failure
            // whose wording happens to contain those digits — a quota message
            // quoting a limit, a proxy error page, a label id — and answers a
            // transient rejection by re-listing the entire mailbox.
            //
            // 404 is what Gmail documents for a startHistoryId older than the
            // ~30 days of history it keeps. 410 is not documented for
            // history.list, but it is the status Google's other cursor-based
            // endpoints use for an expired token and it means the same thing
            // here; the response to either is the only one available anyway.
            if (true === in_array($e->getStatus(), [404, 410], true)) {
                $this->logger->warning('GmailApiSyncer: historyId expired, re-listing the mailbox', [
                    'accountId' => $account->id,
                ]);

                $account->gmailHistoryId = null;

                // THE RE-LISTING HAS TO BE FORCED, and until now it was not.
                //
                // initialSync() below ends in backfill(), which opens with
                // `if (false === $account->needsBackfill()) { return; }` — and
                // needsBackfill() is `0 !== backfillTarget`. Every account that
                // has ever finished its first sync has a target of 0, set once
                // by settleBackfill() and never unset. So on every steady-state
                // account the entire recovery was: fetch a fresh historyId from
                // /profile, store it, and return.
                //
                // Which means everything that happened between the dead cursor
                // and the new one was never enumerated by anything. A Gmail
                // account has no folder to re-list and no periodic sweep — mail
                // that arrived, was read, deleted or relabelled inside that
                // window was simply missing or stale in plMail for good, with
                // the app reporting full health and one log line as the only
                // trace. "It is in Gmail on my phone and not here, and nothing
                // says why" is exactly the shape this recovery existed to
                // prevent.
                //
                // Clearing the two backfill markers is what makes the listing
                // run. It is bounded: newGmailIds() fetches only the ids not
                // already stored, so a mailbox that lost nothing costs one
                // listing and dispatches nothing.
                $account->reopenBackfill();

                // Counted, because once is housekeeping and repeatedly is a
                // fault: a cursor that keeps expiring means this account is not
                // being synced inside the thirty days Gmail keeps history for,
                // or a worker is dying before it can commit the new one.
                $account->recordFullResync();

                $this->em->flush();
                $this->initialSync($account);

                return;
            }

            throw $e;
        }
        // No catch for anything wider on purpose. historyPages() can still fail
        // outside this hierarchy — a refresh token that no longer grants, a
        // connection reset before the status is known — but neither of those is
        // an expired cursor, and the only way to guess at one from a failure
        // that carries no status is by reading its text, which is the bug this
        // replaced. They propagate and the transport retries them.
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Apply one page of the history feed: erase what Gmail destroyed, queue
     * what is new or was relabelled.
     *
     * Per page, not per window (#1185), so the collections below are bounded
     * by the page size. What that gives up is only the dedupe across pages: a
     * message added on one page and destroyed on a later one is queued before
     * its deletion is seen. Its fetch then finds nothing at Gmail, which is
     * the round trip the dedupe saves, not a wrong result.
     *
     * @param list<array<string, mixed>> $history
     *
     * @return bool whether the page loaded entities, which is when the caller
     *              empties the identity map before the next one
     */
    private function applyHistoryPage(Account $account, array $history): bool
    {
        $refs      = [];
        $deleted   = [];
        $relabelled = [];

        foreach ($history as $record) {
            foreach ($record['messagesAdded'] ?? [] as $added) {
                $id = (string) ($added['message']['id'] ?? '');

                // Keyed by id so a deletion further down can remove exactly its
                // own entry. PHP turns an all-digit key into an int on the way
                // in, which is harmless here: the value still carries the id as
                // a string, and unset() with either spelling hits the same key.
                if ('' !== $id) {
                    $refs[$id] = ['id' => $id];
                }
            }

            foreach ($record['messagesDeleted'] ?? [] as $removed) {
                $id = (string) ($removed['message']['id'] ?? '');

                if ('' !== $id) {
                    $deleted[$id] = true;
                }
            }

            // A label going on or coming off is how Gmail says a message moved.
            // There are no folders to compare, so the two are the same event
            // and both have to be followed — archiving in Gmail is the removal
            // of INBOX and nothing else, which is why asking only about
            // additions could never see it.
            //
            // The specific ids are deliberately not applied from here. The
            // record says which labels changed; what plMail needs is the set
            // the message now has, which is one field of the message itself, so
            // the id is queued for a re-read and the batch handler applies the
            // whole set authoritatively. That keeps one place deciding what a
            // Gmail label set means.
            foreach (['labelsAdded', 'labelsRemoved'] as $type) {
                foreach ($record[$type] ?? [] as $change) {
                    $id = (string) ($change['message']['id'] ?? '');

                    if ('' !== $id) {
                        $relabelled[$id] = true;
                    }
                }
            }
        }

        // Deletions first, and a message that was added and then deleted inside
        // one history window is not fetched at all. Gmail replays the window in
        // order and both entries are in it; fetching a message Google has
        // already destroyed is a wasted round trip that ends in a 404.
        foreach ($deleted as $gmailId => $ignored) {
            // By key, not array_search(): a deletion for an id that was never
            // added in this window made array_search() return false, and
            // unset($refs[false]) is unset($refs[0]) — the first NEW message
            // of the window was silently dropped instead.
            unset($refs[$gmailId]);
            unset($relabelled[$gmailId]);
        }

        // Cast, because array_keys() on an id-keyed array does not give back
        // strings. PHP converts any decimal-integer-like array key to an int on
        // the way IN, so a Gmail id that happens to be all digits comes back
        // out as 1992288000000000 rather than "1992288000000000" — see the two
        // sites below, which is where that bit.
        $loaded = $this->eraseDeleted($account, array_map(strval(...), array_keys($deleted)));

        // Two sets with different rules, unioned once. New ids are filtered
        // against what is already stored, because fetching a message plMail
        // holds would be wasted work. Relabelled ids are the exact opposite
        // case — they are stored *by definition*, and the whole reason to
        // re-read one is that something about it has changed — so they bypass
        // that filter and the batch handler recognises them and enriches
        // rather than inserting.
        $wanted = $this->newGmailIds($account, array_values($refs));

        foreach (array_keys($relabelled) as $gmailId) {
            // strval, and this is not defensive: an all-digit Gmail id arrives
            // here as an INT, rides the queue as one, and kills the batch at
            // `urlencode(): Argument #1 must be of type string, int given` —
            // five retries, then the whole batch to the failure transport. Every
            // relabelled message in it, read state included, was never re-read.
            //
            // The deletion path above has the same shape and the quieter
            // symptom: an int compared against stored ids simply matches
            // nothing, so the message is not erased and no error is raised at
            // all.
            $wanted[] = (string) $gmailId;
        }

        $this->dispatchBatches($account, array_values(array_unique($wanted)));

        return $loaded;
    }

    /**
     * Whether a history window holds a change the push watch announces.
     *
     * The watch asks Gmail for one label (GmailWatchService::LABEL, the inbox)
     * and Gmail pushes only for changes relating to it. This feed is read
     * unfiltered, because the sync needs every change: the copy of a sent
     * message, a thread archived, mail a filter kept out of the inbox, spam.
     * None of those is ever pushed. Counting them as evidence reported a
     * working push as broken whenever somebody sent a message a quarter of an
     * hour after the last inbox mail arrived. The card then cleared at the next
     * inbox mail and came back at the next reply.
     *
     * So a record counts only when the message it is about is in the inbox
     * after the change: new inbox mail, mail moved into it, anything done to
     * mail that is there. Mail moved OUT of the inbox is left out on purpose:
     * whether Gmail announces it is not something plMail can know, and the
     * cost of leaving it out is only that a dead push is noticed at the next
     * inbox mail instead.
     *
     * @param list<array<string, mixed>> $history
     */
    private static function announcedByPush(array $history): bool
    {
        foreach ($history as $record) {
            foreach (['messagesAdded', 'messagesDeleted', 'labelsAdded', 'labelsRemoved'] as $type) {
                foreach ($record[$type] ?? [] as $change) {
                    if (true === in_array(GmailWatchService::LABEL, $change['message']['labelIds'] ?? [], true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Take out the rows for messages Gmail says no longer exist.
     *
     * `messagesDeleted` means permanently gone, not trashed: Gmail models
     * trashing as a TRASH label going on, so the only thing that produces this
     * record is the mail actually ceasing to exist — emptied out of Trash, or
     * deleted outright. That makes it proof rather than the evidence an IMAP
     * folder listing gives, and there is nothing to corroborate it against:
     * unlike IMAP there is no folder to re-list, so the history feed is the
     * account of record and second-guessing it would only mean never obeying it.
     *
     * What is *not* assumed is that the id is one of ours. Gmail history is per
     * account and plMail attributes messages across sibling accounts, so an id
     * with no row is passed over in silence rather than treated as a problem.
     *
     * Erased through MessageEraser like every other deletion, so the thread is
     * recounted, the JMAP destroy is announced to clients holding the id, and
     * the stored bytes and attachments go with it.
     *
     * ── Except a Gmailify sibling's own IMAP copy, which is only detached ──────
     * Proof that GMAIL's copy is gone is not proof about the IMAP server's.
     * Mail Gmail collected from another address and then emptied out of its
     * Trash is still on that address's server, and the row the merge gave
     * this Gmail id to is that server's copy. Erasing it took the mail out of
     * plMail for good: the erase is local, and the IMAP sync, which asks only
     * for UIDs above the highest it has, never fetched it again (#203). The
     * row loses its Gmail identity and stays; whether it is deleted is the
     * IMAP sync's to say. See GmailifyLinks.
     *
     * @param list<string> $gmailIds
     *
     * @return bool whether any row was loaded to be erased or detached
     */
    private function eraseDeleted(Account $account, array $gmailIds): bool
    {
        if (0 === count($gmailIds)) {
            return false;
        }

        $rows = $this->messageProviderIdRepository->findByGmailIdsForUser($account->usr, $gmailIds);

        if (0 === count($rows)) {
            return false;
        }

        $owned    = [];
        $detached = 0;

        foreach ($rows as $row) {
            if (true === GmailifyLinks::isOwnCopy($row)) {
                $this->links->detach($row);
                ++$detached;

                continue;
            }

            $owned[] = $row;
        }

        $erased = [] === $owned ? 0 : $this->eraser->eraseAll($owned);

        $this->logger->info('GmailApiSyncer: messages deleted on the server were removed here', [
            'accountId' => $account->id,
            'reported'  => count($gmailIds),
            'erased'    => $erased,
            'detached'  => $detached,
        ]);

        return true;
    }

    /**
     * Whether everything in the mailbox is here, by count: stored on this
     * account, stored on the account it was addressed to, or looked at and
     * declined — measured against Gmail's total as it is now, not as it was
     * when the import began, since mail has arrived in the meantime.
     *
     * Only ever a reason to list sooner. The listing is still what decides
     * the import is finished; a count can be fooled where a list of ids
     * cannot.
     */
    private function isAccountedFor(Account $account): bool
    {
        $profile = $this->apiClient->getProfile($account);

        if (false === isset($profile['messagesTotal'])) {
            return false;
        }

        $account->importTotal = (int) $profile['messagesTotal'];
        $this->em->flush();

        $done = $this->messageRepository->countForAccount($account)
            + $this->messageRepository->countCarriedBy($account)
            + $this->skipped->countForAccount($account);

        return $done >= $account->importTotal;
    }

    /**
     * The listed ids plMail has neither stored nor declined.
     *
     * @param list<array{id?: string}> $refs
     * @return list<string>
     */
    private function newGmailIds(Account $account, array $refs): array
    {
        $listed = [];

        foreach ($refs as $ref) {
            $gmailId = (string) ($ref['id'] ?? '');

            if ('' !== $gmailId) {
                $listed[$gmailId] = true;
            }
        }

        // Nothing listed, nothing to ask: the incremental sync calls this
        // after every history window, and most windows add nothing.
        if ([] === $listed) {
            return [];
        }

        $ids = array_map(strval(...), array_keys($listed));

        // Only the ids in hand, not every id the owner has (#223). This read
        // every stored gmail_id of the user and every one the account had
        // declined, on every history window and every listing page, to look
        // up at most a page's worth: thousands of rows per sync on a large
        // mailbox, growing with it, for an answer about five hundred.
        //
        // "Not here yet" means neither stored nor already looked at and
        // declined. Without the second half a declined message is missing for
        // ever: named by every listing, fetched in full each time, and the
        // import waits out its whole attempt ceiling on mail that is not
        // coming. See GmailSkippedMessage.
        $known = array_flip([
            ...$this->messageProviderIdRepository->findStoredGmailIdsForUser($account->usr, $ids),
            ...$this->skipped->findGmailIdsAmong($account, $ids),
        ]);

        $pending = [];

        foreach ($ids as $gmailId) {
            if (false === isset($known[$gmailId])) {
                $pending[] = $gmailId;
            }
        }

        return $pending;
    }

    /**
     * @param list<string> $gmailIds
     * @param bool         $onlyMissing a listing's batch: by the time it is
     *                                  handled some of what it names may be
     *                                  here already, and those are not
     *                                  fetched again
     */
    private function dispatchBatches(Account $account, array $gmailIds, bool $toImportQueue = false, bool $onlyMissing = false): void
    {
        if (count($gmailIds) === 0) {
            return;
        }

        $batches = array_chunk($gmailIds, self::BATCH_SIZE);

        foreach ($batches as $batch) {
            // An import's batches go to the import queue and its worker, so a
            // mailbox's history is never in front of the mail arriving now.
            // By stamp, because the message is the same one either way and
            // only this method knows which it is — see messenger.yaml.
            $this->bus->dispatch(
                new SyncGmailMessageBatchMessage(
                    (int) $account->id,
                    $batch,
                    $this->origin->current(),
                    $onlyMissing,
                ),
                true === $toImportQueue ? [new TransportNamesStamp([self::IMPORT_QUEUE])] : [],
            );
        }

        $this->logger->info('GmailApiSyncer: batches dispatched', [
            'accountId' => $account->id,
            'messages'  => count($gmailIds),
            'batches'   => count($batches),
        ]);
    }
}
