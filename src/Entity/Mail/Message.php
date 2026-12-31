<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\Enum\Crypto\MessageCrypto;
use App\Domain\Enum\Crypto\PlaintextSource;
use App\Domain\Enum\Crypto\SignatureState;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ArrivalPlace;
use App\Domain\Enum\Mail\ImageSize;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Enum\Mail\MessagePriority;
use App\Domain\Enum\Mail\SendFailure;
use App\Domain\Enum\Mail\SyncTrigger;
use App\Domain\Helper\ReadableBody;
use App\Domain\Model\MessageModel;
use App\Entity\Label\Label;
use App\Entity\Rule\MailRule;
use App\Repository\Mail\Message\MessageRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use App\Domain\Trait\TimestampableTrait;
use Doctrine\ORM\Mapping as ORM;
use SortDirection;

// Remote-id uniqueness per account: one row per Gmail/Graph/JMAP message. The
// batch handlers dedup in PHP before inserting, but that check is a read on
// stale data — this is the guard that actually holds when batches overlap
// across runs or retries. Provider id leads the column list so the indexes
// also serve the provider-id lookups (graph by account, gmail by owning user).
#[ORM\UniqueConstraint(name: 'uniq_message_gmail_id_account', columns: ['gmail_id', 'account_id'])]
#[ORM\UniqueConstraint(name: 'uniq_message_graph_id_account', columns: ['graph_id', 'account_id'])]
#[ORM\UniqueConstraint(name: 'uniq_message_jmap_id_account', columns: ['jmap_id', 'account_id'])]
#[ORM\Index(name: 'idx_message_search_vector', columns: ['search_vector'])]
// Partial, and declared here so the mapping and the migration agree: without an
// index of its own on this foreign-key column Doctrine would go on wanting a
// full one, on the largest table in the schema, for a column that is NULL on
// nearly every row. Serves "which mail is in this category" and the SET NULL a
// category's removal performs.
#[ORM\Index(name: 'idx_message_rule_category', columns: ['rule_category_id'], options: ['where' => '(rule_category_id IS NOT NULL)'])]
// The same for the assistant's answer, which Version20261206223000 creates: a
// foreign-key column that is NULL on nearly every row, on the largest table.
#[ORM\Index(name: 'idx_message_ai_category_tab', columns: ['ai_category_tab_id'], options: ['where' => '(ai_category_tab_id IS NOT NULL)'])]
// Which mail a filter filed into a built-in tab, for when it is deleted or changed.
#[ORM\Index(name: 'idx_message_rule_builtin_rule', columns: ['rule_builtin_rule_id'], options: ['where' => '(rule_builtin_rule_id IS NOT NULL)'])]
// The sidebar's unsent-draft warning counts these on every refresh; partial,
// because nearly every row is null here and only the few marked ones matter.
#[ORM\Index(name: 'idx_message_send_failed', columns: ['account_id'], options: ['where' => '(send_failed_at IS NOT NULL)'])]
// Email-level pins and snoozes (#615): a handful of rows each, asked for as a
// set ("which emails are pinned", "which are due to wake").
#[ORM\Index(name: 'idx_message_pinned', columns: ['thread_id'], options: ['where' => '(pinned_at IS NOT NULL)'])]
#[ORM\Index(name: 'idx_message_snoozed_until', columns: ['snoozed_until'], options: ['where' => '(snoozed_until IS NOT NULL)'])]
// Threading reads both of these on every synced message. message_id is looked up
// by value across an account (parent lookup for References threading); the
// provider key is looked up account-scoped, so account trails it the same way
// the provider-id constraints above are ordered.
#[ORM\Index(name: 'idx_message_message_id', columns: ['message_id'])]
#[ORM\Index(name: 'idx_message_sent_by', columns: ['sent_by_id'], options: ['where' => '(sent_by_id IS NOT NULL)'])]
#[ORM\Index(name: 'idx_message_started_by', columns: ['started_by_id'], options: ['where' => '(started_by_id IS NOT NULL)'])]
// The copy matcher's first question when the server names its emails (#415):
// partial, because only Gmail and RFC 8474 servers do, and nearly every row
// is null here.
#[ORM\Index(name: 'idx_message_server_email_id_account', columns: ['server_email_id', 'account_id'], options: ['where' => '(server_email_id IS NOT NULL)'])]
#[ORM\Index(name: 'idx_message_provider_thread_key_account', columns: ['provider_thread_key', 'account_id'])]
// The reaper's only query: rows of one account carrying a vanish mark, oldest
// first. Without it, every poll of every folder sequentially scans the
// account's messages to find the handful that went missing.
#[ORM\Index(name: 'idx_message_vanished', columns: ['account_id', 'vanished_at'])]
// An account's mail by arrival, for the reads bounded by received_at. The
// migration creates it as (account_id, received_at DESC NULLS LAST, id DESC);
// the comparator does not see directions. See Version20260923140200.
#[ORM\Index(name: 'idx_message_account_received_at', columns: ['account_id', 'received_at', 'id'])]
// Email/query's default order, newest first, over the date a client is shown
// (MessageJmapRepository::DATED_AT). The migration creates it as (account_id,
// COALESCE(received_at, sent_at, created_at) DESC NULLS LAST, id DESC); the
// comparator sees neither directions nor the expression, only the two columns.
#[ORM\Index(name: 'idx_message_account_dated_at', columns: ['account_id', 'id'])]
// Admin → Performance's two arrival queries: one account's mail by when the
// provider accepted it. They cannot use the index above, because they no
// longer measure from received_at.
#[ORM\Index(name: 'idx_message_account_accepted_at', columns: ['account_id', 'provider_accepted_at'])]
// What arrived in an account since a workspace was last looked at (#783).
#[ORM\Index(name: 'idx_message_account_created_at', columns: ['account_id', 'created_at'])]
#[ORM\Entity(repositoryClass: MessageRepository::class)]
#[ORM\HasLifecycleCallbacks]
// Partial, and declared so the mapping and the migrations agree. A where clause
// is written the way Postgres prints it back, or every diff rebuilds the index.
#[ORM\Index(name: 'idx_message_ai_categorised', columns: ['ai_categorised_at'], options: ['where' => "(ai_categorised_at IS NOT NULL)"])]
#[ORM\Index(name: 'idx_message_category_held', columns: ['category_held_at'], options: ['where' => "(category_held_at IS NOT NULL)"])]
#[ORM\Index(name: 'idx_message_flags_touched_at', columns: ['flags_touched_at'], options: ['where' => "(flags_touched_at IS NOT NULL)"])]
#[ORM\Index(name: 'idx_message_labels_touched_at', columns: ['labels_touched_at'], options: ['where' => "(labels_touched_at IS NOT NULL)"])]
#[ORM\Index(name: 'idx_message_search_vector_pending', columns: ['id'], options: ['where' => '(search_vector IS NULL)'])]
#[ORM\Index(name: 'idx_message_epoch_ghost', columns: ['id'], options: ['where' => "(received_at < '1971-01-01 00:00:00'::timestamp without time zone)"])]
// Built `USING gin` with gin_trgm_ops by the migration. Declared plain, the same
// trick as idx_calendar_event_remote_instances: the comparator matches an index
// on its name and columns and never looks at the method.
#[ORM\Index(name: 'idx_message_subject_trgm', columns: ['subject'])]
#[ORM\Index(name: 'idx_message_body_text_trgm', columns: ['body_text'])]
#[ORM\Index(name: 'idx_message_body_html_text_trgm', columns: ['body_html_text'])]
#[ORM\Index(name: 'idx_message_from_name_trgm', columns: ['from_name'])]
#[ORM\Index(name: 'idx_message_from_address_trgm', columns: ['from_address'])]
#[ORM\Index(name: 'idx_message_gmail_carrier_account', columns: ['gmail_carrier_account_id'])]
class Message extends MessageModel
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Account $account;

    /**
     * The folder of this email's primary copy — see primaryLocation() — or
     * null where no folder keeps it: Gmail and JMAP mail, and mail whose last
     * copy has gone.
     *
     * Read-only. Where the email is kept is its locations (#415), and they are
     * what changes: addLocation(), moveLocation(), removeLocation(), locate(),
     * fileIn(). This and $imapUid answer "the" folder for the readers that
     * want one.
     */
    public ?Mailbox $mailbox {
        get => $this->primaryLocation()?->mailbox;
    }

    #[ORM\Column(nullable: true, enumType: MessageCategory::class)]
    public ?MessageCategory $category = null;

    /** The primary copy's UID in $mailbox; null where it has none (yet). */
    public ?int $imapUid {
        get => $this->primaryLocation()?->imapUid;
    }

    /**
     * When a folder listing last failed to find this row where it says it is.
     *
     * Not a deletion, and deliberately not one. A UID missing from one listing
     * is evidence: the message may equally have been moved to a folder this
     * sync cycle has not reached yet, and the same absence is what both events
     * look like from the folder being left. So the syncer records the absence
     * and waits.
     *
     * What converts it into a deletion is time plus coverage, never the single
     * listing: VanishedMessageReconciler::reap() removes a row only once every
     * sync-enabled folder in the account has been listed since this instant and
     * none of them produced it. Any listing that does produce it gives the row
     * an address again, and addLocation() clears this back to null.
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $vanishedAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $messageId = null;

    /**
     * The server's own name for this email, where it gives one: Gmail's
     * X-GM-MSGID, or RFC 8474's EMAILID. The same in every folder that keeps
     * the email, which is what makes it the best answer to "is this copy one I
     * have" — see ImapCopies. Null on servers that name nothing (Dovecot
     * 2.3 and 2.4 among them) and on every row stored before #415.
     */
    #[ORM\Column(length: 100, nullable: true)]
    public ?string $serverEmailId = null;

    /**
     * The email's size in octets, as IMAP's RFC822.SIZE counts it.
     *
     * The guard on a Message-ID match (#415). Two copies of one email are the
     * same bytes, so the same size: measured, COPY keeps it. A message you Cc
     * to yourself is not — the delivered copy has gained Received: headers the
     * Sent copy lacks — and so stays a message of its own, as it is today;
     * neither does a list resending under one Message-ID with a new footer.
     * Null on rows stored before #415, which therefore never match: those
     * duplicates are the merge job's, not the sync's to guess at.
     */
    #[ORM\Column(nullable: true)]
    public ?int $rfc822Size = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $gmailId = null;

    #[ORM\Column(length: 512, nullable: true)]
    public ?string $graphId = null;

    /**
     * The JMAP Email id on the account's server.
     *
     * Unlike an IMAP UID it survives moves — RFC 8621 makes an Email's id
     * immutable and the mailboxes it is in a property of it — so one id names
     * the message wherever it is filed, as a Gmail id does. 255 because that
     * is the RFC 8620 ceiling for any JMAP id.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $jmapId = null;

    /**
     * Gmail threadId / Graph conversationId / JMAP threadId, carried from the
     * sync payload so the threader can group without a second API call. Null
     * for IMAP.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $providerThreadKey = null;

    /**
     * Threaded by its headers, not by $providerThreadKey (#676).
     *
     * Mail plMail sent is placed when it is written, in the conversation it
     * answers. Gmail may file its copy in a thread of its own: an encrypted
     * reply goes out over SMTP as "...", and Gmail groups SMTP mail only when
     * the subject matches. The sync merges that copy onto the row, which then
     * carries the id of a thread its conversation is not keyed by, and the
     * answers Gmail files there find the conversation through it (see
     * MessageThreader::providerThread()).
     *
     * Recorded, because nothing else on the row says so once its thread is
     * gone. The rethread backfill throws every thread away and threads each
     * message again; by its provider key, this row would have started a
     * conversation of its own, and taken the answers with it.
     *
     * Set where a sync merges a provider's copy onto a row whose conversation
     * is keyed otherwise, and by Version20261119120000 on the rows that were
     * already so. Never cleared: the placement it records does not change.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $placedByHeaders = false;

    /**
     * @var list<string>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $gmailLabelIds = null;

    /**
     * The Outlook categories this message had on Exchange the last time
     * plMail and Exchange agreed: as imported, or as plMail last pushed them
     * (#221 step 4). Null on rows stored before this existed: not known.
     *
     * A mirror, read only to tell a change made in Outlook from one plMail
     * made itself — the same job Message::$flags does for IMAP keywords. The
     * labels are the truth; this says what Exchange was last seen to hold.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $graphCategories = null;
    /**
     * @var array<string,string|list<string>>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $headers = null;
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $subject = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $fromAddress = null;

    /**
     * The person who wrote and sent this from plMail (#1004), apart from the
     * address in From: on a shared mailbox the two differ. Checked again when
     * the send runs (MessageSendService), so a writer who lost the right since
     * is refused. Null for mail that came in, and for drafts written before
     * this was recorded, which are their account owner's.
     */
    #[ORM\ManyToOne(targetEntity: \App\Entity\User\User::class)]
    #[ORM\JoinColumn(name: 'sent_by_id', nullable: true, onDelete: 'SET NULL')]
    public ?\App\Entity\User\User $sentBy = null;

    /**
     * The person who first saved this draft (#1050). $sentBy is whoever saved
     * it last — on a shared mailbox's draft the two can differ, and the
     * members see both. Set once, by DraftPersister.
     */
    #[ORM\ManyToOne(targetEntity: \App\Entity\User\User::class)]
    #[ORM\JoinColumn(name: 'started_by_id', nullable: true, onDelete: 'SET NULL')]
    public ?\App\Entity\User\User $startedBy = null;

    /**
     * Whether $sentBy went in `Sender:` with the mailbox in `From:` (#1004),
     * rather than sending as the mailbox. Recorded when the send is built,
     * for the "Answered by" line members see (#1050).
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $sentOnBehalf = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $fromName = null;

    #[ORM\Column(nullable: true)]
    public ?array $toAddresses = null;

    #[ORM\Column(nullable: true)]
    public ?array $ccAddresses = null;

    #[ORM\Column(nullable: true)]
    public ?array $bccAddresses = null;

    /**
     * Where replies go when not to From (#1237), written as the Reply-To header
     * on send. Mail that came in keeps its own in $headers.
     *
     * @var list<array{name: ?string, address: string}>|null
     */
    #[ORM\Column(nullable: true)]
    public ?array $replyToAddresses = null;



    /**
     * When the message went out (for received mail, when it arrived).
     *
     * An unsent draft has none, however it came to be here: the editor, the
     * send queue and the thread all read "has a sentAt" as "has gone out". So
     * a sync builder must leave it null for a draft, or a draft written in
     * another client is listed and then refused (404) by the editor.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $sentAt = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $receivedAt = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $seenAt = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $starredAt = null;

    /**
     * When this one email was pinned, as opposed to its conversation (#615).
     *
     * A pin lives where it was made. Pinned from the list of emails, it is
     * this email's, and only this email goes to the top of that list; pinned
     * from the list of conversations, it is MessageThread::$pinnedAt. Each view
     * reads both: a conversation with a pinned email in it is pinned in the
     * conversation list, and a pinned conversation puts its newest received
     * email at the top of the email list. Switching between the two views
     * therefore loses nothing.
     *
     * Write it through ThreadPinService, which also knows that taking a pin
     * off takes off every pin that put the row there.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $pinnedAt = null;

    /** When this email's own pin runs out; see MessageThread::$pinnedUntil. */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $pinnedUntil = null;

    /**
     * When this one email comes back, if it was snoozed on its own (#615).
     *
     * Snoozing is labels — Inbox off, Snoozed on — on each email it covers, so
     * snoozing one email of a conversation was always expressible; what was
     * missing is a wake time that is not the conversation's. A conversation
     * snoozed as a whole keeps using MessageThread::$snoozedUntil.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $snoozedUntil = null;

    /**
     * When a local flag change was made that the provider has not confirmed.
     *
     * Null is the resting state and means "the two sides agree, as far as
     * anybody here knows". A value means a flag mutation happened locally and
     * an outbound job is queued or in flight to carry it to the server.
     *
     * It exists because inbound flag sync reads the server's flags back, and
     * the server's answer is *stale by construction* for exactly as long as
     * that job takes: the user marks a message read, the row changes first
     * because the database is the source of truth, and until the job lands the
     * server still says unread. An inbound pass that believed it would revert
     * the user, queue another outbound job to undo the revert, and flap.
     *
     * So this is written by LabelChangePropagator — the one place an outbound
     * flag op is queued, for every provider — and cleared when that op reports
     * success, or when a pass finds the server already agreeing. Inbound
     * declines to touch a row while it is set. See ImapFlagReconciler for the
     * grace window that stops a job lost forever from freezing a row's flags
     * against the server permanently.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $flagsTouchedAt = null;

    /**
     * When a local label change — archive, trash, spam, restore, a label put
     * on or taken off — was queued for Gmail and not yet confirmed (#810).
     *
     * $flagsTouchedAt's counterpart, for the same race. Gmail re-reads a
     * message whenever its history says it changed, on a worker of its own,
     * and nothing orders that re-read after the batchModify carrying the local
     * change: opening a conversation and trashing it at once let the re-read
     * the opening's push asked for land in between, write Gmail's still-old
     * labels back, and put the conversation in the Inbox until the next push.
     *
     * Written by LabelChangePropagator where the Gmail job is queued; cleared
     * by ApplyGmailLabelsHandler when batchModify succeeds, or by a re-read
     * that finds Gmail already agreeing. While set, a re-read keeps the row's
     * own labels (SyncGmailMessageBatchHandler::enrichExisting), and after
     * ThreadStatusUpdater::PENDING_GRACE_MINUTES it stops: a change that never
     * arrived is not to freeze the row against Gmail for good.
     *
     * Separate from $flagsTouchedAt because the two settle separately — a read
     * in flight is no reason to distrust Gmail about a label, nor the reverse.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $labelsTouchedAt = null;

    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $inReplyTo = [];

    #[ORM\Column(name: 'thread_references', type: 'json', nullable: true)]
    public ?array $references = [];

    #[ORM\Column(nullable: true)]
    public ?int $size = null;

    #[ORM\Column]
    public ?bool $hasAttachments = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $syncedAt = null;

    /**
     * Path (relative to the project root) of the original RFC822 bytes.
     *
     * Null means "not stored yet", not "unavailable": for Gmail and Graph the
     * bytes are fetched on first access and this is filled in then. Plain-IMAP
     * messages get it written during sync, where the raw message is already in
     * hand.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $rawPath = null;

    #[ORM\Column]
    public array $flags = [];

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $bodyText = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $bodyHtml = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $bodyHtmlSafe = null;

    /**
     * The words of the HTML body, for the code that searches mail: what is
     * left of it with the markup, the stylesheet and the comments taken away.
     * Only where bodyText does not already hold them — a message sent as HTML
     * alone, and a Graph message, whose bodyText is a 255-character preview.
     * Null for everything else, so mail with a plain part costs nothing here.
     * See ReadableBody::htmlWordsOf().
     *
     * A COLUMN OF ITS OWN, AND NOT bodyText FILLED IN. That was the obvious fix
     * (#477) and it would have worked for search, but bodyText means "the plain
     * part the sender sent", and code reads it that way: the reply quotes it,
     * JMAP offers it as the text part, the category report records whether
     * there was one, and the misfiled-body repair looks for mail whose text
     * part went missing by finding it empty. Every one of those would have been
     * told something the sender never wrote.
     *
     * Kept by deriveBodyHtmlText() on every flush that changed a body, so no
     * builder can forget it: there are five of them (IMAP, Gmail, Graph, JMAP
     * import, decrypted mail) and the lazy body loads besides. Mail stored
     * before the column existed is filled by SearchIndexRebuilder, on its own
     * from the schedule.
     *
     * search_vector's trigger reads it in place of body_text when it is set,
     * and so do the substring passes and the snippets.
     */
    #[ORM\Column(name: 'body_html_text', type: Types::TEXT, nullable: true)]
    public private(set) ?string $bodyHtmlText = null;

    /**
     * The line under the subject in the list, as MessageSnippet made it the
     * last time this message was the newest of a listed row. Null until then.
     *
     * Kept because making it is the most expensive thing a list does. The
     * preview is cut from the sanitised HTML — parsed, the quoted history
     * taken off, flattened — and a newsletter is 30 to 100 KB of it: 1.5 to 4
     * ms a row on a laptop and four or five times that on the NAS plMail runs
     * on, so a page of promotions spent a fifth of a second making fifty lines
     * it had made on the previous click, and fetched megabytes of body to do
     * it. ThreadRows reads this column instead and fills it on a miss.
     *
     * Forgotten by deriveBodyHtmlText() when a body changes — the same hook
     * the words above are kept by, for the same reason: no builder can then
     * forget it. See previewKey for what else makes a stored line stale.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $preview = null;

    /**
     * Which preview was stored: MessageSnippet::keyFor(), the version of the
     * rules it was made by and whether bulk-mail chrome was skipped, which the
     * message's category decides. A line made under other rules, or before
     * the message was re-sorted into or out of a bulk category, does not match
     * and is made again.
     */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    public private(set) ?int $previewKey = null;

    /**
     * The OpenPGP or S/MIME wrapping the message arrived in, or null for plain
     * mail. Set by each provider's builder before the row is first written —
     * an encrypted message's body is blanked there, because search_vector is
     * built from body_text on insert and would otherwise index ciphertext.
     * See App\Service\Crypto\MessageCryptoDetector.
     */
    #[ORM\Column(length: 32, nullable: true, enumType: MessageCrypto::class)]
    public ?MessageCrypto $crypto = null;

    /**
     * What checking the signature found, once it has been checked; null for an
     * unsigned message and for one whose check has not run yet. Checked in the
     * background after ingest — see App\Service\Crypto\SignatureVerifier.
     */
    #[ORM\Column(name: 'signature_state', length: 16, nullable: true, enumType: SignatureState::class)]
    public ?SignatureState $signatureState = null;

    /**
     * Who signed it, as the signature itself says: the address on an S/MIME
     * certificate, the fingerprint (or key id, when that is all there is) of
     * a PGP key. What the page shows next to the lock.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $signer = null;

    /**
     * Whether the receiving server said this message really comes from the
     * domain in its From line (SenderAuthentication) — true, or null for
     * anything else: a failure, no believed verdict, or mail that arrived
     * before this was recorded.
     *
     * Stored, not worked out when the row is drawn, because the list does not
     * load headers (ThreadRows reads a handful of columns) and the answer is
     * what decides whether a BIMI logo may be shown (#639): a logo is a claim
     * about who sent the mail, and a forged From line must not borrow it.
     * Only true is written, so mail that does not pass costs no write.
     */
    #[ORM\Column(name: 'sender_verified', nullable: true)]
    public ?bool $senderVerified = null;

    /**
     * A draft written to be encrypted keeps no body here: the browser seals
     * what was typed to the person's own key, and the sealed copy is kept in
     * SealedMessageStorage. bodyText and bodyHtml stay empty, so nothing the
     * server indexes, summarises or hands a JMAP client ever held it. See
     * App\Service\Crypto\SealedDrafts.
     */
    #[ORM\Column(name: 'sealed_draft', options: ['default' => false])]
    public bool $sealedDraft = false;

    /**
     * Where the readable body of an encrypted message came from, if it has
     * one: a browser that decrypted it, for an account that keeps decrypted
     * mail on the server (App\Service\Crypto\DecryptedMail). None for every
     * other message, encrypted or not.
     */
    #[ORM\Column(name: 'plaintext_source', length: 8, enumType: PlaintextSource::class, options: ['default' => 'none'])]
    public PlaintextSource $plaintextSource = PlaintextSource::None;

    /**
     * The message the browser built to be sent, when it built one — encrypted,
     * signed, or plain mail from a sealed draft — and what it was built for:
     *
     *   kind         encrypted | signed | plain
     *   recipients   every To, Cc and Bcc address, lower-cased and sorted
     *   fingerprints the recipients' keys it was encrypted to (encrypted only)
     *
     * The bytes themselves are in SealedMessageStorage. Null for mail the
     * server builds itself, which is still most of it. Checked once more by
     * App\Service\Crypto\SealGuard before anything goes out.
     *
     * @var array{kind: string, recipients: list<string>, fingerprints: list<string>}|null
     */
    #[ORM\Column(name: 'outgoing_seal', type: Types::JSON, nullable: true)]
    public ?array $outgoingSeal = null;

    /**
     * @var Collection<int, MessagePart>
     */
    #[ORM\OneToMany(targetEntity: MessagePart::class, mappedBy: 'message', cascade: ['persist'])]
    public private(set) Collection $messageParts;

    /**
     * Every place a server keeps this email — see MessageLocation.
     *
     * Added and removed by the sync (addLocation(), removeLocation()). One of
     * them is the primary, which $mailbox / $imapUid name — see
     * primaryLocation(). In the order they were added, which is what makes
     * "the first" mean the same thing on every load.
     *
     * @var Collection<int, MessageLocation>
     */
    #[ORM\OneToMany(targetEntity: MessageLocation::class, mappedBy: 'message', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => SortDirection::Ascending])]
    public private(set) Collection $locations;

    /**
     * The three bodies and the Graph id as bodyHtmlText was last derived from
     * them. A flush touches
     * every managed message, and taking the markup off a 100 KB newsletter
     * each time to find it unchanged would make a sync pay for every message
     * it holds. Compared with ===, which for the very string that was read is
     * a pointer comparison and not a scan. Taken on load, so mail stored
     * before the column existed is left to the backfill rather than rewritten
     * by whatever happens to flush it. Not mapped.
     *
     * @var array{?string, ?string, ?string, ?string}|null
     */
    private ?array $bodyHtmlTextFrom = null;

    #[ORM\ManyToOne(inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?MessageThread $thread = null;

    /**
     * The only field here that is not public, and deliberately: Postgres writes
     * it, PHP never does, and no caller reads it either — the searches that use
     * it match on the column in SQL. It exists so the column is part of the
     * mapping and stays in the schema.
     *
     * Kept by a trigger (plmail_message_search_vector(), Version20261105120000),
     * not generated any more: changing a generated column's expression rewrote
     * the whole table inside the migration. NULL means "not indexed yet", and
     * SearchIndexRebuilder is what fills those, newest first; the trigger
     * leaves a NULL row alone until it does. The columnDefinition is only for
     * a schema built from the mapping, which has no trigger: the comparator
     * does not read it.
     */
    #[ORM\Column(
        name: 'search_vector',
        type: Types::TEXT,
        nullable: true,
        insertable: false,
        updatable: false,
        columnDefinition: 'tsvector DEFAULT NULL',
    )]
    private ?string $searchVector = null;

    #[ORM\Column]
    public bool $cancelled = false;

    /**
     * When SendMessageHandler took ownership of this message — the condition an
     * undo cannot lose a race to.
     *
     * `cancelled` on its own could not do this job, and the bug that proves it
     * was reproducible: the handler READ the flag and then sent, so an undo
     * whose UPDATE committed in between — anywhere in the few hundred
     * milliseconds around the DelayStamp expiring — was simply overwritten by
     * events. The mail went out, the row was left with `cancelled = true` AND
     * `sent_at` set, and the composer had already told the user "cancelled".
     * A flag one side reads and the other side writes has no winner; it only
     * has an order, and neither side could see what the order had been.
     *
     * This column makes the decision a single atomic statement instead. The
     * handler claims with `UPDATE … WHERE send_claimed_at IS NULL AND cancelled
     * = false AND sent_at IS NULL`, the cancel claims with `UPDATE … WHERE
     * send_claimed_at IS NULL AND sent_at IS NULL`, and Postgres decides which
     * one matched a row. Both sides then KNOW whether they won, which is what
     * lets undo() answer honestly rather than confirming a cancellation that
     * did not happen.
     *
     * Released again when a send fails, so the messenger retry — and any later
     * resubmission — can claim it afresh. A claim is "the handler has this
     * message right now", never "this message was sent"; sentAt is still the
     * only thing that means it left.
     */
    #[ORM\Column(name: 'send_claimed_at', nullable: true)]
    public ?DateTimeImmutable $sendClaimedAt = null;

    /**
     * When an accepted EmailSubmission is due to leave, and the marker that
     * says one exists at all.
     *
     * A submission has no table of its own — its id IS the Email id — so
     * everything `EmailSubmission/get` reports has to be reconstructible from
     * this row. Before this column there was nothing to reconstruct a *held*
     * submission from: the release time existed only in the create response,
     * and a client that lost it had no way to ask again, which forced every
     * client to keep its schedules device-local. get answered notFound for the
     * whole hold and then "final", so a scheduled send was invisible for the
     * hours it mattered most.
     *
     * Set for every accepted submission, not only for held ones. It is what
     * distinguishes "submitted, not gone yet" from "a draft nobody ever sent",
     * and those two must not share an answer — an immediate submission is
     * genuinely pending for as long as the worker takes.
     *
     * Deliberately NOT the same thing as sentAt, and named so the two cannot be
     * confused at a glance: this is when it may leave, sentAt is when it did.
     * The two differ by the queue delay even on an immediate send, and for a
     * hold they differ by up to thirty days.
     */
    #[ORM\Column(name: 'submission_send_at', nullable: true)]
    public ?DateTimeImmutable $submissionSendAt = null;

    /**
     * When a submission was cancelled, and the reason `undoStatus: "canceled"`
     * can be reported at all.
     *
     * `cancelled` above cannot answer this: it is a one-shot flag that
     * SendMessageHandler CLEARS when the envelope it belongs to comes due —
     * deliberately, because the web composer's send path does not clear it and
     * a leftover flag would swallow the next genuine send. So five minutes
     * after a cancelled hold fires, `cancelled` is false again and the fact
     * that anything was cancelled has been erased. This column is the durable
     * half, and it is only ever written by EmailSubmission/set.
     *
     * Cleared when the same draft is submitted again, so a re-submission is
     * pending rather than eternally canceled.
     */
    #[ORM\Column(name: 'submission_cancelled_at', nullable: true)]
    public ?DateTimeImmutable $submissionCancelledAt = null;

    /**
     * When the last send of this draft finally failed, or null — the warning
     * the Drafts list and the sidebar show (#125).
     *
     * Final means after the retries: a send that is still being retried has
     * no warning yet, and a refusal or a lost answer that cannot be checked
     * has one at once. Cleared when the draft is claimed for another send, so
     * a second attempt starts clean, and when a send succeeds. Editing the
     * draft leaves it: the mail has still not gone.
     *
     * Written by a bulk update in MessageRepository, never through the entity:
     * it is written on the way out of a failed send, after the entity manager
     * has been cleared of whatever the attempt left half-done.
     */
    #[ORM\Column(name: 'send_failed_at', nullable: true)]
    public ?DateTimeImmutable $sendFailedAt = null;

    /** Why it failed — see SendFailure. Set and cleared with sendFailedAt. */
    #[ORM\Column(name: 'send_failure', length: 20, nullable: true, enumType: SendFailure::class)]
    public ?SendFailure $sendFailure = null;

    /**
     * The size the person chose for this draft's images, or null to send them
     * as they are (#502). The scaling itself is done by the browser, part by
     * part (DraftAttachmentService::replaceWithScaled()); this is what the
     * compose window's Image size row shows when the draft is opened again,
     * and what an image added later is scaled to.
     */
    #[ORM\Column(name: 'image_size', length: 8, nullable: true, enumType: ImageSize::class)]
    public ?ImageSize $imageSize = null;

    /**
     * With imageSize Custom, the longest side the person set in the Adjust
     * panel, or 0 for "keep each photo's own size, only compress it". Null
     * for every other choice. See DraftAttachmentService::chooseImageSize().
     */
    #[ORM\Column(name: 'image_edge', type: Types::SMALLINT, nullable: true)]
    public ?int $imageEdge = null;

    /** With imageSize Custom, the JPEG and WebP quality, 40 to 100. Null otherwise. */
    #[ORM\Column(name: 'image_quality', type: Types::SMALLINT, nullable: true)]
    public ?int $imageQuality = null;

    /**
     * When this send began waiting out a passing failure — the start of the
     * two minutes a send may spend being retried. See SendMessageHandler.
     *
     * Kept across attempts, which is the point: the claim is released between
     * them, and the wait has to be measured from the first. Cleared when the
     * send succeeds or finally fails, so the next send gets its own two minutes.
     */
    #[ORM\Column(name: 'send_retrying_since', nullable: true)]
    public ?DateTimeImmutable $sendRetryingSince = null;

    /**
     * When an attempt lost its answer: the provider may have the mail. The
     * next attempt looks for it in Sent before sending again, and clears this
     * either way. See SendOutcomeUnknownException.
     */
    #[ORM\Column(name: 'send_unconfirmed_at', nullable: true)]
    public ?DateTimeImmutable $sendUnconfirmedAt = null;

    /**
     * How urgent this message claims to be, or null if nobody said.
     *
     * Written from the composer's more-options menu on the way out, where
     * MessageSendService::buildEmail() turns it into the two headers that
     * express it. Nullable on purpose — see MessagePriority for why an absent
     * value and an explicit Normal are kept apart.
     */
    #[ORM\Column(name: 'priority', length: 10, nullable: true, enumType: MessagePriority::class)]
    public ?MessagePriority $priority = null;

    /**
     * That a read receipt was asked for — in either direction.
     *
     * One column for both because it is one fact stated from two sides. On an
     * outgoing message it is the composer saying "tell me when this is read",
     * and buildEmail() turns it into Disposition-Notification-To. On an
     * incoming one it is ReadReceiptStep recording that the sender asked, so
     * the read path does not have to re-parse the header bag every time a
     * mailbox is opened — which is the whole reason detection happens at
     * ingest.
     *
     * Nullable rather than defaulted false so the backfill of existing rows is
     * a no-op and "never examined" stays distinguishable from "examined, no
     * request". Read it through Message::wantsReadReceipt().
     */
    #[ORM\Column(name: 'read_receipt_requested', nullable: true)]
    public ?bool $readReceiptRequested = null;

    /**
     * The emoji, when this message is a reaction (#1151) — a Gmail one coming
     * in, or one this user sent. See EmailReaction for the format.
     *
     * Read once, at ingest, from the part that says it, and kept here rather
     * than looked up again: the conversation view hides every reaction whose
     * message is in the conversation, and asking that of the parts on every
     * open would be a blob read per message. The message it reacts to is not
     * stored — it is the one its In-Reply-To names, in the same conversation,
     * found where it is drawn (ConversationReactions). A target that is not
     * there leaves the reaction an ordinary message, as Gmail does.
     */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $reaction = null;

    /**
     * When the other end read a message WE sent, per an MDN that came back.
     *
     * The payoff half of the feature. Requesting a receipt and then having
     * nowhere to show the answer would make the request a header nobody ever
     * sees the effect of; this is what the sent message renders as "Read at …".
     *
     * Only ever written by ReadReceiptCorrelator, from an inbound
     * multipart/report whose Original-Message-ID matches this row's messageId.
     * Deliberately not the same field as seenAt: seenAt is when *this* mailbox
     * read the message, and for a sent message that is always "immediately, by
     * the person who sent it".
     */
    #[ORM\Column(name: 'read_receipt_at', nullable: true)]
    public ?DateTimeImmutable $readReceiptAt = null;

    /**
     * When a message WE sent came back undelivered, per a DSN from an MTA.
     *
     * The unhappy twin of $readReceiptAt, and the more important of the two: a
     * read receipt not arriving means nothing much, but a bounce not surfacing
     * means the user believes they have written to someone they have not. The
     * bounce lands in the Inbox as a message titled "Undelivered Mail Returned
     * to Sender" whose body is an SMTP transcript, and the sent message it is
     * about says "Sent" — which is, at that point, a lie.
     *
     * Only ever written by BounceCorrelator, and only for `Action: failed`.
     * A DSN that says `delayed` is a message still in flight and must not set
     * this; a `delivered` DSN is good news and sets nothing at all.
     */
    #[ORM\Column(name: 'bounced_at', nullable: true)]
    public ?DateTimeImmutable $bouncedAt = null;

    /**
     * The RFC 3463 status the reporting MTA gave, verbatim — "5.1.1", "4.4.7".
     *
     * Stored as the server said it rather than as a boolean "permanent", so
     * that the class digit stays readable and plMail never has to be the one
     * deciding a failure is final. 5.x.x is permanent by the RFC's own
     * definition; anything else is the server hedging, and so do we.
     */
    #[ORM\Column(name: 'bounce_status', length: 16, nullable: true)]
    public ?string $bounceStatus = null;

    /**
     * Which recipient failed, when the message went to more than one.
     *
     * A mail to five people that bounces for one is not an undelivered
     * message, and rendering it as one would be worse than silence. This is
     * what lets the sent message say "not delivered to bob@…" instead.
     */
    #[ORM\Column(name: 'bounce_recipient', length: 320, nullable: true)]
    public ?string $bounceRecipient = null;

    /**
     * The Diagnostic-Code text, which is the only part of a DSN written for a
     * person: "550 mailbox unavailable", "552 quota exceeded".
     *
     * Kept because the difference between "that address does not exist" and
     * "their mailbox is full" is the difference between fixing a typo and
     * trying again tomorrow, and no status code carries it.
     */
    #[ORM\Column(name: 'bounce_diagnostic', type: 'text', nullable: true)]
    public ?string $bounceDiagnostic = null;

    /**
     * What a language model thought this message was, if one was ever asked.
     *
     * A SECOND OPINION, STORED SEPARATELY FROM THE DECISION
     * ────────────────────────────────────────────────────
     * Deliberately not written into $category. The category is what the
     * deterministic rules produced, it is what every list query filters on, and
     * it must stay explicable without reaching for a machine that may since
     * have been switched off. Overwriting it would make a tab's contents depend
     * on which model happened to be installed the week the mail arrived, with
     * nothing on the row to say so.
     *
     * So this sits beside it and is consulted only where the rules had nothing
     * to say — see MessageCategorizer::explain(). Turning the feature off makes
     * every message fall straight back to the rules, with no re-processing and
     * no column to clean up.
     */
    #[ORM\Column(name: 'ai_category', enumType: MessageCategory::class, nullable: true)]
    public ?MessageCategory $aiCategory = null;
    /**
     * The tab the ASSISTANT chose, when tabs were described to it.
     *
     * ALONGSIDE $aiCategory AND NOT INSTEAD OF IT. That one is the model's
     * answer in the five Gmail words, and it is what the header cascade and the
     * re-sort compare against; this one is an answer in the reader's own tabs,
     * which is what a described tab set makes possible. Both are stored: the
     * first is the fallback when the tab it named has since been deleted, and
     * the comparison in the message panel still has something to say.
     *
     * ITS OWN COLUMN, NOT $ruleCategory. A filter the reader wrote outranks a
     * model's guess (RuleCategoryFiler says so), so the two must not share a
     * field: the thread resolution prefers the filter's id and falls back to
     * this one — but only while $aiTabDecides says it may.
     *
     * THE RAW ANSWER, KEPT WHETHER OR NOT IT COUNTS. Whether it counts is the
     * cascade's question and changes with the reader's settings; see
     * $aiTabDecides.
     *
     * ON DELETE SET NULL: deleting the tab un-files the mail, which is what a
     * deleted tab means.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'ai_category_tab_id', nullable: true, onDelete: 'SET NULL')]
    public ?InboxCategory $aiCategoryTab = null;

    /**
     * Whether $aiCategoryTab is where this message is filed, as of the last
     * time the categorizer ran on it.
     *
     * WITHOUT THIS THE ASSISTANT'S TAB OUTRANKED EVERYTHING. $aiCategory goes
     * through the cascade, which lets a filter, Gmail's own label, a person the
     * reader writes to and the choice to sort by rules all win over the model.
     * A tab of the reader's own has no MessageCategory to put through it, so it
     * went straight to the thread and beat every one of them.
     *
     * Written only by MessageCategorizer::file(), beside $category and at every
     * place $category is recomputed, so changing a setting re-decides it as the
     * re-sort that setting queues reaches each message. A flag rather than
     * clearing the answer: switching back to the assistant must not need the
     * whole mailbox asked again.
     */
    #[ORM\Column(name: 'ai_tab_decides', options: ['default' => false])]
    public bool $aiTabDecides = false;

    /**
     * The category a FILTER filed this message under, when it is one the
     * reader made themselves.
     *
     * A THIRD OPINION, AND THE REASON IT IS ITS OWN COLUMN
     * ────────────────────────────────────────────────────
     * Not written into $category, for the reason $aiCategory is not, and for a
     * sharper one besides. $category is a pure function of persisted data that
     * five writers recompute — arrival, the backfill, the re-sort a settings
     * change triggers, the assistant's release, Gmail enrichment — and every one
     * of them overwrites it. A filter's verdict written there would be erased by
     * the next re-sort. Here nothing recomputes it: only a filter's action
     * writes it, and only removing the category clears it.
     *
     * $category keeps the built-in the rules decided, which is also what a JMAP
     * client is served: its tab vocabulary is closed, so a message filed in a
     * tab of the reader's own still reads as the built-in it would have been in.
     *
     * ON DELETE SET NULL: removing the category un-files its mail in the
     * database, with no sweep for the application to forget.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'rule_category_id', nullable: true, onDelete: 'SET NULL')]
    public ?InboxCategory $ruleCategory = null;

    /**
     * The tab of the reader's own this message is filed in: the filter's, else
     * the assistant's while it is allowed to decide.
     *
     * The one PHP statement of that precedence. MessageThreadCategoryRepository
     * says the same thing in SQL, and the two must agree.
     */
    public function filedTab(): ?InboxCategory
    {
        return $this->ruleCategory ?? (true === $this->aiTabDecides ? $this->aiCategoryTab : null);
    }

    /**
     * The BUILT-IN tab a filter filed this message under — "Amazon goes to
     * Notifications".
     *
     * Its own column for the reason $ruleCategory is: $category is recomputed
     * by five writers, and a filter's verdict written there alone would be
     * erased by the next re-sort. Unlike $ruleCategory it is not a second
     * answer beside $category but an input to it: MessageCategorizer reads it
     * first, so every one of those writers arrives at the filter's answer by
     * itself, and $category — the column every tab query and JMAP read — goes
     * on holding the built-in the message is in.
     *
     * Only a filter's action writes it. Filing under a tab of the reader's own
     * leaves it be: $ruleCategory wins the tab, and this is still the built-in
     * underneath it.
     *
     * Undone with the filter: deleting it, or changing it to file somewhere
     * else, clears this and $ruleBuiltinRule and re-sorts the mail
     * (RuleBuiltinTabReleaser). A built-in tab cannot be removed the way one
     * of the reader's own can, so without that a filter written too broadly
     * would hold its mail in the tab for good.
     */
    #[ORM\Column(name: 'rule_builtin_category', enumType: MessageCategory::class, nullable: true)]
    public ?MessageCategory $ruleBuiltinCategory = null;

    /**
     * The filter that chose $ruleBuiltinCategory, so that deleting or changing
     * it can let go of exactly the mail it filed.
     *
     * ON DELETE SET NULL only as the database's last word: every way the
     * application deletes a filter releases its mail first, while this column
     * still says which mail that is.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'rule_builtin_rule_id', nullable: true, onDelete: 'SET NULL')]
    public ?MailRule $ruleBuiltinRule = null;

    /**
     * The Gmail account that can act on this message, when it is not this
     * message's own account.
     *
     * GMAILIFY PUTS A GMAIL IDENTITY ON AN IMAP ROW
     * ─────────────────────────────────────────────
     * Google can fetch another mailbox into Gmail. With both connected here,
     * every message arrives twice, and SyncGmailMessageBatchHandler merges the
     * pair rather than skipping one: the IMAP row keeps its location and its
     * flags and gains what the Gmail copy knows — $gmailId, $gmailLabelIds,
     * the translated labels. See that handler's "Gmailify dedup" block.
     *
     * So a row can carry a Gmail id while belonging to an account that has no
     * way of talking to Gmail. Every push asked the row's OWN account whether
     * it was a Gmail account, got no, and dropped the change — archive, trash,
     * restore, star, mark-read and every label change alike, applied locally
     * and never anywhere Google could see. This column is what the push asks
     * instead.
     *
     * Null on the ordinary rows, which is nearly all of them: a native Gmail
     * message needs no carrier because its own account is one, and a message
     * with no Gmail identity has nothing to carry.
     *
     * ON DELETE SET NULL — disconnecting the Gmail account must not take the
     * IMAP mailbox's mail with it. The row simply stops being pushed to Gmail,
     * which is right, because there is no longer an account that could.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'gmail_carrier_account_id', nullable: true, onDelete: 'SET NULL')]
    public ?Account $gmailCarrierAccount = null;

    /**
     * The account to ask Gmail about this message as, or null when none can.
     *
     * A Gmail id means something to the one mailbox that issued it. That is
     * the carrier's where there is one, and only then the message's own
     * account's: the own account can be a Gmail account too, and the id is not
     * its mailbox's. Whatever calls Gmail with $gmailId asks here. Reading
     * $account instead left mail deleted for good in Gmail, and the attachments
     * of mail Gmail collected could not be opened (#844).
     *
     * Either is refused unless it is a Gmail account. Disconnecting the carrier
     * sets it null and leaves the Gmail id, so the own account may be one with
     * no Google grant; and an account can be signed in again as something else.
     * Sending a Gmail id to whatever it is now is worse than not sending it.
     */
    public ?Account $gmailApiAccount {
        get {
            $account = $this->gmailCarrierAccount ?? $this->account;

            return true === $account->isGmail() ? $account : null;
        }
    }

    /**
     * When the model was first asked — not when it answered usefully, and not
     * when "Sort recent mail again" asked once more: the hold statistics compare
     * this with $categoryReleasedAt.
     *
     * Set even when the answer was unusable, because "asked and got nothing"
     * and "never asked" need to be distinguishable or a backfill would retry
     * the same unanswerable message on every pass forever. Not set when the
     * host could not be reached (timeout, refused connection, 401, 403, 408,
     * 429 or a 5xx): nothing was asked, and the catch-up sweep offers the
     * message again. See ClassifyMailHandler::hostUnreachable().
     */
    #[ORM\Column(name: 'ai_categorised_at', nullable: true)]
    public ?DateTimeImmutable $aiCategorisedAt = null;

    /**
     * When this message was kept out of the inbox tabs to wait for the model.
     *
     * THE PROBLEM IT ANSWERS: mail arrived, was filed by the rules, appeared
     * under Primary, and a few seconds later moved to Promotions when the
     * assistant answered. Somebody watching their inbox saw mail jump. Where
     * the assistant is the one deciding, the rules' answer is a guess that is
     * about to be replaced, and showing the guess is worse than showing
     * nothing for the seconds the real answer takes.
     *
     * So the message is HELD: its thread is given no category, which is how
     * every tab query already says "not in any tab", until the verdict is in
     * or the wait runs out. See App\Service\Mail\ClassificationHold for when
     * this is set and ClassifyMailHandler for what clears it.
     *
     * `category` beside it is still written, with the rules' answer. That is
     * the fallback a release without a verdict files the mail under, and it is
     * why a held message is never one the tabs lose: whatever happens to the
     * model, the answer the mail would have had anyway is already on the row.
     *
     * KEPT AFTER THE RELEASE, together with the column below. The pair is the
     * measurement — how long holding actually delays mail on this installation
     * — and Admin → AI shows it beside the switch that turns holding off, so
     * the choice is made against a number rather than a feeling.
     */
    #[ORM\Column(name: 'category_held_at', nullable: true)]
    public ?DateTimeImmutable $categoryHeldAt = null;

    /**
     * When the hold ended, by a verdict or by running out of time.
     *
     * Which of the two is not stored and does not need to be: a release with
     * no `aiCategorisedAt` beside it, or with a later one, is a message shown
     * before the model had answered.
     */
    #[ORM\Column(name: 'category_released_at', nullable: true)]
    public ?DateTimeImmutable $categoryReleasedAt = null;

    /**
     * Where the time went when the assistant was asked about this message, in
     * milliseconds — the three parts Admin → Performance sets side by side.
     *
     * "Held for thirteen seconds" is a symptom with three unrelated causes, and
     * the two timestamps above cannot tell them apart:
     *
     *   $aiQueueMs  how long the message waited before the question was even
     *               put. A busy worker, or bulk work in front of it. Held mail
     *               only, and only until aiCategorisedAt is set: for
     *               anything else there is no moment it started waiting from.
     *   $aiCallMs   the round trip to the model host, on this side's clock.
     *   $aiLoadMs   the part of that round trip the host spent loading the
     *               model into memory, by its own account. Zero on a warm
     *               model, most of the call on a cold one — which is the usual
     *               answer to "one mail took much longer than the rest".
     *
     * On the row rather than joined from ai_call_metric, which has the same
     * numbers and no idea which message they were for.
     */
    #[ORM\Column(name: 'ai_queue_ms', nullable: true)]
    public ?int $aiQueueMs = null;

    #[ORM\Column(name: 'ai_call_ms', nullable: true)]
    public ?int $aiCallMs = null;

    #[ORM\Column(name: 'ai_load_ms', nullable: true)]
    public ?int $aiLoadMs = null;

    /**
     * When the user's mail provider took delivery of this message, as the
     * provider itself wrote it down. Null for mail that did not arrive — a
     * draft, a sent copy — and for mail stored before this was recorded.
     *
     * NOT $receivedAt, and the difference is the reason this exists. That one
     * is the date the message carries, which is the right thing to show and to
     * sort by and is in practice the sender's clock; Admin → Performance
     * measured from it and reported a newsletter stamped half an hour before
     * it was sent as plMail being half an hour late. See ProviderAcceptTime.
     *
     * Written once, by ArrivalStamper, together with the two below.
     */
    #[ORM\Column(name: 'provider_accepted_at', nullable: true)]
    public ?DateTimeImmutable $providerAcceptedAt = null;

    /** What started the sync that stored this. Null when it was not a sync. */
    #[ORM\Column(name: 'arrived_by', length: 10, nullable: true, enumType: SyncTrigger::class)]
    public ?SyncTrigger $arrivedBy = null;

    /** Where it was filed when it was stored — not where it is now. */
    #[ORM\Column(name: 'arrived_in', length: 10, nullable: true, enumType: ArrivalPlace::class)]
    public ?ArrivalPlace $arrivedIn = null;

    /**
     * @var Collection<int, Label>
     */
    #[ORM\ManyToMany(targetEntity: Label::class)]
    #[ORM\JoinTable(name: 'message_label')]
    public private(set) Collection $labels;

    public function __construct()
    {
        $this->messageParts = new ArrayCollection();
        $this->locations = new ArrayCollection();
        $this->labels = new ArrayCollection();
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Stays a method: it takes an argument and asks the label list about it, so
     * there is no single piece of state here to expose as a property.
     *
     * Convenience: returns true when this message has been given the STARRED
     * Gmail label (independent of the local \Flagged IMAP flag).
     */
    public function hasGmailLabel(string $label): bool
    {
        if (null === $this->gmailLabelIds) {
            return false;
        }

        return true === in_array($label, $this->gmailLabelIds, true);
    }

    public function addMessagePart(MessagePart $messagePart): static
    {
        if (false === $this->messageParts->contains($messagePart)) {
            $this->messageParts->add($messagePart);
            $messagePart->message = $this;
        }

        return $this;
    }

    public function removeMessagePart(MessagePart $messagePart): static
    {
        if ($this->messageParts->removeElement($messagePart)) {
            if ($messagePart->message === $this) {
                $messagePart->message = null;
            }
        }

        return $this;
    }

    public function addLabel(Label $label): static
    {
        if (false === $this->labels->contains($label)) {
            $this->labels->add($label);
        }

        return $this;
    }

    public function removeLabel(Label $label): static
    {
        $this->labels->removeElement($label);

        return $this;
    }

    /**
     * Stays a method: it takes an argument and asks the collection about it, so
     * there is no single piece of state here to expose as a property.
     */
    /**
     * Whether the message is in Spam or Trash.
     *
     * Mail there is kept, listed and searchable like any other, and is not
     * WORKED ON: no language model categorises it, nothing reads parcels,
     * invoices or meetings out of it, its senders do not become contacts and
     * it is not held back from the inbox tabs it is not in. Spam is where a
     * forged invitation or a fake delivery notice ends up, and Trash is mail
     * the user has already finished with — paying a model to read either, or
     * putting an event from it in the calendar, is the wrong way round. See
     * PostIngestPipeline and the steps it runs.
     *
     * Read off the labels the builders file a message under before it is
     * stored, the same labels the folder list draws.
     */
    public function isSetAside(): bool
    {
        foreach ($this->labels as $label) {
            if (LabelRole::Spam === $label->role || LabelRole::Trash === $label->role) {
                return true;
            }
        }

        return false;
    }

    /**
     * The instant the message counts as having happened, for ordering purposes.
     * Mail sent from plMail has no receivedAt of its own, so sentAt answers for
     * it.
     *
     * createdAt closes the chain: every Message sets it in its constructor and
     * the column is NOT NULL, so there is always an instant to order by even
     * for a draft that has neither been received nor sent.
     */
    public function occurredAt(): DateTimeImmutable
    {
        return $this->receivedAt ?? $this->sentAt ?? $this->createdAt;
    }

    /**
     * A draft that has not gone out.
     *
     * sentAt as well as the keyword: MessageSendService clears $draft and sets
     * sentAt in the same breath, but a caller holding a stale entity — or a row
     * that lost the keyword some other way — must still not count as a draft
     * while it has never been sent.
     */
    public function isUnsentDraft(): bool
    {
        return null === $this->sentAt && true === $this->hasFlag(MessageFlag::DRAFT);
    }

    /** Whether the message carries the Inbox label, which a rule may remove. */
    public function isInInbox(): bool
    {
        foreach ($this->labels as $label) {
            if (LabelRole::Inbox === $label->role) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the message is the account's own: filed under Sent or Drafts.
     *
     * The same test the thread list makes for its "filed as sent" rows
     * (MessageRepository), and the one the category recomputes make in SQL.
     */
    public function isFiledAsSent(): bool
    {
        foreach ($this->labels as $label) {
            if (LabelRole::Sent === $label->role || LabelRole::Drafts === $label->role) {
                return true;
            }
        }

        return false;
    }

    /** Whether the message is in the bin: it wears the Trash label. */
    public function isInTrash(): bool
    {
        foreach ($this->labels as $label) {
            if (LabelRole::Trash === $label->role) {
                return true;
            }
        }

        return false;
    }

    /** Whether the message is in Spam. See isSetAside(). */
    /** This email's own pin, and not past its end. See $pinnedAt. */
    public function isPinned(?DateTimeImmutable $now = null): bool
    {
        if (null === $this->pinnedAt) {
            return false;
        }

        return null === $this->pinnedUntil || $this->pinnedUntil > ($now ?? new DateTimeImmutable());
    }

    public function isSpam(): bool
    {
        foreach ($this->labels as $label) {
            if (LabelRole::Spam === $label->role) {
                return true;
            }
        }

        return false;
    }

    public function hasLabel(Label $label): bool
    {
        return $this->labels->contains($label);
    }

    /**
     * Stays a method: it takes an argument and asks the flag list about it, so
     * there is no single piece of state here to expose as a property.
     */
    public function hasFlag(MessageFlag $flag): bool
    {
        return in_array($flag->value, $this->flags, true);
    }

    /**
     * A stored draft that the provider says has been sent.
     *
     * Sync stores a draft once, as an unsent draft, and never rebuilds a stored
     * row, so sending it from Outlook or Gmail left it flagged `\Draft` with no
     * sentAt: the editor would open it, the send queue would send it again, and
     * discarding it would delete the sent copy at the provider. This is the one
     * place that says what "was sent" means for the row, for every provider.
     *
     * The thread is ranked by $at, as the local send does (ThreadOrderingOnSendTest),
     * but never moved backwards. Its category is not re-adopted: that is the
     * threader's, and a draft's reply context was settled when it was written.
     *
     * Anything that is not an unsent draft is left exactly as it is, since the
     * sync asks about every stored message the provider says is not a draft.
     */
    public function settleAsSent(DateTimeImmutable $at): void
    {
        if (false === $this->isDraft()) {
            return;
        }

        $this->removeFlag(MessageFlag::DRAFT);

        // A draft stored before synced drafts were kept unsent already has a
        // sentAt (its receivedAt). That is the time it keeps, and the one the
        // thread is ranked by: $at is only when this was noticed, and a mass
        // re-read of old drafts must not float every conversation to the top.
        $this->sentAt ??= $at;

        $thread = $this->thread;

        if (null !== $thread && (null === $thread->lastMessageAt || $this->sentAt > $thread->lastMessageAt)) {
            $thread->lastMessageAt = $this->sentAt;
        }
    }

    /**
     * Whether a read receipt was asked for on this message.
     *
     * A method rather than reading $readReceiptRequested directly, because the
     * column is tri-state and only one of its three values means yes — null is
     * "nobody has looked", and every caller wanting a plain boolean would
     * otherwise write the same `true === ` by hand and one of them would
     * eventually write `!== null`.
     */
    public function wantsReadReceipt(): bool
    {
        return true === $this->readReceiptRequested;
    }

    #[ORM\PostLoad]
    public function rememberBodyHtmlTextSource(): void
    {
        $this->bodyHtmlTextFrom = [$this->bodyText, $this->bodyHtml, $this->bodyHtmlSafe, $this->graphId];
    }

    /**
     * Bring bodyHtmlText up to date with the bodies, when they changed.
     *
     * PreFlush, because it runs before Doctrine works
     * out what changed — for a new row and for a loaded one alike — so the
     * column is simply part of the change set, and on an INSERT it is there
     * when the trigger builds search_vector from it.
     */
    #[ORM\PreFlush]
    public function deriveBodyHtmlText(): void
    {
        $from = [$this->bodyText, $this->bodyHtml, $this->bodyHtmlSafe, $this->graphId];

        if ($from === $this->bodyHtmlTextFrom) {
            return;
        }

        $this->bodyHtmlText     = ReadableBody::htmlWordsOf($this);
        $this->bodyHtmlTextFrom = $from;

        // The list line was cut from the old body.
        $this->preview    = null;
        $this->previewKey = null;
    }

    /**
     * Record that the server keeps this email at another address too.
     *
     * The sync's way in when a folder turns out to hold an email that is
     * already here (ImapCopies), and the way a new message gets its first
     * place. Saying so twice is harmless — the address is unique per folder,
     * so the same address is the same copy. Nor is a copy in this folder whose
     * UID the server had not said yet a second one: it is this copy, and
     * takes the UID.
     */
    public function addLocation(Mailbox $mailbox, ?int $uid): MessageLocation
    {
        $location = $this->locationAt($mailbox, $uid)
            ?? (null === $uid ? null : $this->locationAt($mailbox, null));

        if (null === $location) {
            $location = new MessageLocation($this, $mailbox, $uid);
            $this->locations->add($location);
        }

        $location->imapUid = $uid;

        // A message somebody's listing missed is not missing if the server has
        // just shown it here; see $vanishedAt.
        if (null !== $uid) {
            $this->vanishedAt = null;
        }

        return $location;
    }

    /**
     * Give a message with no server address the one a listing just reported
     * for it (SentCopyReconciler's claims).
     *
     * The copy that had no UID is this one, wherever it was filed: the send
     * path files a message in Sent before its copy is there, a UIDVALIDITY
     * change takes every UID of a folder, a protocol switch every UID of an
     * account. That copy takes the address, in this folder first; a message
     * with none gets one more location.
     */
    public function locate(Mailbox $mailbox, int $uid): MessageLocation
    {
        $waiting = $this->locationAt($mailbox, null);

        foreach ($this->locations as $location) {
            $waiting ??= null === $location->imapUid ? $location : null;
        }

        if (null === $waiting) {
            return $this->addLocation($mailbox, $uid);
        }

        $this->moveLocation($waiting, $mailbox, $uid);

        return $this->locationAt($mailbox, $uid) ?? $waiting;
    }

    /**
     * Keep this message in a folder the server has not been told about yet,
     * or in none: a draft in Drafts, sent mail in Sent until its copy comes
     * back from the server (SentCopyReconciler).
     *
     * The primary copy is the one that goes there, keeping its id; the others
     * stay where they are. A null folder forgets the primary copy, which is
     * what an account without such a folder means.
     */
    public function fileIn(?Mailbox $mailbox): void
    {
        $primary = $this->primaryLocation();

        if (null === $mailbox) {
            if (null !== $primary) {
                $this->removeLocation($primary);
            }

            return;
        }

        if (null === $primary) {
            $this->addLocation($mailbox, null);

            return;
        }

        if ($primary->mailbox === $mailbox && null === $primary->imapUid) {
            return;
        }

        $primary->mailbox     = $mailbox;
        $primary->imapUid     = null;
        $primary->serverFlags = null;
    }

    /**
     * Forget one copy, keeping the email and every other copy of it.
     *
     * The last one leaves the message with no folder, which is the caller's to
     * act on: whether that means the email is gone is
     * VanishedMessageReconciler's question, not this one's.
     */
    public function removeLocation(MessageLocation $location): void
    {
        $this->locations->removeElement($location);
    }

    /**
     * One copy has moved, and the server has said where to: the location
     * follows it, keeping its id.
     *
     * For a move plMail made itself (ApplyImapFlagsHandler), once the server
     * confirmed the new address. Until then the copy keeps the address it
     * really has, which is the whole point: there is no moment at which the
     * message names a folder without saying where in it (#415, #427). The
     * copy's last reported flags go, since they were another copy's.
     */
    public function moveLocation(MessageLocation $location, Mailbox $to, int $uid): void
    {
        $existing = $this->locationAt($to, $uid);

        if (null !== $existing && $existing !== $location) {
            // The destination's sync got there first.
            $this->removeLocation($location);

            return;
        }

        $location->mailbox     = $to;
        $location->imapUid     = $uid;
        $location->serverFlags = null;
        $this->vanishedAt      = null;
    }

    public function locationAt(?Mailbox $mailbox, ?int $uid): ?MessageLocation
    {
        foreach ($this->locations as $location) {
            if ($location->mailbox === $mailbox && $location->imapUid === $uid) {
                return $location;
            }
        }

        return null;
    }

    /**
     * The copy that stands for the email where one folder is wanted: the
     * first in a real folder, or the first of all when only mirrors keep it —
     * Proton's INBOX over its All Mail, so "the" folder is the one the user
     * filed it in.
     */
    public function primaryLocation(): ?MessageLocation
    {
        $first = null;

        foreach ($this->locations as $location) {
            if (false === $location->mailbox->mirrorsOtherFolders) {
                return $location;
            }

            $first ??= $location;
        }

        return $first;
    }

    /**
     * Held and not yet released — see $categoryHeldAt.
     *
     * The one reading of the pair, so that the threader, the pipeline and the
     * handler cannot each grow their own idea of what "held" means.
     */
    public function isCategoryHeld(): bool
    {
        return null !== $this->categoryHeldAt && null === $this->categoryReleasedAt;
    }
}
