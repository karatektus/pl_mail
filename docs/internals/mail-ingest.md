# Mail ingest

Provider to database: how bytes become a `Message` row, what happens to it once it exists,
and why every organising concept in plMail is a label. For what the result looks like to a
user, see [Mail](../features/mail.md); for connecting the accounts, see
[Accounts and aliases](../features/accounts.md).

## Three syncers behind one interface

`App\Domain\Interface\AccountSyncerInterface` has two methods, `supports(Account)` and
`sync(Account): list<int>`, and the return value is the list of mailbox ids that were
touched so the caller can fire per-mailbox follow-up work. `SyncAccountMessageHandler` takes
the tagged iterator, picks the first syncer that claims the account, and knows nothing about
any provider.

| Syncer | Claims | Shape of the sync |
|---|---|---|
| `App\Service\Imap\ImapAccountSyncer` | anything not Gmail and not Microsoft | folder discovery first, then per-mailbox message sync |
| `App\Service\Gmail\GmailAccountSyncer` | `Account::isGmail()` | label list first, then `historyId` delta plus a resumable backfill |
| `App\Service\Graph\GraphAccountSyncer` | `Account::isMicrosoft()` | folder discovery, then a per-folder `delta` chain |

The three differ in more than protocol, and the differences are where the bugs live.

**IMAP syncs structure and content in one entry point.** `ImapAccountSyncer` runs
`MailboxSyncer` before `MessageSyncer` so folders created by another client appear and get
their label chains before any message tries to resolve into one. `MessageSyncer` fetches in
batches of 50 and hands the raw RFC822 bytes forward, because each message is fetched whole
(`BODY.PEEK[]`) and parsed from those bytes — which is why IMAP is the only path that stores the
original for free.

**One parser for every message that arrives as bytes.** IMAP, POP3, JMAP `Email/import`,
decryption and the backfills that re-read a stored original all go through `MessageParser`, which
wraps zbateson/mail-mime-parser and hands back plMail's own `ParsedMessage`. Two rules there are
plMail's and not the library's: a body is converted from its bytes by `CharsetHelper` rather than
by the charset its part declares, because that declaration is often wrong, and a nameless text part
marked as an attachment in a message with no body of its type is read as the body. Until #82 this
was webklex/php-imap, and each of its parsing mistakes had a correction of its own in the sync.

**Gmail has no `Mailbox` rows at all.** `GmailApiSyncer` plans work directly on the account
and fans out `SyncGmailMessageBatchMessage` jobs of 100 ids each, listing at the API's page
size of 500. The account's `gmailHistoryId` is snapshotted *before* any message is fetched,
and it means only "where incremental sync resumes" — never "the backlog is in", which is
`backfill()`'s own state with its own `BACKFILL_COOLDOWN` of an hour and
`BACKFILL_MAX_ATTEMPTS` of 24. Treating a present `historyId` as "fully synced" is what used
to strand an account on whatever the first run happened to fetch.

**Graph has no account-level cursor.** There is no equivalent of a single `historyId`, so
delta state is per folder, stored as a `folderId => deltaLink` map on the `Account`. A delta
query with no stored link enumerates the folder and hands back one; the same call with a link
returns only changes. To Graph that is one operation. To plMail it is two: following a folder
that has a link is the sync's, and the enumeration that earns the link is the import's — see
"A first import is not a sync" below.

Graph's folder moves are the sharp edge. Moving a message out of a folder appears as
`@removed` on the source folder's delta and as an addition on the destination's, and the two
were assumed to reconcile. They only do where both carry the same id — and immutable ids are
exactly what a personal outlook.com mailbox does not reliably give. The detach half regularly
matched nothing, and old location labels accumulated: deleted drafts sat in Drafts and Trash
at once. So the attach is **exclusive on its own** and does not wait for its partner: the
last folder a message was seen in is the folder it is in, which is what Exchange means
anyway.

Batch handlers deduplicate in PHP before inserting, but that check is a read on stale data.
The guard that actually holds when batches overlap across runs or retries is
`uniq_message_gmail_id_account` and its Graph counterpart on `message`, with the provider id
leading the column list so the index also serves the id-only lookups.

### A first import is not a sync

A sync used to bring in an account's history as well as its new mail: one job that read every
IMAP folder from its oldest message to its newest, or listed every Gmail message id before
fetching one. On an account of twenty thousand messages that job held the `ingest` queue for
as long as it took, showed an empty Inbox for most of it, and put every other account's new
mail behind it.

The two are separate now. A sync arranges for new mail to be seen and stops; the history is
`App\Service\Mail\MailImporter`'s, on the `ingest_backlog` queue with a worker of its own.

- **One message is one page.** `ImportMailMessage` carries an account id and nothing else; its
  handler brings in one page and dispatches the next. There is no long job anywhere in it, so
  several accounts' pages interleave on the queue and each gets a usable Inbox before any gets
  its archive.
- **IMAP reads each folder from the top down.** On first contact `ImapImportPlan` puts
  `lastSeenUid` at the top of the folder and `importFloorUid` just above it. New mail is
  everything above the first; history is everything below the second, and
  `ImapMailboxImporter` walks that down fifty messages at a call. A page is found by asking
  the server which UIDs exist below the floor and taking out the ones already stored, so a
  message that is here is never fetched twice. A folder that cannot be planned, because the
  server refuses the `EXAMINE` or sends no `UIDNEXT`, is asked for five times and then planned
  from `lastSeenUid`: the importer brings in what is missing below that mark, and on a folder
  nobody has read yet, whose mark is 0, the ordinary sync reads it from the bottom up.
- **The same import recovers mail below the mark.** A folder's sweep has every UID the server
  lists, and `ImapMailRecovery` notes those below `lastSeenUid` that are not stored. One missing
  from two sweeps opens the import again for exactly those UIDs. Mail purged here, mail flagged
  `\Deleted` and a UID already asked for once are left out.
- **Folders are read in the order somebody would ask for:** Inbox, Sent, Drafts, a person's own
  folders, the archive, and Spam and the bin last. `MailboxSpecialUse::importRank()` is the
  rule.
- **Gmail asks for the Inbox by name first,** then pages the whole-mailbox listing one request
  at a time, with the page token kept on the account between jobs.
- **Gmail's quota is learnt, not configured.** Google allows one user a number of quota units
  a minute and does not say how many until it refuses a request. `GmailQuotaPacer` starts from
  15,000, reads the limit out of the first refusal (a project created since May 2026 has
  6,000) and paces every account to 85% of it from then on, five messages to a request — Google
  refuses a minute's worth spent in one second — and more slowly for a while after any refusal
  at a limit it already knows. A message is counted at 60 units: Google's table says 20, which
  is what a fetch without the body costs; `app:gmail:quota-probe` measured 60 for the `full`
  and `raw` formats. A learnt limit is forgotten after a day so a raised one is found again. What an account has spent and when it was last
  refused are in a database-backed cache pool, so every worker draws on one allowance. A
  refusal is not an error anywhere on this path: a batch, an import page or a sync that meets
  one is put back to run when the account's minute is over.
- **A Gmail message belongs to the mailbox it is in.** The batch handler gives a message to
  another connected account only when that account has the better claim (Gmailify: an account
  whose owner said this Gmail account collects its mail, `Account::$gmailCollectedBy`, and which
  is named in its headers); everything else in the mailbox is the Gmail account's, including mail
  sent from a "send mail as" address, mail forwarded in from an address not connected here and
  Gmail drafts, which arrive as drafts. The listing asks for Spam and Trash as well
  (`includeSpamTrash`), which `messages.list` otherwise leaves out and `messagesTotal` counts.
- **A Gmail message that is looked at and not stored is written down.** The batch handler
  declines a chat — the one kind left with nowhere to go — and cannot store a message Gmail
  lists and answers 404 for, nor one the database refuses. A batch whose flush is refused is
  put back as batches of one, and the one refused again on its own is recorded as unstorable,
  with the error in the log: one message that does not fit no longer holds its 49 neighbours
  back every hour. Only 404 and 410 are taken as Gmail's word that a message is gone. A 401 is
  about the sign-in: the access token is replaced once and the messages asked for again, and
  if that is refused too the job fails and nothing is recorded, as for a 403 only a reconnect
  lifts. A quota refusal, any 5xx and a missing part are put back. Any other status, and an
  answer that cannot be read, is asked for five times over two and a half hours before it is
  recorded, with the status. Each gets a row
  in `gmail_skipped_message` (`App\Entity\Mail\GmailSkippedMessage`) with the reason, its labels
  and its address headers. The listing treats a recorded id like a stored one, so the message
  is not fetched again every hour and an import whose every outstanding message has an answer
  finishes on that pass instead of at its attempt ceiling; the progress line counts it as done,
  since Google's total includes it. `app:gmail:skipped` prints the record grouped by kind, and
  `--forget` clears it for an account so the next listing asks again. A row is removed when its
  message is stored after all.
- **Microsoft reads each folder's first delta round a page at a time.** A folder without a
  delta link is planned on the account (`Account::$graphImport`) instead of being enumerated
  by the sync, and `GraphApiSyncer::importPage()` walks that round fifty messages at a call,
  newest first, in the same folder order by `LabelRole::importRank()`. The page that ends the
  round carries the folder's delta link, and from then on the sync follows it. Until then the
  sync asks such a folder only for what it received since it was planned. A delta link that
  expires hands its folder back to the import rather than being re-enumerated in the sync.
- **A message that will not store costs itself.** The floor stays where it is and the page is
  asked for again; after five tries the floor moves past it and the folder goes on.

Every ordinary sync ends in `MailImporter::ensureRunning()`, which starts an import that has
work and has gone quiet for five minutes. That is what starts a new account's import and what
restarts one whose chain of messages broke.

"Is this account still importing" is `InitialImportState`, and for IMAP it is read off the
folders' `importFloorUid`: a folder's `syncedAt` no longer says so, because its first sync now
ends at once with the history still to come. A Microsoft account is importing for as long as
`Account::$graphImport` lists a folder.

One thing a Microsoft import changes about the sync: a message removed from one folder is a
deletion only if it arrived in no other, and a folder still being read cannot say. Such
removals are kept on the account (`Account::$graphRemovals`) and judged by the first sync
whose every folder answered.

## The post-ingest pipeline

Once a batch of `Message` rows exists and has been flushed, `App\Service\Mail\PostIngestPipeline`
runs the shared pass. The three sync paths used to carry a copy of it each; they agreed,
which was exactly the problem — the ordering is subtle enough that three copies is three
chances to diverge, and anything wanting to react to new mail had to be wired into all three.

The precondition is stated in the docblock and is not negotiable: **the caller has already
persisted and flushed every message.** Ids must exist before threading queries them, and
`MailRuleEngine` matches in SQL against `search_vector`, which a trigger builds as the row is
written, so a message that has not reached the database is invisible to the user's own rules.

Per message, in order:

1. `MailBodySanitizer::sanitize()` fills `bodyHtmlSafe`. The unsanitised `bodyHtml` is kept
   deliberately — see below.
2. `RawMessageResolver::store()`, but only when the caller supplied bytes. Gmail and Graph
   pass null and fetch lazily on first use, because for them it is a second API call.
3. `MailChangeRecorder::emailChanged(..., created: true, thread: null)` — the JMAP create,
   with **no thread**, because `assignThread()` has not run and a thread it creates has no id
   until the next flush. Reading one early published id 0 to every connected client.
4. `MessageCategorizer::categorize()`.
5. `MessageThreader::assignThread()`, wrapped in a `try` — a threading failure is logged
   against the message, never allowed to cost the batch.

Then, once for the whole batch: `MailRuleEngine::applyToBatch()` (one query per rule, after
threading, so archive and trash actions can reach each message's thread), a flush, a second
pass collecting thread ids per account for `MailChangeRecorder::threadsTouched()`, and a
second flush for the change-log rows.

A filter's **File in category** action runs in that same pass and is the one action that writes
a category. It does not write `Message::$category`: five things recompute that column from stored
data (arrival, `app:backfill category`, the re-sort a settings change queues, the assistant's
release, Gmail enrichment), and every one would erase a verdict kept there. The verdict goes in
`Message::$ruleCategory` instead, which nothing recomputes, and `RuleCategoryFiler` then has the
thread re-resolve through `MessageThreader::refreshCategory()` — most-recent-wins, pin-aware, hold-aware,
like the built-in category. `MessageThread::$userCategory` is the thread's side, resolved by the same
two recompute statements as `category`. Whatever the filter matches is filed, whatever the sender
check says (#405); `RuleConditions` leaves mail in Spam out of every filter that does not name it.
The filter files Gmail-labelled mail too: the provider's categories outrank plMail's own sorting,
not an instruction the reader wrote.

"Most-recent" means the newest **received** message. Mail filed under Sent or Drafts
(`Message::isFiledAsSent()`) only places a conversation nothing received has placed, so a reply
does not take a conversation out of its tab. `MessageThread::$categoryDecidedAt` records when the
message that placed it happened. The threader compares arrivals against it rather than
`lastMessageAt`, which your own mail moves too. The recompute statements order your own mail last
and write the same instant.

A built-in category the reader switched off (`CategorySorting::$disabled`) takes no mail.
`MessageCategorizer::explain()` maps whatever the cascade decided — header rule, Gmail label or
the assistant — to Primary with the reason `switched_off`, rather than consulting the next rule, so
"Forums is off" never turns a mailing list into Promotions. Switching a category off or on queues
the same re-sort as the other sorting choices. Both recompute statements write only the
conversations whose tab changes and return them, and every caller records those as JMAP Thread
changes, so a phone hears about a re-sort.

`PostIngestResult` is what comes back — messages in ingest order, owning accounts by id, and
thread ids by owning account — because the three callers do not finish the same way: IMAP
publishes its Mercure update and dispatches contact harvesting one level up in
`SyncImapMailboxMessageHandler`, while Gmail and Graph do both inline.

### Steps: the extension point

`App\Domain\Interface\PostIngestStepInterface` is auto-tagged `app.post_ingest_step` and has
one method, `afterCommit(PostIngestResult)`. Three rules the pipeline enforces:

**There is exactly one hook and it runs after the final flush.** A step never sees a
half-built batch. A hook inside the loop would let a step change a message the rule engine
then evaluates from stale database state, and mail would be filed somewhere the user's rules
do not explain.

**Steps dispatch, they do not work.** `afterCommit()` runs on the worker holding an IMAP
connection or a Graph rate-limit budget; a parse, an HTTP call or an image decode belongs in
its own handler — and so does work that is merely quick, which is how the insight and proposal
steps came to run inline and stopped. `HarvestContactsStep` is the one exception left: it reads
rows already in memory and feeds categorisation. `App\Service\Mail\PostIngest\ExtractEventsStep` is the shape to copy — it
collects ids and dispatches `ExtractEventsMessage`, and nothing else.

**Steps cannot fail a sync.** `notifySteps()` catches and logs whatever a step throws and
carries on with the next. A broken step costs whatever it was going to do, never the mail.

Two branches deliberately do **not** come through the pipeline: IMAP's Gmailify claim, and
`SyncGmailMessageBatchHandler::enrichExisting()`. Both re-point a row that has already been
through it once, so running it again would re-record a create for an id JMAP clients already
hold, and re-run rules over mail the user may since have filed by hand.

## What follows a message, and where it runs

`ingest` is for fetching mail and nothing else. Everything a step queues goes to one of three
other queues, and which one depends on the mail rather than on the kind of work:

| Queue | Process | What is on it |
|---|---|---|
| `enrich_live` | `worker-live` | Follow-up work for mail that has just arrived |
| `enrich` | `worker-enrich` | Follow-up work for recent mail brought in by an import; search indexing |
| `enrich_backlog` | `worker-enrich`, after `enrich` | Old mail being sorted by the assistant, after the import |

It used to be one queue. A first import put a model call, an event extraction and a receipt scan
per batch on `ingest`, beside the syncs, and the one worker that fetches mail spent hours asking
a model about newsletters from 2019 while new mail waited behind them.

**Recent.** `App\Service\Mail\PostIngest\RecentMailPolicy` decides, by the mail's own date —
`receivedAt`, then `sentAt` — against a window of 30 days (`ENRICH_RECENT_DAYS`). Every step
queues work only for recent mail. Older mail gets what the pipeline itself does — a row, a
thread, the rule cascade's category, the user's rules, its contacts — and no job. The backfill
tasks (`app:backfill insights`, `event-extraction`, …) are how history is read when somebody
wants it.

**Live.** `App\Service\Mail\InitialImportState` says whether an account is still bringing in its
mailbox for the first time: Gmail by `needsBackfill()`, Graph by having a delta link and no folder
left to read, IMAP by no sync-enabled folder having history still to fetch. The pipeline asks once per batch and
carries the answer on `PostIngestResult::$live`; `EnrichmentRouter` turns it into a
`TransportNamesStamp`. Mail of a finished account goes to `enrich_live`, whose worker never has
import work in front of it. It errs towards "still importing" — a Gmail backfill settles up to
an hour late — because the other mistake would queue a mailbox as live.

**Old mail and the assistant.** `App\Service\Ai\ClassificationCatchUp`, run by
`app:ai:classify-backlog` every quarter of an hour, queues the newest mail the assistant has
never been asked about onto `enrich_backlog` — but only once every account of that person has
finished importing, and only while the queue is empty, which is what stands in for state.
`Message::$aiCategorisedAt` is the progress marker.

**How far back.** Bulk sorting — `enrich` and `enrich_backlog` — stops at
`AiSettings::$categoriseBacklogDays`, 30 by default, 0 for no limit (#208). It is applied three
times: by `ClassifyMailStep` to an import batch, by the catch-up's query, and again by
`ClassifyMailHandler` when an envelope is handled, so whatever was already queued when the limit
was set or lowered is stopped too. The handler cannot read "bulk" off the mail — a message
delivered now can carry an old date — so `TellClassificationItsQueue` passes it the transport the
envelope came off, and only those two queues are limited; `enrich_live` never is. A skipped
message gets no `aiCategorisedAt`, so `app:ai:classify-backlog --any-age`, which selects on its
absence and flags its envelopes with `ClassifyMailMessage::$anyAge`, can still sort it. The same
limit bounds the second attempt a message gets when the model host could not be reached (#222):
that attempt is the catch-up's, so mail older than the limit that met an outage keeps the rules'
answer until somebody runs `--any-age`.

**One model host.** Separate workers still end at one host that answers one request at a time.
`App\Service\Ai\LiveMailPriority` makes bulk classification look at `enrich_live` before each
call and stand aside while anything is due there, so live mail waits behind one in-flight call
at most.

### Holding mail for the assistant

For somebody who sorts by assistant, the rules' category is a guess about to be replaced. Shown
at once, the mail appeared under Primary and moved to Promotions seconds later. So where the
verdict could still change the answer, the message is **held**: `Message::$categoryHeldAt` is
stamped before threading, its new thread is given no category — which every tab query, and
`EmailFilterCompiler::threadCategory()`, already reads as "in no tab" — and a reply into an
existing thread leaves that thread where it is.

`App\Service\Mail\ClassificationHold` is the decision, and it is a list of reasons not to hold:
holding is switched off in Admin → AI; the mail is part of an import; it is old, or the
account's own sent copy; or `MessageCategorizer::verdictCouldDecide()` says the answer is
already final — a reader sorting by rules, a Gmail label, a known correspondent.

Three things end a hold, and `App\Service\Mail\HeldMailReleaser` is the one ending they share:

1. `ClassifyMailHandler`, when the model answers.
2. `ReleaseHeldMailMessage`, dispatched at the moment of the hold with a delay of
   `AiSettings::$holdMaxSeconds` (60 by default, 2–300). It usually arrives to find nothing
   held. It has a queue of its own, `release`, and a worker that does nothing else
   (`worker-release`): the live worker may be inside the very call that is taking too long, and
   the release must not wait for it — nor for a send.
3. `app:mail:release-held`, every minute, for when neither job ran.

The wait ending does not end the question. A release without a verdict files the mail under
the rules' category, which was written at ingest for exactly this; the model call carries on,
and when its answer arrives it moves the mail and tells open pages. The message is asked about
once.

`category_held_at` and `category_released_at` are kept, and their difference is the figure
Admin → AI shows beside the switch — median, 95th percentile, and how many messages were shown
before the model had answered.

## Threading

`App\Service\Imap\MessageThreader::assignThread()` is a three-step cascade, and each step
exists because the one below it is not good enough. A fourth step then looks the other way.

**1. The provider's own conversation id**, from `Message::$providerThreadKey`. Gmail and
Graph have already grouped the conversation the way the user sees it in their web client, and
nothing derived locally can beat that.

The trap here is batching. The repository only sees what has been flushed, and a sync batch
threads every message it built before flushing once at the end — so two messages of one Gmail
conversation in the same batch both missed the lookup, each made a thread, and the second
INSERT hit `uniq_message_thread_provider_key_account`, taking the whole batch with it.
`providerThread()` therefore keeps an in-memory map keyed `accountId|providerThreadKey`,
capped at `PROVIDER_THREAD_CACHE_LIMIT` (500), and re-validates each hit with
`EntityManager::contains()` because a worker's manager is cleared between messages and
anything it no longer manages is a stale reference.

**2. RFC 5322 `References` / `In-Reply-To`.** If a referenced message is already synced for
this account, its thread is used. If not, a new thread is created with
`ThreadingMethod::References` anyway — the method records what the message *provides*, not
whether a match happened to occur.

**3. Subject matching, and only as a rescue.** `SUBJECT_FALLBACK_WINDOW` is `-30 days`: long
enough for a slow conversation, short enough that a recurring subject starts fresh rather
than extending a stale thread. It applies **only** to messages that carry a reply prefix
(`REPLY_PREFIX_PATTERN` covers `re|fwd|fw|aw|wg|antw|sv|vs|res|rif|tr|doorst`, in the
languages plMail is translated into plus the ones common European clients emit), and the
candidate thread must also share a participant. A message that is not itself a reply always
starts its own thread — otherwise every "Your order has shipped" notification ever received
collapses into one endless conversation.

**4. The other direction: mail that already answers this message.** Steps 2 and 3 look from a
reply to what it answers, so on their own the result depends on sync order. Folders are synced
one after the other, and replies in INBOX routinely arrive before the Sent Items message they
answer; they found nothing, opened threads of their own, and stayed there (#172). After steps 2
and 3, `adoptReplies()` asks `MessageThreadingRepository::findRepliesToForAccount()` for every
message of the account whose `in_reply_to` or `thread_references` names this Message-ID, and
`ThreadMerger` folds each of their threads into this one. A GIN expression index,
`idx_message_referenced_ids`, keeps that lookup from scanning the mailbox per message. Step 1
skips it: a provider conversation id has already grouped the replies.

The thread kept is the one with the lower id, and one not flushed yet counts as the newest, so
the conversation a JMAP client, an AI summary or an insight card already points at survives; a
provider-keyed thread is never absorbed. Counters add up, labels are the union, the newest mail
decides `lastMessageAt` and the category unless one is pinned, starring and snoozing carry over,
and the subject comes from the side holding the answered message. The absorbed thread is
announced to JMAP as destroyed and its messages as updated. The merge never flushes: messages are
moved by walking the unit of work, because in a batch a reply's thread may exist only in memory.

Gmail-native `threadId` threading is on the roadmap and not done: the id is carried on
`Message`, but step 2 is still RFC Message-ID based for accounts where step 1 does not apply.

## Categorisation

`App\Service\Mail\MessageCategorizer` resolves the inbox tab from **persisted data only**.
That is the whole design: the same logic runs at sync time and in `app:backfill category`,
with no re-fetch and no resync. Headers are stored raw and unnormalised and every lookup goes
through a helper that lower-cases the stored keys on demand, so adding a signal never needs a
resync — the header is already on the row.

The cascade, in order, and the order is load-bearing:

1. **Gmail's own `CATEGORY_*` labels win outright** when `Message::$gmailLabelIds` is
   non-null. Gmail has already classified the message and disagreeing with it inside a Gmail
   account is a tab that does not match the web UI.
2. **Correspondence override.** If the user has ever mailed this sender, it is Primary
   regardless of any bulk header.
3. **Forums before Promotions.** Discussion lists also carry `List-Unsubscribe`, so testing
   Promotions first would file every mailing list as marketing.
4. **Social by sender domain**, from a small high-signal `SOCIAL_DOMAINS` list, and also
   before Promotions: a social network's mail platform adds `List-Unsubscribe` to every
   notification, so with Promotions first the domain list would never match.
5. **Promotions**, on `List-Unsubscribe`, `X-CSA-Complaints` or `Precedence: bulk`.
6. **Updates**, then Primary as the default.

`explain()` returns the same decision with the step that made it and the signal it matched
on, recomputed on demand rather than stored — it reads only persisted data, so explaining a
message costs one pass over headers already in memory and cannot drift from a column written
by an older version of these rules. That is what the "why is this here?" affordance in the
message view renders.

The tabs do not read that. They filter on `MessageThread::$category`, a stored column resolved
from the thread's messages most-recent-wins — so the live explanation and the tab can drift,
and the join between them is whoever last wrote the column. Three places do: ingest, via
`PostIngestPipeline` before threading; `app:backfill category`, in one `DISTINCT ON` statement
per account; and `SyncGmailMessageBatchHandler::enrichExisting()`, which is where a Gmail
**relabel** lands.

That last one matters more than it sounds. Gmail classifies after delivery and re-classifies
every time the user moves mail between tabs, so `CATEGORY_*` comes and goes on rows plMail has
held for months — and re-reading exactly those rows is what the relabel re-fetch is *for*.
Enrichment overwrites `gmailLabelIds`, i.e. the only signal the cascade consults on a Gmail
row, so it recomputes the category in the same breath and re-adopts it onto the thread through
`MessageThreader::refreshCategory()`. Without that step the reading pane said "Promotions —
Gmail said so" over a message the inbox kept in Primary until the next backfill.

## Labels are the single mechanism

`App\Entity\Label\Label` belongs to the **user**, not to an account. Where a label is
materialised provider-side is `App\Entity\Label\LabelBinding`, one row per (label, account),
carrying the Gmail label id, the Graph folder id or the IMAP mailbox link. Two accounts
syncing a folder called "Receipts" converge on one `Label` with two bindings, and the unified
inbox falls out of the model rather than being reconstructed by merging on name at render
time — which is what `SidebarCounts` used to do.

`Mailbox` is demoted to pure IMAP sync infrastructure and reaches its label through the
binding. Keeping a second link on `Mailbox` would recreate, in mirror image, the asymmetry
the binding table exists to remove.

`App\Service\Label\LabelResolver` is the one find-or-create, always in two steps: resolve the
user-level `Label`, then resolve its `LabelBinding` for the account being synced. Both sync
layers use it — `MailboxSyncer` mapping IMAP folders, `GmailLabelSyncer` splitting Gmail's
`Work/Invoices` naming into a parent chain — so nesting works identically whichever provider
produced it. It caches entity **ids**, never entities, so long-running handlers survive
`em->clear()`.

### What an operation means

`App\Service\Mail\ThreadStatusUpdater` owns what starring, archiving, trashing, labelling and
marking-read actually do. Each is a label mutation first — the database is the source of
truth — and then propagated asynchronously by `App\Service\Label\LabelChangePropagator`.
Archive is *the removal of the Inbox label*. Trash is Trash added and Inbox removed.

Every method there ends in a flush and records the JMAP change first, and that ordering is
the point of the class: a web-UI mutation that skips the log is invisible to connected JMAP
clients until something else happens to touch the thread, and the two were previously kept in
step only by each controller action remembering to call both.

`ThreadLabelSynchronizer` then makes a thread's labels the **union** of its messages' labels
— Gmail semantics, where a thread appears under a label if any message in it carries that
label. That derived union is why `EmailMapper` reads `Message::$labels` and never
`thread_label`: reading the union would report a mailbox for every message in a thread.

"Its messages" are the ones pointing at the thread in memory, not what `$thread->messages`
holds: the rules label new mail after threading and before the batch's flush, when that
collection does not contain the new message yet, and a union over it took a rule's label
straight off the conversation again.

The provider mapping `LabelChangePropagator` performs is where the three providers stop being
interchangeable:

- **Gmail** — everything is a label mutation via `messages.batchModify`.
- **IMAP** — star and read map to flags; archive, trash and delete map to moves. Attaching a
  custom label is database-only, because the physical folder is untouched while the location
  label stays. *Detaching* one triggers a physical move only when the detached label was the
  message's location label, because a message must live somewhere. The replacement location
  is resolved in order: a remaining system Trash/Spam label with a backing folder, then a
  remaining folder-backed custom label (last attached wins), then — nothing folder-backed
  left — an archive.
- **Graph** — a folder move replaces the location rather than adding to it.

For IMAP moves the callers must pass messages **before** `flush()`, so `message->mailbox`
still reflects the source folder; the propagator captures the `messageId => sourceMailboxId`
map and optimistically re-points the message to the destination.

### Snooze is archive-with-a-timer, expressed in labels

`App\Service\Mail\ThreadSnoozeService` is the clearest case for the single-mechanism rule.
Snoozing removes the Inbox label and attaches `LabelRole::Snoozed`; it does not write a
status column and then hide rows. Two things follow for free: the "a message carries at least
one label" invariant holds without a second mechanism, and the snoozed pile is reachable by
every path that already works on labels — the sidebar, a query, the unified feed.

The label change **propagates outward**, exactly as archiving does. That is the point rather
than a side effect: a snoozed conversation should be out of the way in Gmail's inbox too. The
propagation happens *before* the labels move locally, so an IMAP job still sees the source
folder.

`LabelRole::Snoozed` is the one role with `hasProviderFolder()` answering false — it has no
IMAP special-use and no provider counterpart, and `MailboxSpecialUse` never maps to it. A
push treating it as a folder can only go looking for an id nobody ever set, and a message
carrying it would look like it is in two places at once to anything counting locations.

`wake()` marks the thread unread, and the read state it had is genuinely lost. That is a
deliberate trade: a thread that returns in the state you left it in is one you have already
learned to scroll past.

### "In the bin" is stored, and the database keeps it

A conversation is in the bin when it carries Trash and none of its messages is outside Trash
(#268). Every list, every badge and search leave such a conversation out. They read
`message_thread.binned` instead of working the rule out from the messages; on a mailbox of 67k
conversations, working it out took about 170 ms per query.

Triggers maintain the column, not PHP (`Version20261022160000`). The writes that change the
answer are spread out: labels through the ORM, raw SQL that rebuilds threads or unlinks a label,
`ON DELETE CASCADE`, a message moving to another thread, a reply arriving in a conversation in
the bin. A flag set from PHP would be right only on the paths someone remembered.

Since `Version20261227120000` the flag is part of the one recompute a conversation gets when
one of its emails or labels changes; see
[Two writers of one conversation take turns](#two-writers-of-one-conversation-take-turns).
Each recompute derives the answer from scratch, so the order of the statements in a flush does
not matter.

The entity maps the column read-only. In memory it can lag behind a change that has not been
flushed, so nothing in PHP should branch on it; the queries read it.

### The list counts are stored, and the database keeps them

Every badge in the sidebar, every number on the tab strip, every pager total and JMAP's
Mailbox counts are read from `mail_count` (#961) instead of counted from the mail. On a
mailbox of 436,628 messages the counts took 450–950 ms each, and a page asked several.

`mail_count` holds one row per account and bucket, each with conversations and emails, all
of them and the unread ones, with and without what is in the bin:

| Bucket | What it counts |
|---|---|
| `label` | one label, as JMAP and a label list count it |
| `role` | one system role, a conversation once however many labels of the role it wears; the Inbox per tab (`category`, `user_category_id`), with no category for mail held for the assistant |
| `labelled` | carrying at least one custom label — the collapsed LABELS heading |
| `starred` | starred |
| `all_mail` | outside Spam |
| `unread_view` | outside Spam and Snoozed |

Which accounts a reader adds up is not stored: their own accounts with mail on and not
hidden, the shared mailboxes they put in an inbox, a workspace, one unified inbox. Those are
read from the accounts as the lists read them, and the reader's rows are added up
(`MailCountRepository`). A built-in tab the reader switched off is folded into Primary, and a
shared mailbox's custom tab into the reader's tab of the same name, at that point too.

Triggers maintain it, for the reason they maintain `binned` (`Version20261226120000`). Each
conversation and each email records what it last added (`thread_count_state`,
`message_count_state`). A write recomputes what the ones it touched add now, from the tables
as they are, and writes the difference:

- `thread_label` and `message_label` fire once per statement for the conversations or emails
  whose labels changed.
- `message_thread` and `message` fire per row on insert, on delete, and on an update that
  moves a count — read state, star, bin, tab, thread or account. A change of tab moves the
  conversation's emails too.
- Since each recompute starts from what is there, the order of the statements in a flush does
  not matter, and recomputing twice changes nothing.
- `TRUNCATE` fires no row trigger, so truncating `message_thread` or `message` empties the
  counters of that level with it.

The difference goes into `mail_count_delta`, which is only ever inserted into, not into
`mail_count` itself (#1309). Updating `mail_count` in place held the account's All Mail and
Unread rows until the writer committed, so every other conversation's change waited for it,
through a whole import flush, and two writers taking the rows in a different order
deadlocked. Readers read the `mail_count_now` view, which adds `mail_count` and the journal
up. `app:mail:fold-counts` runs every minute and moves what is committed from the journal into
`mail_count`. The numbers are right whether it has run or not; it keeps the journal short.

Still counted live, on purpose: the "new" dots, which depend on the clock and are counted
over the conversations that arrived inside the window and were never listed; a collapsed
label tree, which can be any set of labels; and the conversations in Drafts, whose rule reads
the drafts themselves. `app:mail:recount` counts an account again from nothing, for a number
that disagrees with its list.

### Two writers of one conversation take turns

Everything a conversation shows that comes from its emails is kept by the database:
its labels (the union of its emails'), `unread_count`, `last_message_at`, `message_count`,
`attachment_count`, `binned`, and what it adds to the counters (`Version20261227120000`,
#1309). Each of these used to be worked out from what the writer could see. A writer does not
see another writer's changes before they commit, so two changes to one conversation at the
same time went wrong in four ways:

| What | What went wrong |
|---|---|
| Counters | The second writer failed with `duplicate key value violates unique constraint "thread_count_state_pkey"`, or a count drifted from a recount |
| Bin flag | A reply arriving while the conversation was being binned left it binned, with new mail missing from the Inbox |
| Unread count, activity, message and attachment counts | PHP wrote them from the emails it had loaded, so the last writer won: a conversation marked read while a reply arrived could stay read |
| Labels | One request taking a label off one email while another put it on a second left the conversation without the label |

Every recompute now starts by locking the conversation rows it is about to read
(`plmail_lock_threads()`, `FOR NO KEY UPDATE` in id order). A second writer of the same
conversation waits there until the first commits, and then sees what the first wrote. Whoever
recomputes last has seen every committed change, so the stored answer is the answer for what
is there. Writers of different conversations do not wait for each other.

- `plmail_refresh_threads()` recomputes labels, unread count, activity, the two counts and the
  bin flag. It runs when an email arrives, leaves, moves, is read or unread, changes its dates,
  its draft state or its attachments, and when Spam or Trash goes on or off an email.
- Any other label going on or off an email only adds it to or drops it from the conversation,
  under the same lock. Doctrine writes each label of an email as its own statement, so a full
  recompute for each made an arriving email with two labels cost three; measured on the test
  stack, that added 5–8 ms per email, and the narrow version adds about 2.5 ms.
- Its rules are `MessageThread::unreadAmong()`, `lastActivityAmong()` and #268's bin rule,
  written in SQL. PHP still computes the same values, so the request that made a change shows
  it, but what PHP writes is recomputed. A conversation label PHP deletes that an email still
  wears is put back.
- A conversation with no email keeps its labels, its counts and `last_message_at`: nothing is
  left to derive them from. Only its bin flag is worked out.
- The lock is the conversation row and not an advisory lock. An `UPDATE` of `message_thread`
  already holds that row before its triggers run, so an advisory lock taken in a trigger would
  be taken in the opposite order to a recompute that locks first and writes the row second, and
  the two would deadlock. The cost: a label write waits for an open update of the same
  conversation, even one that moves nothing.

## The change log JMAP reads

Every mail mutation writes a row to `jmap_change_log` (`App\Jmap\State\ChangeLog`). The
autoincrement primary key **is** the state token: a client's state for an
`(accountId, objectType)` pair is the highest sequence recorded for it, and `Email/changes`
returns rows with `sequence > sinceState`.

`accountId` is a scalar rather than a `ManyToOne` on purpose — these rows are written from
long-running sync handlers where holding entity references across `flush()` is the documented
footgun.

`App\Jmap\State\StateManager` is the façade, and `record()` **only persists**: it never
flushes, so the log row commits inside the caller's existing unit of work. Two consequences
every caller inherits, and both have bitten:

1. **The ids must already exist**, so a record call belongs after the flush that mints them.
   A message recorded before its insert announces id 0.
2. **Nothing flushes here.** The log rows ride out on the caller's own flush, in the same
   unit of work as the change they describe — so a change that is rolled back takes its
   announcement with it.

`App\Service\Mail\MailChangeRecorder` sits on top because `StateManager`'s entity-free shape
leaves every caller to remember the same two things: which object type the thing it just
wrote is, and that an Email which moved also moved the Thread holding it. Five copies of
that, and the ones that forgot the Thread were not obviously wrong when read. There is
deliberately no method per feature — a draft autosave, an attachment and mail going out are
the same announcement.

Threads are always recorded as *updated*, never created: distinguishing a brand-new thread
from a grown one would mean asking whether every one of its messages is also new, and RFC
8620 §5.2 already requires clients to fetch an id in `updated` that they do not yet hold.

`StateManager` also accumulates the dirty `(account, type)` pairs in memory and
`JmapPushSubscriber` drains them once per request or handler, so a Gmail batch importing 50
messages produces one push notification rather than fifty. See [JMAP](jmap.md).

## Things that bite

**`bodyHtml` and `bodyHtmlSafe` are both real and neither is redundant.** The sanitised copy
is what is rendered; the raw copy is what `StructuredDataEventExtractor` reads, because the
`<script type="application/ld+json">` block it needs is stripped from the safe one — quite
correctly. `BodyHtmlPreservesStructuredDataTest` pins this. Collapsing the two loses
[event extraction](event-extraction.md) from booking confirmations, silently.

**Two transactions that change two conversations in opposite order can still deadlock.**
Each one locks its conversations as its statements reach them, so a Gmail batch that writes
conversations A then B can meet a bulk action writing B then A. PostgreSQL then aborts one of
them with a deadlock error. That error is retryable: the Gmail and bulk handlers retry it, and a
click can be repeated. It is the price of letting writers of different conversations run at the
same time instead of serialising the whole account.

**A count kept by the database is only as right as what the triggers see, and they see
every write — except one that turns them off.** `session_replication_role = replica`, a
`pg_restore --disable-triggers` or an `ALTER TABLE … DISABLE TRIGGER` leaves `mail_count`
behind the mail without an error. Run `app:mail:recount` after any of them; a recount that
changes nothing is the answer that the counts were right.

**Unread follows `Message::$seenAt`, not the IMAP `\Seen` flag.** There is a test named for
it. IMAP keeps flags per copy, and two copies of one email can disagree, so a server's flag is
read as a **change** and never as the truth: `MessageLocation::$serverFlags` is what a copy said
last, and only a copy that now says something else sets the email. The folder listing, the IDLE
line and the arrival of a moved copy are the three places one is read. The last is the easy one
to miss. Another client that marks mail read and then moves it leaves no copy that changed: the
old one is gone and the new one arrives with the flag set. `ImapCopies` compares those two.

**Recording a JMAP change before the flush that mints the id publishes id 0.** This is why
`PostIngestPipeline` announces threads in a second pass rather than inside its loop, and why
`MailChangeRecorder::emailChanged()` takes a nullable thread at all.

**`search_vector` is kept by a trigger, and no PHP reads it.** `plmail_message_search_vector()`
builds it on INSERT and on an UPDATE of the columns it reads. It used to be a generated column,
and changing a generated column's expression rewrote the whole table inside the migration, so
Version20261105120000 made it a plain column. It is mapped `insertable: false, updatable: false`
purely so it stays in the schema; `idx_message_search_vector` is declared as a plain index and
built `USING gin` by the migration, because Doctrine's comparator matches an index on its name
and columns and never looks at the method. Dropping the declaration makes every schema diff ask
to drop the index, and dropping the index turns search into a sequential scan without failing
anything.

**A NULL `search_vector` means "not indexed yet", and the trigger leaves it NULL.** After the
column was rebuilt every row started out NULL. `SearchIndexRebuilder` fills them, newest first,
from `app:search:index-pending` every minute, or all at once from `app:backfill html-body-text`.
It sets the column to an empty vector, which tells the trigger to build it. On any other update
a NULL row stays NULL: a vector built by a flag change would be built before the row's
`body_html_text` was, and would take the row off the rebuild's list for good. Until a row is
reached, full-text does not find it; the substring pass does.

**`body_text` is the plain part the sender sent, and an HTML-only message has none.** Search
reads `body_html_text` in its place: the words of the HTML body (`ReadableBody::htmlWordsOf()`),
stored only where `body_text` does not hold them, and filled by `Message::deriveBodyHtmlText()`
on every flush that changed a body. `search_vector`, the substring pass, the JMAP `body` filter
and the snippets all read it. Filling `body_text` instead would have told the reply quote, JMAP's
text part and the misfiled-body repair about a part the sender never wrote. Code that hands mail
to a model reads `ReadableBody::of()`, not `bodyText`. Mail stored before the column existed gets
it from the same rebuild (#477).

**The `Archive` label is location bookkeeping, not a state.** "Archived" in the domain model
means "carries no Inbox label"; the `Archive` label exists so the location-label invariant
holds for plain IMAP accounts whose server has a physical Archive folder. It is created
hidden and the user can make it visible, which is why an Archive entry may or may not be in
somebody's sidebar.

**A post-ingest step that does real work slows every sync on the install.** The interface
documents "dispatch, do not work" and the pipeline cannot enforce it; the failure is not an
error but a mailbox that gets slower as features are added to a hook that runs on the
connection-holding worker.

**A step that queues without `EnrichmentRouter` puts live mail behind an import.** The routing
table sends every post-ingest message to `enrich`; only the stamp moves a finished account's
mail to `enrich_live`. Dispatch with `$this->router->stampsFor($result)`, and only for
`RecentMailPolicy::recentIds()`.

**A held message nothing releases is mail nobody can see in their inbox.** Its thread has no
category and so is in no tab. That is why the timed release is dispatched before the feature
check in `ClassifyMailStep`, and why a sweep on a different worker backs it up.
