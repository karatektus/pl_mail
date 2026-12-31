<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Entity\Calendar\BookingPage;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarShareLink;
use App\Entity\Integration\Integration;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Rule\MailRule;
use App\Domain\Enum\User\ApiTokenScope;
use App\Entity\User\ApiToken;
use App\Entity\User\User;
use App\Repository\Calendar\BookingPage\BookingPageRepository;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Repository\Calendar\CalendarShareLink\CalendarShareLinkRepository;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Repository\Mail\UnifiedInboxAccount\UnifiedInboxAccountRepository;
use App\Repository\Mail\UnifiedInbox\UnifiedInboxRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Repository\User\ApiToken\ApiTokenRepository;
use App\Repository\Crypto\AddressKey\AddressKeyRepository;
use App\Repository\Crypto\ContactCertificate\ContactCertificateRepository;
use App\Entity\Crypto\KeyPublication;
use App\Repository\Crypto\ContactKey\ContactKeyRepository;
use App\Repository\Crypto\KeyPublication\KeyPublicationRepository;
use App\Repository\Crypto\ReceivingKey\ReceivingKeyRepository;
use App\Repository\Crypto\SmimeCertificate\SmimeCertificateRepository;
use App\Repository\Crypto\UserKeyCopy\UserKeyCopyRepository;
use App\Repository\Crypto\UserKey\UserKeyRepository;
use App\Repository\User\User\UserRepository;
use DateTimeInterface;
use Throwable;

/**
 * The people half of an instance's configuration: who can sign in, and
 * everything each of them set up.
 *
 * **Why a backup has users at all.** It did not, and the sentence that ended a
 * restore said so: "the configuration is in place, this installation still has
 * no users." An operator who had just moved a whole install to a new host was
 * then asked to invent an administrator, and every mailbox, filter and calendar
 * that made the old install *theirs* was gone. A backup that cannot name its
 * own operator is a backup of a server, not of an installation.
 *
 * ## Identity and configuration, still never mail
 *
 * The line this class does not cross is the same one the rest of the feature
 * holds, drawn one level deeper. What travels is what a person *decided*: their
 * account, their credentials, the mailboxes they connected, the rules they
 * wrote, the labels and calendars they made, the links they published. What
 * does not travel is what the software *observed*: messages, threads,
 * mailboxes, calendar events, contacts harvested from mail, delivery logs, sync
 * cursors. `app:backup` is still the other half and still the bigger one.
 *
 * Three exclusions are worth naming because they look like configuration:
 *
 *   - **Trusted devices and push subscriptions** are grants to one browser or
 *     one phone, bound to a cookie or a vendor's device token. Restored onto
 *     another host they name devices that will never call back, and a trusted
 *     device is a *skipped second factor* — the one row here where carrying it
 *     would weaken an account rather than merely litter it.
 *   - **Label bindings** are a label's identity on a provider — a Gmail label
 *     id, a Graph folder id. They are re-derived by the first sync, and the
 *     ones in the file belong to mailboxes this install has not synced yet.
 *   - **Sync state** — cursors, history ids, watch registrations, push channels,
 *     backfill counters, `lastError`. A push channel in particular is a live
 *     registration pointing at the *old* instance's webhook URL; restoring it
 *     would have the new install believe it is subscribed to something that has
 *     never heard of it.
 *
 * Avatars and appearance background images are filenames in a storage volume
 * this file does not carry, so they are dropped rather than restored as links
 * to nothing — {@see \App\Entity\Embeddable\Appearance::toArray()} already made
 * that decision for the background and this class makes the same one for the
 * avatar.
 *
 * ## Credentials leave decrypted, exactly as the database section's do
 *
 * TOTP secrets, mailbox passwords, OAuth tokens and integration secrets all sit
 * in `encrypted_string` columns, readable only with the APP_ENCRYPTION_KEY that
 * wrote them — which is never the key of the install a backup is opened on. So
 * they leave through the entity, in the clear, and go back through the entity,
 * re-encrypted with the target's key. The envelope's password is the
 * protection. {@see ConfigBackupDatabase} states the full argument; it applies
 * here unchanged and matters more, because this section is where the passwords
 * to other people's mail servers are.
 *
 * Password hashes, recovery codes and app-password hashes are already
 * one-way and travel as they are stored. They are no less sensitive for it: a
 * hash is an offline guessing target, and this file is the whole set.
 *
 * ## Keyed by email, because that is what an import matches on
 *
 * `users` is an object whose keys are email addresses rather than a list, for
 * the reason `mailProviders` is: the key is the identity the importer looks up,
 * so the document cannot contain two entries that disagree about one person,
 * and the review can name a row without inventing a label for it.
 *
 * Inside one user, everything that points at something else points by the
 * **source's** row id, kept in `id` fields that mean nothing on the target.
 * {@see ConfigBackupUserRestorer} builds a map from them as it creates rows and
 * never lets one leak into the database.
 */
final readonly class ConfigBackupUsers
{
    /**
     * The keys of {@see User::$settings} a backup carries.
     *
     * Curated rather than copied wholesale, and the two that are missing are
     * the point of curating: `admin.logs_seen_at` is a read marker against log
     * rows that do not travel, and `sidebar.expanded_account` holds account
     * **ids** from the source database, which on the target is either nothing or
     * somebody else's mailbox. The onboarding keys very much do travel — a
     * restored user who is walked back through the setup wizard has been told
     * their restore did not work.
     *
     * @var list<string>
     */
    public const array USER_SETTINGS = [
        User::SETTING_CLOCK,
        User::SETTING_CLOCK_PLACEMENT,
        // The user's workspaces (#755): which panes, how they are arranged,
        // their names. A layout somebody chose, which holds no id — pane kinds
        // and split ids the browser made up mean the same on any install. The
        // divider positions are the device's cookie and do not travel, which
        // is right: a restore lands on a different screen.
        User::SETTING_WORKSPACES,
        // Which view each shape opens on. In the backup for the same reason the
        // workspaces are: it is a preference somebody set, it costs
        // one short string, and a restore that put the calendar back on Week
        // would be the kind of small wrongness that makes a restore feel like a
        // different installation.
        User::SETTING_CALENDAR_VIEW,
        User::SETTING_CALENDAR_PANE_VIEW,
        User::SETTING_CALENDAR_PANE_VIEWS,
        // How each calendar pane and the tasks pane show a workspace of some
        // account groups (#783): keyed by pane ids the browser made up, which
        // mean the same anywhere.
        User::SETTING_CALENDAR_PANE_SCOPES,
        User::SETTING_TASKS_PANE_SCOPE,
        // The user's own sidebars (#783). Their ids for accounts, labels,
        // groups and calendars are rewritten on the way in, like a filter's
        // (ConfigBackupUserRestorer::retargetSidebars()).
        User::SETTING_SIDEBARS,
        // Whether the Mail sidebar shows the clock, and whether search starts
        // in the workspace on screen (#783): choices, with no id in them.
        User::SETTING_MAIL_SIDEBAR_CLOCK,
        User::SETTING_SEARCH_AUTOSCOPE,
        User::SETTING_SEARCH_SORT,
        // Whether single keys act on mail. Stored only as a false, by
        // somebody who decided they did not want that — and a restore that
        // switched it back on would have `e` archiving mail for a person who
        // had said no.
        User::SETTING_KEYBOARD_SHORTCUTS,
        // Which key does what (#1146): action names and keys, no id. Read
        // back through Keymap::fromSetting(), which drops what it cannot use,
        // so a backup from an older version cannot leave two actions on a key.
        User::SETTING_KEYMAP,
        // When opening a message marks it read (#901): seconds or "never",
        // no id. A restore that went back to "at once" would empty the
        // unread view of somebody who had chosen to go through it first;
        // whatever arrives, User::$markReadAfter clamps it on the way out.
        User::SETTING_MARK_READ,
        // Whether archiving marks mail read as well: a choice, no id.
        User::SETTING_ARCHIVE_MARKS_READ,
        // Which way round a conversation is drawn (#976): a choice, no id.
        User::SETTING_CONVERSATION_NEWEST_FIRST,
        // How mail goes out once it can be encrypted. Choices about one's own
        // mail like the rest, and a restore that quietly turned Autocrypt
        // back on — or blocking off — would be sending mail differently.
        User::SETTING_CRYPTO_AUTOCRYPT,
        User::SETTING_CRYPTO_ATTACH_KEY,
        User::SETTING_CRYPTO_SIGN_PLAIN,
        User::SETTING_CRYPTO_BLOCK_PARTIAL,
        User::SETTING_CRYPTO_PROTECT_SUBJECT,
        // Which addresses stay out of the Web Key Directory. Addresses, not
        // ids, so they mean the same on the target; and a restore that quietly
        // published a key somebody had withdrawn would be telling the world
        // something they had decided not to.
        User::SETTING_CRYPTO_WKD_UNPUBLISHED,
        // Whether lookups go on to the public key servers. A restore that
        // quietly switched it back on would be telling key servers whom
        // somebody writes to after they had decided not to.
        User::SETTING_CRYPTO_KEY_SERVERS,
        // Whether mail to one's own addresses is encrypted (#703). By
        // address, so it means the same on the target; a restore that
        // dropped it would have mail to a Gmail account read in Gmail's own
        // app going out encrypted again, unreadable there.
        User::SETTING_CRYPTO_OWN_ENCRYPT,
        // Whether any of the person's accounts keeps decrypted mail: carried
        // with the accounts' own switches above, which it summarises.
        User::SETTING_KEEPS_DECRYPTED_ANY,
        User::SETTING_ADMIN_COLLAPSED_PANELS,
        // Travels, unlike its `sidebar.expanded_account` neighbour, and the
        // difference is what these hold: this is section names and label FULL
        // NAMES, which the restorer recreates verbatim, not a row id that means
        // somebody else on the target.
        User::SETTING_SIDEBAR_COLLAPSED,
        // Whether LABELS lists folders too (#221 step 3): how the person
        // wants the sidebar, and nothing in it is particular to one host.
        User::SETTING_FOLDERS_IN_LABELS,
        // Merged or by account (#690): the same kind of preference, and as
        // portable.
        User::SETTING_LABELS_BY_ACCOUNT,
        // Row names, no ids, and the same on any install — and an empty list
        // is a choice that has to survive ("nothing behind More"), which is
        // why this is carried even though most bags never hold it.
        User::SETTING_SIDEBAR_MORE,
        User::SETTING_ONBOARDING_COMPLETED_AT,
        User::SETTING_ONBOARDING_STEP,
        User::SETTING_ONBOARDING_SKIPPED,
        User::SETTING_ONBOARDING_DONE_STEPS,
        // All four shipped after this list was written and none of them was
        // added to it, which is what the completeness test below now prevents
        // rather than what this comment apologises for. Every one is a choice
        // somebody made about their own screen, holds no id, and means the same
        // thing on any install — so there was never an argument for leaving
        // them out, only an absence of one.
        // How wide the sidebar is, and whether a clipped row may lean out over
        // the mail (#699). In the backup for the reasons the two above are: a
        // choice about one's own screen, no id, and a number of pixels and a
        // boolean mean the same on any install. A restore handing back a
        // default-width sidebar to somebody who widened theirs to read a nested
        // label tree would undo the very thing they set it for.
        User::SETTING_SIDEBAR_WIDTH,
        User::SETTING_SIDEBAR_PEEK,
        // Whether the sidebar draws the accounts' dots (#673): a choice, like
        // the two above it.
        User::SETTING_SIDEBAR_ACCOUNT_DOTS,
        // What the pane shows after a conversation leaves it (#856): a habit
        // of reading, and a restore that sent somebody back to the list after
        // every archive would undo it without a word.
        User::SETTING_AUTO_ADVANCE,
        // Whether reactions are sent (#1151): a choice, off by default.
        User::SETTING_SEND_REACTIONS,
        // Whether new events and contacts may only go somewhere that syncs
        // (#912). Left out, a restore would quietly start saving locally again.
        User::SETTING_SYNCED_CALENDARS_ONLY,
        User::SETTING_SYNCED_CONTACTS_ONLY,
        // What a dragged row does, one key per direction. In the backup for the
        // reason the workspaces are: a choice about one's own screen,
        // a short string with no id, and the same meaning on any install. A
        // restore that left them out would put each direction back to its
        // default, so somebody who had chosen star would find the left swipe
        // archiving again.
        User::SETTING_SWIPE_RIGHT_ACTION,
        User::SETTING_SWIPE_LEFT_ACTION,
        User::SETTING_INSIGHTS_DISABLED,
        User::SETTING_INSIGHT_PANE_DISABLED,
        User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED,
        User::SETTING_COMPOSE_SEND_FEEDBACK,
        // How long a send is held for Undo (#1228): a number of seconds,
        // no id, the same on any install. Left out, a restore would quietly
        // give back the ten seconds to somebody who had chosen thirty, or Off.
        User::SETTING_COMPOSE_UNDO_SEND_SECONDS,
        // Which of Reply and Reply all comes first (#1139): a choice, no id.
        User::SETTING_COMPOSE_DEFAULT_REPLY,
        // What the Send pill of a reply does. A boolean, no id.
        User::SETTING_COMPOSE_SEND_AND_ARCHIVE,
        // The order of the compose window's buttons. A choice about one's own
        // screen, action names and no ids, the same on any install.
        User::SETTING_COMPOSE_ACTION_ORDER,
        // Whether the buttons that delete mail for good are offered. In the
        // backup because a restore that quietly took the flame away, or worse
        // put it back for somebody who had switched it off, is a change to a
        // choice about irreversible deletion. A boolean, no id, means the same
        // on any install.
        User::SETTING_DISPOSAL_DELETE_NOW,
        // Pinned conversations (#654): when pinning asks "pin anyway?", how
        // long a pin lasts, and whether a move keeps it. Numbers and a
        // boolean, no ids, so they mean the same on any install. The pins
        // themselves are columns on the conversations, which a config backup
        // does not carry.
        User::SETTING_PIN_REMINDER_AT,
        User::SETTING_PIN_DURATION_DAYS,
        User::SETTING_PIN_KEEP_ON_MOVE,
        // Conversations or single emails in the lists (#615). A boolean.
        User::SETTING_CONVERSATION_VIEW,
        // Whether remote images load without being asked for. A choice about
        // what senders may learn of one's reading, so a restore must not
        // quietly undo it in either direction. A boolean, no id.
        User::SETTING_IMAGES_ALWAYS_SHOW,
        // Which looked-up sender pictures the user wants (#639) — beside the
        // images switch, for the same reason: a choice about what may be
        // fetched on their behalf, and Gravatar's is a privacy one.
        User::SETTING_SENDER_PICTURES,
        // Whether the user lets this server serve their picture to the
        // internet (#642). Their consent to publishing their face; a restore
        // must carry it, and must never invent it. A boolean, no id.
        User::SETTING_LIBRAVATAR_PUBLISH,
        // Whether a browser's notification names the sender and the subject
        // (#760). A choice about what one's lock screen shows, which a restore
        // must not turn on or off behind the user's back. A boolean, no id.
        User::SETTING_NOTIFY_SHOW_CONTENT,
        // Which tabs and labels notify, and whether a browser skips mail
        // already read (#369). Choices about how one wants to be interrupted,
        // which a restore must not quietly undo: back to Primary alone is
        // exactly what somebody who chose more did not want. The scopes name
        // tab and label ids, which mean nothing on another install; a key
        // that names nothing there is harmless and simply never matches.
        User::SETTING_NOTIFY_SCOPES,
        User::SETTING_NOTIFY_SKIP_READ,
        // Whether the tab icon carries a count of the Inbox, and which (#662).
        // Choices about one's own screen, like the sidebar's. The account
        // group is an id, remapped on the way in like a workspace's groups
        // (ConfigBackupUserRestorer::retargetTabIconInbox).
        User::SETTING_TAB_ICON_COUNT,
        User::SETTING_TAB_ICON_COUNT_KIND,
        User::SETTING_TAB_ICON_COUNT_WORKSPACE,
        User::SETTING_TAB_ICON_COUNT_INBOX,
        // Whether an account's own inbox has the category tabs. How the
        // mailbox is drawn, like the workspaces above; a boolean, no id.
        User::SETTING_ACCOUNT_INBOX_TABS,
        // "Don't show this after updates". A choice about being interrupted,
        // and one somebody made on purpose: a restore that brought the dialog
        // back would be undoing it. A boolean, no id.
        User::SETTING_WHATS_NEW_QUIET,
    ];

    /**
     * The keys of {@see Account::$settings} a backup carries.
     *
     * `sync.backfill_ran_at`, `sync.backfill_attempts` and
     * `sync.backfill_target` are counters about a sync that happened on the
     * other host, and the connection-error key
     * AccountCreator writes is a verdict about a network reachable from there.
     * What is left is the choices the user actually made — and one of them,
     * `calendar.target_id`, is a calendar id that has to be remapped on the
     * way in.
     *
     * An allowlist rather than a denylist, which is what makes the retired
     * `sync.message_limit` a non-event: a backup written before the sync cap
     * was removed still carries the key, and the restorer writes whatever the
     * file holds into the bag, where nothing now reads it. Dropping it here
     * stops new backups carrying it without making old ones invalid.
     *
     * @var list<string>
     */
    public const array ACCOUNT_SETTINGS = [
        Account::SETTING_CALENDAR_TARGET,
        // Whether a Microsoft account sends over Outlook SMTP instead of Graph
        // (#1067): the owner's standing choice about the same provider.
        Account::SETTING_OUTLOOK_SMTP_SEND,
        // Added late, and the reason they were missing for months is the whole
        // argument for the completeness test that now guards this list: an
        // allowlist silently stops carrying anything that ships after it.
        Account::SETTING_SIGNATURE,
        // A reply's own signature (#695), the same kind of choice.
        Account::SETTING_REPLY_SIGNATURE,
        Account::SETTING_READ_RECEIPT_DEFAULT,
        // The addresses every mail is Bcc'd to (#692): a choice the person
        // made, naming mailboxes that are theirs wherever plMail runs.
        Account::SETTING_DEFAULT_BCC,
        // Where replies go by default (#1237), the same kind of choice.
        Account::SETTING_DEFAULT_REPLY_TO,
        // Whether this account keeps decrypted mail, and lets the models read
        // it. The person's choice, carried like any other; the decrypted text
        // itself is not in the backup, and a browser decrypts it anew on the
        // target. The consent travels with the host it named, so a target
        // whose model host is another one asks again (DecryptedMailPolicy).
        Account::SETTING_KEEP_DECRYPTED,
        Account::SETTING_KEEP_DECRYPTED_AI,
        Account::SETTING_KEEP_DECRYPTED_AI_HOST,
        // A list of domain names, with nothing in it that belongs to one
        // host: the mailbox is a catch-all for the same domains wherever
        // plMail reads it from.
        Account::SETTING_CATCH_ALL_DOMAINS,
        // Whether replies open on the default address (#700): a standing
        // choice about the person's own addresses, true wherever they read.
        Account::SETTING_REPLY_FROM_DEFAULT,
        // Whether labels on this IMAP account are written as keywords (#221
        // step 2): a standing choice its owner made, and the same server keeps
        // the keywords wherever plMail reads it from.
        Account::SETTING_LABELS_AS_KEYWORDS,
        // Where a new folder goes (#221): the path of a folder on the same
        // server, which a restore reads back from the same place; a path the
        // server no longer has reads as the top level (NewFolderPlace).
        Account::SETTING_NEW_FOLDER_PARENT,
        // Whether category changes made in Outlook are followed (#221 step 4):
        // a choice, carried like the one above.
        Account::SETTING_FOLLOW_OUTLOOK_CATEGORIES,
        // Whether Move to offers a Gmail account's labels (#221 step 3): a
        // choice, carried like the two above.
        Account::SETTING_GMAIL_MOVE_TO_LABELS,
        // Carried, unlike the ledger below: whether an account deletes from
        // the server after fetching is a standing instruction its owner gave
        // on purpose, and a restore that silently turned it back to Keep
        // would leave a mailbox growing on a server that was being pruned.
        // Getting it wrong the other way — carrying Delete to a host that
        // has never fetched — is harmless: nothing is marked until a message
        // has been stored on that host. The UIDL ledger itself is a table
        // (pop3_uidl) and is not part of the backup, so the target fetches
        // everything before it deletes anything.
        Account::SETTING_POP3_DELETE_MODE,
        // Carried: where a JMAP account's session lives and whether its
        // password is a bearer token are how it connects at all, as much as
        // its host and port are. Without them a restored Fastmail account
        // looks for a session at the well-known path and signs in with Basic.
        Account::SETTING_JMAP_SESSION_URL,
        Account::SETTING_JMAP_TOKEN_AUTH,
    ];

    /**
     * The keys of {@see User::$settings} a backup deliberately does NOT carry,
     * each with the reason.
     *
     * A list rather than a paragraph, because {@see ConfigBackupCompletenessTest}
     * reads it: every `User::SETTING_*` constant must appear either here or in
     * USER_SETTINGS above, so a setting that ships tomorrow fails the suite
     * until somebody has decided which it is. That decision is cheap; noticing
     * it was never made is what took months.
     *
     * @var array<string, string>
     */
    public const array EXCLUDED_USER_SETTINGS = [
        User::SETTING_LOGS_SEEN_AT => 'a read marker against log rows, which do not travel',
        User::SETTING_WHATS_NEW_SEEN => 'a read marker like admin.logs_seen_at, against the release the source install ran: restored onto another version it would either hide notes this person has not read or repeat ones they have',
        User::SETTING_SIDEBAR_ACCOUNT => 'account ids from the source database — on the target they are nothing, or somebody else',
        User::SETTING_TASKS_ADD_TO => 'a task list id from the source database, like sidebar.expanded_account; task lists do not travel, and without it new tasks land in the default list',
        User::SETTING_INSIGHT_PANE_DISMISSED_AT => 'a read marker like admin.logs_seen_at: it says when this person last waved the strip away, not what they chose',
        User::SETTING_WORKSPACES_SEEN => 'a read marker like admin.logs_seen_at, per workspace: what counts as new is what reached the source install since, and a restore starts every workspace at nothing new',
        User::SETTING_LOCAL_WORKSPACES => 'calendar and task list ids from the source database; task lists do not travel, and a calendar without an account lands in the first workspace, which is the default anyway',
        User::SETTING_CALENDAR_PANE_FILTERS => 'calendar ids from the source database, like sidebar.expanded_account; without them a pane shows every calendar again, which one click narrows',
        User::SETTING_CALENDAR_SOON_SHARED => 'calendar ids from the source database, like calendar.hidden_shared; without them Happening soon shows the person\'s own calendars again, as it does before anybody chooses',
        User::SETTING_CALENDAR_HIDDEN_SHARED => 'calendar ids from the source database, like calendar.pane_filters; without them every shared mailbox calendar shows again, which one click per calendar hides',
    ];

    /**
     * The keys of {@see Account::$settings} a backup deliberately does not
     * carry. Read by the same test, for the same reason.
     *
     * @var array<string, string>
     */
    public const array EXCLUDED_ACCOUNT_SETTINGS = [
        Account::SETTING_BACKFILL_RAN_AT => 'a counter about a sync that happened on the other host',
        Account::SETTING_BACKFILL_ATTEMPTS => 'the same, and resetting it on the target is the correct start',
        Account::SETTING_BACKFILL_TARGET => 'how much mail the OTHER host still had to fetch; carried, a settled 0 tells Gmail on the target that its empty mailbox is complete and the existing mail is never imported',
        Account::SETTING_BACKFILL_PAGE_TOKEN => 'a place in a listing the other host was walking; the target starts its own from the first page',
        Account::SETTING_BACKFILL_PENDING => 'what that listing had found so far, which is nothing on a host that has not listed',
        Account::SETTING_SYNC_BEGAN_AT => 'when the other host last started a sync; here it would make a sync nobody has run look done',
        Account::SETTING_IMPORT_BEAT_AT => 'when the other host\'s import last moved; here it would hold a new import back as though one were running',
        Account::SETTING_GRAPH_IMPORT => 'the folders the OTHER host had still to read, by ids and page links that mean nothing to a mailbox connected afresh; the target plans its own on its first sync',
        Account::SETTING_GRAPH_REMOVALS => 'message ids the other host was waiting to judge, for rows this host does not have',
        Account::SETTING_GRAPH_WELL_KNOWN => 'a cache of which folder is the Inbox, Sent and so on, as the other host last asked; the target asks again on its first sync',
        Account::SETTING_IMPORT_TOTAL => 'the size of the mailbox as the other host found it, for a progress line about an import that is not this one',
        Account::SETTING_POP3_ADOPTING => 'a pass over the OTHER host\'s POP3 mailbox that had still to finish; the target keeps no UIDLs from the file and fetches the mailbox afresh',
        Account::SETTING_JMAP_STATES => 'the server states the OTHER host had synced up to; carried, the target would ask only for changes since then and never import the mail it does not have',
        Account::SETTING_JMAP_IMPORT => 'where the other host\'s first import had got to, by Email ids for rows this host does not have; the target plans its own',
        Account::SETTING_JMAP_PUSH_SUBSCRIPTION => 'a PushSubscription the server holds for the OTHER host\'s webhook; the target registers its own at its own APP_PUBLIC_URL',
        Account::SETTING_SEND_SIZE_LIMIT => 'a cache of the largest message the account\'s way out accepted when the other host last asked, like graph.well_known; with no answer kept the target asks again',
        Account::SETTING_SEND_SIZE_CHECKED_AT => 'when that was asked, and it goes with it: carried alone, a time with no limit reads as "the server names none" for up to a week',
    ];

    public function __construct(
        private UserRepository               $users,
        private AccountRepository            $accounts,
        private ApiTokenRepository           $apiTokens,
        private IntegrationRepository        $integrations,
        private LabelRepository              $labels,
        private MailRuleRepository           $rules,
        private CalendarRepository           $calendars,
        private CalendarShareLinkRepository  $shareLinks,
        private BookingPageRepository        $bookingPages,
        private InboxCategoryRepository      $inboxCategories,
        private UserKeyRepository            $userKeys,
        private UserKeyCopyRepository        $userKeyCopies,
        private AddressKeyRepository         $addressKeys,
        private ContactKeyRepository         $contactKeys,
        private SmimeCertificateRepository   $smimeCertificates,
        private ContactCertificateRepository $contactCertificates,
        private KeyPublicationRepository     $publications,
        private UnifiedInboxRepository        $unifiedInboxes,
        private UnifiedInboxAccountRepository $unifiedInboxAccounts,
        private ReceivingKeyRepository        $receivingKeys,
    ) {
    }

    /**
     * Every user this install has, with everything they configured.
     *
     * Soft-deleted users are not here. They cannot sign in, nothing of theirs
     * is reachable, and restoring one would recreate a person somebody removed
     * — while still occupying their email address against the unique index, so
     * that recreating them properly would then fail. `deletedAt` is a decision,
     * and a restore honours decisions.
     *
     * @return array<string, array<string, mixed>>
     */
    public function export(): array
    {
        $exported = [];

        // Holders of organisation mailboxes (#1092) too: their mailboxes
        // are carried under them.
        foreach ($this->users->findUndeletedIncludingHolders() as $user) {
            if (false === $user instanceof User || null === $user->email) {
                continue;
            }

            $exported[$user->email] = $this->exportUser($user);
        }

        return $exported;
    }

    /**
     * One live user in the same shape the export produces, for the review to
     * compare against — or null when this install has no such person, or has
     * one whose rows it cannot read.
     *
     * **Per email rather than a `current()` that mirrors export().** The
     * database section can afford to read its whole self back for the
     * comparison, because "its whole self" is three rows. This one's is every
     * user with every mailbox, label, filter and calendar they own, and the
     * review only ever asks about the handful of addresses the document names.
     * A plan() that walked the entire installation to answer six questions
     * would make opening a backup on a large install slower than applying it.
     *
     * **A user whose credentials will not decrypt is null, not an exception.**
     * The same judgement ConfigBackupEnvironment::stored() makes about an
     * unreadable secrets file: a review page that 500s tells an operator
     * nothing, and this is a state a real install can be in — an
     * APP_ENCRYPTION_KEY rotated without re-encrypting leaves rows nobody can
     * read. The caller turns null into "differs", which is both true and the
     * safe direction: it cannot be shown as `Unchanged`, and the disposition
     * beside it says the live user is being left alone regardless.
     *
     * Takes an id rather than a User because hydrating one is itself the risky
     * step — see ConfigBackupUserRestorer::existingId(). The find() belongs
     * inside the try for exactly that reason.
     *
     * @return array<string, mixed>|null
     */
    public function liveVersionOf(int $userId): ?array
    {
        try {
            $user = $this->users->find($userId);

            if (false === $user instanceof User || true === $user->isDeleted()) {
                return null;
            }

            return $this->exportUser($user);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function exportUser(User $user): array
    {
        return [
            'nameFirst' => $user->nameFirst,
            'nameLast'  => $user->nameLast,
            'jobTitle'  => $user->jobTitle,
            'phone'     => $user->phone,
            // The explicit list, not getRoles(): ROLE_USER is implied on the
            // way out of the entity and re-implied on the way in, and storing
            // the implication would make a restored user's row differ from an
            // identical one created by hand.
            'roles'      => array_values($user->roles),
            'password'   => $user->password,
            // What the browser stretches the password with before it can be
            // checked against that hash. Without it a restored account whose
            // hash is of an auth hash could never sign in again: the browser
            // would stretch with a salt the original never used. Null for an
            // account still on a hash of the password itself.
            'passwordKdf' => null === $user->kdfSalt ? null : [
                'salt'       => $user->kdfSalt,
                'iterations' => $user->kdfIterations,
            ],
            // A one-time password an administrator chose stays one-time.
            'passwordChangeRequired' => $user->passwordChangeRequired,
            // What the keyring hangs off, and for a keyring on the encryption
            // passphrase how the browser stretches it. The keyring travels
            // blob for blob below; without these its user keys would be
            // wrapped under a key no restored browser knows how to derive.
            'keyringRoot' => [
                'root'       => $user->keyringRoot->value,
                'salt'       => $user->passphraseSalt,
                'iterations' => $user->passphraseIterations,
            ],
            'locale'     => $user->locale,
            'timezone'   => $user->timezone,
            'appearance' => $user->appearance->toArray(),
            // Beside appearance and for the same reason: it is a fixed,
            // validated set with its own toArray(), so a field added to it
            // travels without a line being added here. That is exactly what
            // USER_SETTINGS' curated allowlist below does not give — it omits
            // several bag keys today with nothing catching it.
            'aiPreferences' => $user->aiPreferences->toArray(),
            // The third embeddable, and the one that was forgotten: what sorts
            // this person's mail into tabs, whether that overrules the
            // provider, and whether there are tabs at all. Carried the way the
            // two above are, so the next decision added to it travels too.
            'categorySorting' => $user->categorySorting->toArray(),
            // What a list row shows (#608). Five of these were in
            // `appearance` before; the restorer still reads them from there
            // for a document written before this key existed.
            'messageList' => $user->messageList->toArray(),
            'settings'   => $this->settingsOf($user),
            'createdAt'  => $user->createdAt->format(DateTimeInterface::ATOM),
            // Carried for the reason export() gives about deletedAt: being
            // switched off is a decision somebody took, and a restore honours
            // decisions. Left out, a document written on a host where an
            // account was suspended would put that account back able to sign
            // in — silently, on the one screen an operator reads to check that
            // the right file went in. Null for everybody who is not suspended,
            // and absent altogether from documents written before this existed,
            // which the restorer reads as the same thing.
            'deactivatedAt' => $user->deactivatedAt?->format(DateTimeInterface::ATOM),
            // An organisation mailbox's holder (#1092) comes back as one, so
            // it never becomes a person who could sign in.
            'mailboxHolder' => $user->mailboxHolder,
            'twoFactor'  => [
                // Decrypted here and re-encrypted on the way in; see the class
                // docblock. Anyone holding this can mint valid codes forever,
                // which is precisely why it is a credential and not a setting.
                'secret'        => $user->totpSecret,
                'confirmedAt'   => $user->totpConfirmedAt?->format(DateTimeInterface::ATOM),
                // SHA-256 digests already. Portable as they stand, and there is
                // nothing to re-encrypt.
                'recoveryCodes' => array_values($user->backupCodes),
            ],
            'appPasswords' => $this->exportAppPasswords($user),
            // Every blob exactly as stored, and nothing the server could open:
            // the user keys are wrapped under the person's password, the
            // address keys under passphrases wrapped under those. So a restore
            // with the password hash and its salt above opens with the same
            // password, and the file is no more sensitive for carrying them.
            'keyring'      => $this->exportKeyring($user),
            // Public keys, which are no secret — but which keys a person
            // pinned and which changed keys they turned down are decisions,
            // and losing them would silently reset every contact to
            // "unconfirmed".
            'contactKeys'  => $this->exportContactKeys($user),
            // Contacts' S/MIME certificates, for the same reason: which one is
            // in use for an address, and which wait, are decisions too.
            'contactCertificates' => $this->exportContactCertificates($user),
            'accounts'     => $this->exportAccounts($user),
            'integrations' => $this->exportIntegrations($user),
            'labels'       => $this->exportLabels($user),
            'inboxCategories' => $this->exportInboxCategories($user),
            // After the accounts, whose ids in this file each inbox names.
            'unifiedInboxes' => $this->exportUnifiedInboxes($user),
            'rules'        => $this->exportRules($user),
            'calendars'    => $this->exportCalendars($user),
            'shareLinks'   => $this->exportShareLinks($user),
            'bookingPages' => $this->exportBookingPages($user),
        ];
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * The keyring, as the browser left it. See exportUser() on why carrying it
     * costs nothing the password hash beside it does not already.
     *
     * The S/MIME certificates travel with it: their private keys are wrapped
     * under the user keys exactly as the address keys' tokens are.
     *
     * @return array{userKeys: list<array<string, mixed>>, addressKeys: list<array<string, mixed>>, smimeCertificates: list<array<string, mixed>>}
     */
    private function exportKeyring(User $user): array
    {
        $copies = [];

        foreach ($this->userKeyCopies->findForUser($user) as $copy) {
            $copies[$copy->userKey->id][] = [
                'kind'       => $copy->kind->value,
                'wrapped'    => $copy->wrapped,
                'label'      => $copy->label,
                'lastUsedAt' => $copy->lastUsedAt?->format(DateTimeInterface::ATOM),
                'createdAt'  => $copy->createdAt->format(DateTimeInterface::ATOM),
            ];
        }

        $userKeys = [];

        foreach ($this->userKeys->findForUser($user) as $userKey) {
            $userKeys[] = [
                'id'        => $userKey->id,
                'wrapped'   => $userKey->wrapped,
                'status'    => $userKey->status->value,
                'lockedAt'  => $userKey->lockedAt?->format(DateTimeInterface::ATOM),
                'createdAt' => $userKey->createdAt->format(DateTimeInterface::ATOM),
                'copies'    => $copies[$userKey->id] ?? [],
            ];
        }

        $addressKeys = [];

        foreach ($this->addressKeys->findForUser($user) as $key) {
            $addresses = [];

            foreach ($key->bindings as $binding) {
                $addresses[] = ['email' => $binding->email, 'primary' => $binding->isPrimary];
            }

            $addressKeys[] = [
                'userKeyId'             => $key->userKey->id,
                'fingerprint'           => $key->fingerprint,
                'publicKey'             => $key->publicKey,
                'privateKey'            => $key->privateKey,
                'token'                 => $key->token,
                'origin'                => $key->origin->value,
                'status'                => $key->status->value,
                'expiresAt'             => $key->expiresAt?->format(DateTimeInterface::ATOM),
                'revocationCertificate' => $key->revocationCertificate,
                'firstUsedAt'           => $key->firstUsedAt?->format(DateTimeInterface::ATOM),
                'createdAt'             => $key->createdAt->format(DateTimeInterface::ATOM),
                'addresses'             => $addresses,
                // Phase 6g: the revocation made when the key was marked
                // compromised, and where the key is published — so a restored
                // installation still knows which servers to send it to.
                'revokedPublicKey'      => $key->revokedPublicKey,
                'publications'          => array_map(static fn (KeyPublication $row): array => [
                    'host'      => $row->host,
                    'email'     => $row->email,
                    'state'     => $row->state->value,
                    'checkedAt' => $row->checkedAt->format(DateTimeInterface::ATOM),
                ], $this->publications->findForKey($key)),
            ];
        }

        $smimeCertificates = [];

        foreach ($this->smimeCertificates->findForUser($user) as $certificate) {
            $smimeCertificates[] = [
                'userKeyId'   => $certificate->userKey->id,
                'fingerprint' => $certificate->fingerprint,
                'certificate' => $certificate->certificate,
                'chain'       => $certificate->chain,
                'privateKey'  => $certificate->privateKey,
                'addresses'   => $certificate->addresses,
                'subject'     => $certificate->subject,
                'issuer'      => $certificate->issuer,
                'notBefore'   => $certificate->notBefore->format(DateTimeInterface::ATOM),
                'notAfter'    => $certificate->notAfter->format(DateTimeInterface::ATOM),
                'status'      => $certificate->status->value,
                'createdAt'   => $certificate->createdAt->format(DateTimeInterface::ATOM),
            ];
        }

        // Receiving keys (#1032), which the copies of shared mailbox keys in
        // the database section are wrapped to.
        $receivingKeys = [];

        foreach ($this->receivingKeys->findForUser($user) as $key) {
            $receivingKeys[] = [
                'userKeyId'   => $key->userKey->id,
                'fingerprint' => $key->fingerprint,
                'publicKey'   => $key->publicKey,
                'privateKey'  => $key->privateKey,
                'token'       => $key->token,
                'createdAt'   => $key->createdAt->format(DateTimeInterface::ATOM),
            ];
        }

        return ['userKeys' => $userKeys, 'addressKeys' => $addressKeys, 'smimeCertificates' => $smimeCertificates, 'receivingKeys' => $receivingKeys];
    }

    /**
     * Contacts' S/MIME certificates, row for row.
     *
     * @return list<array<string, mixed>>
     */
    private function exportContactCertificates(User $user): array
    {
        $rows = [];

        foreach ($this->contactCertificates->findForUser($user) as $certificate) {
            $rows[] = [
                'email'       => $certificate->email,
                'fingerprint' => $certificate->fingerprint,
                'certificate' => $certificate->certificate,
                'verified'    => $certificate->verified,
                'status'      => $certificate->status->value,
                'subject'     => $certificate->subject,
                'issuer'      => $certificate->issuer,
                'notBefore'   => $certificate->notBefore->format(DateTimeInterface::ATOM),
                'notAfter'    => $certificate->notAfter->format(DateTimeInterface::ATOM),
                'firstSeenAt' => $certificate->firstSeenAt->format(DateTimeInterface::ATOM),
                'lastSeenAt'  => $certificate->lastSeenAt->format(DateTimeInterface::ATOM),
            ];
        }

        return $rows;
    }

    /**
     * Contacts' keys, row for row, preferences and pins included.
     *
     * @return list<array<string, mixed>>
     */
    private function exportContactKeys(User $user): array
    {
        $rows = [];

        foreach ($this->contactKeys->findForUser($user) as $key) {
            $rows[] = [
                'email'       => $key->email,
                'fingerprint' => $key->fingerprint,
                'publicKey'   => $key->publicKey,
                'origin'      => $key->origin->value,
                'originHost'  => $key->originHost,
                'status'      => $key->status->value,
                'pinned'      => $key->pinned,
                'expiresAt'   => $key->expiresAt?->format(DateTimeInterface::ATOM),
                'firstSeenAt' => $key->firstSeenAt->format(DateTimeInterface::ATOM),
                'lastSeenAt'  => $key->lastSeenAt->format(DateTimeInterface::ATOM),
                'encrypt'     => $key->encrypt->value,
                'sign'        => $key->sign->value,
                'scheme'      => $key->scheme->value,
            ];
        }

        return $rows;
    }

    /**
     * The app passwords, as hashes.
     *
     * These are what keeps JMAP clients working after a restore, and they are
     * the one credential here that could not be reissued even in principle: the
     * plaintext was shown once, at creation, and nothing has held it since. A
     * restore that dropped them would silently sign out every phone the
     * installation had.
     *
     * Revoked ones travel too, carrying their `revokedAt`. A revocation is a
     * decision, and a row that came back unrevoked would be a working
     * credential somebody had deliberately killed.
     *
     * @return list<array<string, mixed>>
     */
    private function exportAppPasswords(User $user): array
    {
        $exported = [];

        foreach ($this->apiTokens->findForUser($user) as $token) {
            if (false === $token instanceof ApiToken) {
                continue;
            }

            $exported[] = [
                'name'       => $token->name,
                'tokenHash'  => $token->tokenHash,
                'hint'       => $token->hint,
                'lastUsedAt' => $token->lastUsedAt?->format(DateTimeInterface::ATOM),
                'revokedAt'  => $token->revokedAt?->format(DateTimeInterface::ATOM),
                'createdAt'  => $token->createdAt->format(DateTimeInterface::ATOM),
                // What the credential may do. Carried because a restore that
                // dropped it would grant everything back — a read-only token
                // somebody deliberately limited would come back able to delete.
                // A file written before scopes existed has no such key, which
                // the restorer reads as "all of them", matching the migration.
                'scopes'     => ApiTokenScope::toStored($token->grantedScopes),
            ];
        }

        return $exported;
    }

    /**
     * The mailboxes, with the credentials that open them and nothing about what
     * was ever in them.
     *
     * Everything below the service switches on the entity is sync state and is absent by
     * design — see the class docblock. What is here is exactly what the
     * "Add mail account" form asks for, plus the OAuth tokens a provider handed
     * back, which are worth more than the form's answers: a restored refresh
     * token means the new install is connected the moment it starts, and a lost
     * one means every user re-authorising with Google by hand.
     *
     * @return list<array<string, mixed>>
     */
    private function exportAccounts(User $user): array
    {
        $exported = [];

        foreach ($this->accounts->findForUserOrdered($user) as $account) {
            if (false === $account instanceof Account) {
                continue;
            }

            $exported[] = [
                'id'                => $account->id,
                'name'              => $account->name,
                'email'             => $account->email,
                'sortOrder'         => $account->sortOrder,
                'isPrimary'         => $account->isPrimary,
                // The account's dot colour — handed out at creation, then
                // whatever the user picked — which is not recoverable from
                // anything else in this file: restore it and every account
                // keeps the mark the user recognises it by; leave it out and
                // they all come back sharing colour 0.
                'colorIndex'        => $account->colorIndex,
                // The user's own colour, when they picked one (#638). Absent
                // from older files, which restore with the palette entry above.
                'customColor'       => $account->customColor,
                'imapHost'          => $account->imapHost,
                'imapPort'          => $account->imapPort,
                'imapEncryption'    => $account->imapEncryption,
                'smtpHost'          => $account->smtpHost,
                'smtpPort'          => $account->smtpPort,
                'smtpEncryption'    => $account->smtpEncryption,
                'username'          => $account->username,
                'password'          => $account->password,
                'smtpPassword'      => $account->smtpPassword,
                'smtpUsername'      => $account->smtpUsername,
                'authType'          => $account->authType,
                'oauthProvider'     => $account->oauthProvider,
                'oauthAccessToken'  => $account->oauthAccessToken,
                'oauthRefreshToken' => $account->oauthRefreshToken,
                'oauthTokenExpiry'  => $account->oauthTokenExpiry?->format(DateTimeInterface::ATOM),
                // By name, as the database section keys the sign-ins (#1083).
                'organisationSignIn' => $account->organisationSignIn?->name,
                // Not sync state, though it sits among things that are: it
                // describes what the provider granted to the refresh token this
                // file carries, so it belongs to the token and moves hosts with
                // it. Left behind, every restored connection reads "not known"
                // again and the health card built on it goes quiet for
                // connections that are working fine.
                'oauthGrantedScopes' => $account->oauthGrantedScopes,
                // Three switches since #575, four since #628. The old single
                // `isActive` is not written any more; the restorer still reads
                // it from files made before, as what it governed — mail and
                // contacts.
                'mailEnabled'       => $account->mailEnabled,
                'sendEnabled'       => $account->sendEnabled,
                'calendarEnabled'   => $account->calendarEnabled,
                'contactsEnabled'   => $account->contactsEnabled,
                'tasksEnabled'      => $account->tasksEnabled,
                'pushEnabled'       => $account->pushEnabled,
                // Set up by an administrator, and put away by its owner (#988).
                'managed'           => $account->managed,
                'hidden'            => $account->hidden,
                // The addresses an administrator put in the Web Key Directory (#1035).
                'wkdPublished'      => $account->wkdPublished,
                // Another account's id, put back once they all exist.
                'gmailCollectedBy'  => $account->gmailCollectedBy?->id,
                'settings'          => $this->settingsOfAccount($account),
                'aliases'           => $this->exportAliases($account),
            ];
        }

        return $exported;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportAliases(Account $account): array
    {
        $exported = [];

        foreach ($account->aliases as $alias) {
            if (false === $alias instanceof EmailAlias) {
                continue;
            }

            $exported[] = [
                'address'     => $alias->address,
                'displayName' => $alias->displayName,
                'otherNames'  => $alias->otherNames,
                'status'      => $alias->status->value,
                'source'      => $alias->source->value,
                // The two per-alias overrides travel INSIDE the alias rather
                // than in the account's settings bag, and that is the whole
                // reason they travel at all. They live in the bag under keys
                // that embed the alias's row id — `compose.signature.alias.41`
                // — and an id from this database names somebody else's alias on
                // the target, or nothing. An exact-key allowlist cannot carry a
                // key whose name is data, so ACCOUNT_SETTINGS never did, and
                // every alias signature an operator had written was quietly
                // dropped by a restore.
                //
                // Written back under the new id once the aliases have ids —
                // {@see ConfigBackupUserRestorer::applyAliasOverrides()}, which
                // is the same post-flush remap `calendar.target_id` gets.
                'signature'          => $account->getSetting(Account::signatureAliasSetting($alias->id ?? 0)),
                'readReceiptDefault' => $account->getSetting(Account::readReceiptAliasSetting($alias->id ?? 0)),
                'defaultBcc'         => $account->getSetting(Account::defaultBccAliasSetting($alias->id ?? 0)),
                'defaultReplyTo'     => $account->getSetting(Account::defaultReplyToAliasSetting($alias->id ?? 0)),
            ];
        }

        return $exported;
    }

    /**
     * The per-user integrations — a Nextcloud, an Immich — with their secrets.
     *
     * Distinct from the `integrationProviders` table the database section
     * already carried: that one is the operator's app registration, one row per
     * provider for the whole install, and this one is a person's connection to
     * their own server, with their own token on it.
     *
     * `lastCheckedAt` and `lastError` are left behind: they are this install's
     * verdict on reaching a host from where it stands.
     *
     * @return list<array<string, mixed>>
     */
    private function exportIntegrations(User $user): array
    {
        $exported = [];

        foreach ($this->integrations->findForUserOrdered($user) as $integration) {
            if (false === $integration instanceof Integration) {
                continue;
            }

            $exported[] = [
                'id'                => $integration->id,
                'provider'          => $integration->provider->value,
                'name'              => $integration->name,
                'baseUrl'           => $integration->baseUrl,
                'username'          => $integration->username,
                'secret'            => $integration->secret,
                'oauthAccessToken'  => $integration->oauthAccessToken,
                'oauthRefreshToken' => $integration->oauthRefreshToken,
                'oauthTokenExpiry'  => $integration->oauthTokenExpiry?->format(DateTimeInterface::ATOM),
                'oauthGrantedScopes' => $integration->oauthGrantedScopes,
                'isActive'          => $integration->isActive,
                'settings'          => $integration->settings,
            ];
        }

        return $exported;
    }

    /**
     * Labels, as a flat list carrying each one's parent id.
     *
     * Flat rather than nested because the restorer has to create them in an
     * order the foreign key allows anyway, and a nested document would encode
     * that order twice — once in the shape and once in the ids — with no way to
     * tell which the importer used when they disagreed.
     *
     * System labels (those with a role) travel with their role. They are
     * find-or-created lazily by LabelResolver during sync, so a restore that
     * skipped them would work; it would also lose the colour and the sort order
     * somebody chose for their Inbox.
     *
     * A shared mailbox's own labels (#1014) travel with its owner, as the
     * mailbox does, each carrying the mailbox's id under accountId; a person's
     * labels carry none.
     *
     * @return list<array<string, mixed>>
     */
    private function exportLabels(User $user): array
    {
        $labels = $this->labels->findForUser($user);

        foreach ($user->accounts as $account) {
            if (true === $account->ownsLabels) {
                array_push($labels, ...$this->labels->findForAccountTreeOrdered($account));
            }
        }

        $exported = [];

        foreach ($labels as $label) {
            if (false === $label instanceof Label) {
                continue;
            }

            $row = [
                'id'        => $label->id,
                'parentId'  => $label->parent?->id,
                'name'      => $label->name,
                'role'      => $label->role?->value,
                'color'     => $label->color,
                'isVisible' => $label->isVisible,
                'sortOrder' => $label->sortOrder,
            ];

            if (null !== $label->account) {
                $row['accountId'] = $label->account->id;
            }

            $exported[] = $row;
        }

        return $exported;
    }

    /**
     * The inbox tabs the person made themselves, in the order their strip draws
     * them.
     *
     * With each one's id, for the reason labels carry theirs: a filter's "File in
     * category" action names a category by that number, and the restorer rewrites
     * it to the id the new row is given. Without these rows the filter would file
     * into nothing, which is why they travel BEFORE the rules in the document.
     *
     * @return list<array<string, mixed>>
     */
    private function exportInboxCategories(User $user): array
    {
        $exported = [];

        foreach ($this->inboxCategories->findForUserOrdered($user) as $category) {
            // THE BUILT-IN ROWS TRAVEL TOO, not only the tabs the reader made.
            // Their description is the reader's own wording — the text the
            // assistant chooses by — and a restore that dropped it would put
            // every built-in back to the shipped sentence. `providerKey` is how
            // the restorer knows the row stands for a category rather than
            // being a tab of the reader's own, and `isPrimary` which one cannot
            // be deleted.
            $exported[] = [
                'id'          => $category->id,
                'name'        => $category->name,
                'description' => $category->description,
                'providerKey' => $category->providerKey,
                'isPrimary'   => $category->isPrimary,
            ];
        }

        return $exported;
    }

    /**
     * The person's unified inboxes (#265) in sidebar order — name, icon,
     * whether it is the catch-all Other — with the accounts each one was
     * assigned, by their ids in this file's `accounts`. The restorer rewrites
     * those to the accounts it creates.
     *
     * Only the assignments that were made: an account that was never moved is
     * in the first inbox by rule, carries no row, and comes back the same way.
     * A person who never opened the settings has no rows at all, exports an
     * empty list, and is given the starting rows on their first page, as
     * before the backup.
     *
     * @return list<array<string, mixed>>
     */
    private function exportUnifiedInboxes(User $user): array
    {
        $assigned = $this->unifiedInboxAccounts->assignedAccountIdsByInbox($user);
        $exported = [];

        foreach ($this->unifiedInboxes->findForUserOrdered($user) as $inbox) {
            $exported[] = [
                // For the workspaces and sidebars that name it (#783), which
                // the restore rewrites to the group it becomes.
                'id'         => (int) $inbox->id,
                'name'       => $inbox->name,
                'icon'       => $inbox->icon,
                'isOther'    => $inbox->isOther,
                'accountIds' => $assigned[(int) $inbox->id] ?? [],
            ];
        }

        return $exported;
    }

    /**
     * Filters, with their condition trees and action lists carried verbatim.
     *
     * Verbatim except for the ids inside them, which is the whole difficulty:
     * a condition can say `hasLabel: 41` and an action `labelId: 41` or
     * `integrationId: 7`, and those numbers are rows in the source database.
     * They are exported as they are and rewritten on the way in — see
     * {@see ConfigBackupUserRestorer}, which owns the remap so that the
     * knowledge of which keys hold ids lives in one place.
     *
     * The run state is not exported. "Apply to existing mail" is a job that ran
     * over messages that are not here.
     *
     * @return list<array<string, mixed>>
     */
    private function exportRules(User $user): array
    {
        $exported = [];

        // And the own rules of their mailboxes that own them (#1016), which go
        // where the mailbox goes.
        $mailboxRules = [];

        foreach ($this->accounts->findForUserOrdered($user) as $account) {
            if (true === $account->ownsLabels) {
                $mailboxRules = [...$mailboxRules, ...$this->rules->findForMailboxOrdered($account)];
            }
        }

        foreach ([...$this->rules->findForUserOrdered($user), ...$mailboxRules] as $rule) {
            if (false === $rule instanceof MailRule) {
                continue;
            }

            $exported[] = [
                'name'           => $rule->name,
                'accountId'      => $rule->account?->id,
                'mailbox'        => $rule->ofMailbox,
                'conditions'     => $rule->conditions,
                'actions'        => $rule->actions,
                'isEnabled'      => $rule->isEnabled,
                'sortOrder'      => $rule->sortOrder,
                'stopProcessing' => $rule->stopProcessing,
            ];
        }

        return $exported;
    }

    /**
     * Calendars as *sources*, never as contents.
     *
     * A subscribed calendar has no URL or password of its own: it is a row with
     * `role = Remote`, a `remoteId`, and an `integration_id` pointing at the
     * Integration that holds the base URL and the credential. So restoring a
     * CalDAV subscription is restoring these two rows together, and the
     * integration is exported above with its secret for exactly that reason.
     *
     * `syncToken`, `lastSyncedAt`, `lastSyncError` and the four push-channel
     * columns stay behind. The push channel is the sharpest of them: it is a
     * live registration with Google naming the *old* instance's webhook URL and
     * carrying the shared secret that authenticates it. Restored, it would
     * describe a subscription the new install does not have and cannot renew.
     *
     * @return list<array<string, mixed>>
     */
    private function exportCalendars(User $user): array
    {
        $exported = [];

        foreach ($this->calendars->findForUser($user) as $calendar) {
            if (false === $calendar instanceof Calendar) {
                continue;
            }

            $exported[] = [
                'id'            => $calendar->id,
                'accountId'     => $calendar->account?->id,
                'integrationId' => $calendar->integration?->id,
                'name'          => $calendar->name,
                'color'         => $calendar->color,
                'timeZone'      => $calendar->timeZone,
                'role'          => $calendar->role->value,
                'isVisible'     => $calendar->isVisible,
                'isDefault'     => $calendar->isDefault,
                'isReadOnly'    => $calendar->isReadOnly,
                'sortOrder'     => $calendar->sortOrder,
                'remoteId'      => $calendar->remoteId,
                'settings'      => $calendar->settings,
            ];
        }

        return $exported;
    }

    /**
     * Published calendar links, by their token digest.
     *
     * The digest is what makes this worth carrying: the URL somebody mailed to
     * their team is `…/share/<token>`, the row stores only SHA-256 of that
     * token, and the check is a digest comparison. Carry the digest and every
     * link that was ever handed out keeps working after the move; regenerate
     * and every one of them 404s with nobody able to say why.
     *
     * It is also why the digest is not a secret worth withholding from the
     * file — it cannot be turned back into a URL. The token itself was never
     * stored and is not here.
     *
     * @return list<array<string, mixed>>
     */
    private function exportShareLinks(User $user): array
    {
        $exported = [];

        foreach ($this->shareLinks->findForUser($user) as $link) {
            if (false === $link instanceof CalendarShareLink) {
                continue;
            }

            $calendarIds = [];

            foreach ($link->calendars as $calendar) {
                if ($calendar instanceof Calendar) {
                    $calendarIds[] = $calendar->id;
                }
            }

            $exported[] = [
                'name'        => $link->name,
                'tokenDigest' => $link->tokenDigest,
                'details'     => $link->details,
                'windowMode'  => $link->windowMode->value,
                'rollingDays' => $link->rollingDays,
                'startsOn'    => $link->startsOn?->format('Y-m-d'),
                'endsOn'      => $link->endsOn?->format('Y-m-d'),
                'revokedAt'   => $link->revokedAt?->format(DateTimeInterface::ATOM),
                'calendarIds' => $calendarIds,
            ];
        }

        return $exported;
    }

    /**
     * Booking pages, on the same reasoning as share links: the digest is the
     * published URL's only surviving half, and dropping it breaks every link.
     *
     * `CalendarBooking` rows — the appointments people actually made — are
     * event data and are not here.
     *
     * @return list<array<string, mixed>>
     */
    private function exportBookingPages(User $user): array
    {
        $exported = [];

        foreach ($this->bookingPages->findForUser($user) as $page) {
            if (false === $page instanceof BookingPage) {
                continue;
            }

            $busyCalendarIds = [];

            foreach ($page->busyCalendars as $calendar) {
                if ($calendar instanceof Calendar) {
                    $busyCalendarIds[] = $calendar->id;
                }
            }

            $exported[] = [
                'name'            => $page->name,
                'description'     => $page->description,
                'tokenDigest'     => $page->tokenDigest,
                'isEnabled'       => $page->isEnabled,
                'timeZone'        => $page->timeZone,
                'weekdays'        => $page->weekdays,
                'startMinute'     => $page->startMinute,
                'endMinute'       => $page->endMinute,
                'slotMinutes'     => $page->slotMinutes,
                'bufferMinutes'   => $page->bufferMinutes,
                'noticeMinutes'   => $page->noticeMinutes,
                'horizonDays'     => $page->horizonDays,
                'calendarId'      => $page->calendar->id,
                'busyCalendarIds' => $busyCalendarIds,
            ];
        }

        return $exported;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsOf(User $user): array
    {
        $settings = [];

        foreach (self::USER_SETTINGS as $key) {
            $value = $user->getSetting($key);

            if (null !== $value) {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsOfAccount(Account $account): array
    {
        $settings = [];

        foreach (self::ACCOUNT_SETTINGS as $key) {
            $value = $account->getSetting($key);

            if (null !== $value) {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }
}
