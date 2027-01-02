<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\Enum\Account\AccountService;
use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Domain\Enum\Account\IncomingProtocol;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Account\Pop3DeleteMode;
use App\Domain\Model\AccountModel;
use App\Entity\User\User;
use App\Infrastructure\Doctrine\Type\EncryptedStringType;
use App\Repository\Mail\Account\AccountRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use App\Domain\Trait\TimestampableTrait;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AccountRepository::class)]
#[ORM\Index(name: 'idx_account_gmail_collected_by', columns: ['gmail_collected_by_id'])]
#[ORM\HasLifecycleCallbacks]
class Account extends AccountModel
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $name = null;

    /**
     * What the user calls this account (#673): "Alerts", "Non-profit",
     * "Personal". Shown wherever plMail names the account — the sidebar, the
     * account lists, the corner of a message row, the apps — instead of its
     * address. See $label.
     *
     * Not $name, which is the sender name mail goes out under, and not the
     * address, which is fixed once the account exists (#666): a nickname is
     * how an account is renamed without changing who it is. Null shows the
     * address, as every account did before.
     */
    #[ORM\Column(length: self::NICKNAME_MAX_LENGTH, nullable: true)]
    public ?string $nickname = null;

    public const int NICKNAME_MAX_LENGTH = 40;

    /**
     * Where the account sits in the user's own arrangement of the list.
     *
     * DISPLAY ONLY. It used to decide two other things as well — which account
     * was primary and which colour the account wore — so tidying the list by
     * dragging a row silently reassigned the address Compose sent from, and
     * repainted every account dot in the app. Both now live in fields of their
     * own; this one moves rows and nothing else.
     */
    #[ORM\Column(options: ['default' => 0])]
    public int $sortOrder = 0;

    /**
     * The account Compose starts from. Exactly one per user, chosen explicitly.
     *
     * Derived from sortOrder === 0 until it was found that a drag rewrote it,
     * which is not something a person tidying a list is asking for and which
     * the UI never mentioned. AccountCreator::ensurePrimary() keeps the "exactly
     * one" part true across creation and deletion.
     */
    #[ORM\Column]
    public bool $isPrimary = false;

    /**
     * Which entry of the account palette this account paints its dot with.
     *
     * Handed out at creation and then changed ONLY by the user, from the colour
     * swatch on the account's row (AccountController::colour()) — never as a
     * side effect of anything else, and that is the whole point of it. The dot
     * was keyed off sortOrder, so a reorder swapped the colours of two accounts:
     * the mark whose only job is "this is the same account you saw on that
     * message" changed meaning under the user, on the sidebar and on every list
     * row at once. Reordering, choosing a primary and resequencing must leave
     * it alone.
     *
     * Dense and lowest-free at creation, so the first eight accounts start out
     * guaranteed distinct, which is why sortOrder was used in the first place.
     * That is a property of the handing-out and not an invariant: the user may
     * give two accounts the same colour on purpose, so nothing may assume the
     * values are unique.
     */
    #[ORM\Column(options: ['default' => 0])]
    public int $colorIndex = 0;

    /**
     * A colour of the user's own, as `#rrggbb`, worn instead of the palette
     * entry while it is set (#638).
     *
     * The eight palette entries are chosen to be told apart by most people,
     * and "most" is the problem: a colour-blind user could not find three of
     * them that they could tell apart, and had no way to pick one that they
     * could. So the palette stays the default, and this is the way out of it.
     *
     * Beside $colorIndex rather than replacing it. The palette entries are a
     * light AND a dark shade each, picked per theme; a custom colour is one
     * value on every theme, which is what the user asked for and what they
     * check against the contrast readout in the picker. Keeping the index
     * also means choosing a palette entry again is a plain "clear this", and
     * nothing that hands out or restores $colorIndex has to know about it.
     *
     * Always lower case and always the full six digits: AccountController::
     * colour() refuses anything else, so a template may print it as a CSS
     * colour without escaping it into anything but an attribute.
     */
    #[ORM\Column(length: 7, nullable: true)]
    public ?string $customColor = null;

    /**
     * The picture this account's address and its aliases wear (#707), as the
     * file name AvatarStorage gave it under pictureStorageKey(); null for the
     * owner's profile picture, as before.
     *
     * Someone with six accounts sees the same face on every one of their own
     * messages, so a conversation two of them took part in cannot tell which
     * one wrote. A file name rather than a flag because the name is random per
     * upload, and SenderPictureReference versions its URL by it.
     */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $picture = null;

    /** The folder AvatarStorage keeps this account's picture in, apart from any user's. */
    public static function pictureStorageKey(int $accountId): string
    {
        return 'account-' . $accountId;
    }

    /**
     * What $customColor may hold: `#` and six hex digits. Not the three-digit
     * short form, and not a colour name — one spelling, so two accounts in the
     * same colour store the same string and the picker can mark which one is on.
     */
    public const string CUSTOM_COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    #[ORM\ManyToOne(inversedBy: 'accounts')]
    #[ORM\JoinColumn(nullable: false)]
    public ?User $usr = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $email = null;

    /**
     * How this account's incoming mail is read.
     *
     * A column of its own since POP3 was added, rather than a fourth value on
     * $authType: authType answers "how are the credentials presented", and a
     * POP3 account presents a password exactly as an IMAP one does. What
     * changes is the protocol underneath, and everything downstream that
     * reads this belongs to one protocol or the other.
     *
     * Defaults to IMAP at the database level so every row that existed before
     * the column — all of them IMAP, Gmail or Graph — reads as what it is
     * without a backfill. Gmail and Microsoft accounts are API-synced and
     * never open this connection; they carry Imap because it predates the
     * column and nothing reads it for them.
     */
    #[ORM\Column(length: 10, options: ['default' => IncomingProtocol::Imap->value], enumType: IncomingProtocol::class)]
    public IncomingProtocol $incomingProtocol = IncomingProtocol::Imap;

    /**
     * The incoming server, whichever protocol it speaks.
     *
     * Still called imapHost because the column is, and because renaming it
     * would touch every template, form field and export for a name that is
     * only ever read after $incomingProtocol has said what is on the other
     * end. The form labels it by protocol; nothing user-facing says "IMAP"
     * for a POP3 account.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $imapHost = null;

    #[ORM\Column(nullable: true)]
    public ?int $imapPort = null;

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $imapEncryption = null;

    #[ORM\Column(length: 255)]
    public ?string $username = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    public ?string $password = null;

    /**
     * A password for sending, where the server wants a different one than for
     * reading. Null — which is nearly always — means there is one password and
     * it is $password.
     *
     * Zoho hands out an app password per protocol, and some hosts front their
     * SMTP with a relay that has credentials of its own. Until this existed
     * such an account could be added and would sync, and every send failed on
     * authentication with nothing in the form to put the second password in
     * (#42).
     *
     * The username may differ too, since #660: see $smtpUsername. Read
     * through $sendingPassword, never directly, by anything that sends.
     */
    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    public ?string $smtpPassword = null;

    /**
     * What SMTP authenticates with: the sending password if the account has
     * one, the account's password otherwise.
     *
     * Virtual, and the one place the fallback is written, so a sender cannot
     * read $password by habit and work for every account but the ones this
     * was added for. An empty string counts as "has none": that is what a
     * form field left blank submits.
     */
    public ?string $sendingPassword {
        get => null !== $this->smtpPassword && '' !== $this->smtpPassword
            ? $this->smtpPassword
            : $this->password;
    }

    /**
     * A username for sending, where SMTP signs in as somebody else than the
     * mailbox does. Null — again nearly always — means $username (#660).
     *
     * A mailbox at one host sending through another host's relay (a web
     * host's mailbox sent out through a deliverability service, a self-hosted
     * server sent out through a smarthost) signs in to that relay with an
     * account of the relay's. #42 gave such an account its own password; the
     * username stayed shared, so the relay was still asked for the mailbox's
     * name and refused it.
     *
     * Behind the same "different sign-in for sending" switch as the password,
     * and left blank there it is the account's username: a server that only
     * wants a second password needs nothing typed twice. Not a secret, so a
     * plain column. Read through $sendingUsername by anything that sends.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $smtpUsername = null;

    /**
     * What SMTP signs in as: the sending username if the account has one, the
     * account's username otherwise. The one place that fallback is written,
     * for the same reason as $sendingPassword's.
     */
    public ?string $sendingUsername {
        get => null !== $this->smtpUsername && '' !== trim($this->smtpUsername)
            ? $this->smtpUsername
            : $this->username;
    }

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $smtpHost = null;

    #[ORM\Column(nullable: true)]
    public ?int $smtpPort = null;

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $smtpEncryption = null;

    #[ORM\Column(length: 20)]
    public ?string $authType = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $oauthProvider = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    public ?string $oauthAccessToken = null;

    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    public ?string $oauthRefreshToken = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $oauthTokenExpiry = null;

    /**
     * The organisation sign-in this account's tokens come from (#1083), in
     * place of a person's: no refresh token, and OAuthTokenManager asks the
     * sign-in again when the token runs out. Deleting a sign-in in use is
     * refused, so the link cannot dangle.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    public ?OrganisationSignIn $organisationSignIn = null;

    /**
     * The scopes the provider actually GRANTED, as it spelled them.
     *
     * Not the scopes we asked for — those are a constant and live on
     * MailProvider. This is the answer, and it is routinely narrower than the
     * question: Google lets a user decline calendar access on the consent
     * screen and still hands back a working token, and a Microsoft tenant can
     * be configured to withhold the same permission.
     *
     * Stored because the difference is otherwise learned days later, as
     * calendars that "stopped syncing" with a 403 — see
     * MailProvider::grantsCalendarAccess() and the health card built from it.
     *
     * Null on an account connected before this was recorded, and on one that
     * does not use OAuth at all. Null means "not known", never "nothing
     * granted": nothing may be reported as missing on the strength of it.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $oauthGrantedScopes = null;

    /**
     * Why the provider last refused a change we tried to push, permanently.
     *
     * Set when an export is turned away for a reason that will not change on
     * its own — insufficient scopes, above all. Cleared by the next export that
     * works, so it describes the present rather than a bad afternoon.
     *
     * It exists because the alternative is silence. A refused export leaves the
     * change applied HERE and nowhere else: marking five thousand conversations
     * read succeeds on screen, never reaches Gmail, and is undone by the next
     * sync — with nothing but a log line to say why. This is what the health
     * page reads to say it out loud.
     *
     * Null on an account that has never had one refused, which is almost all of
     * them.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $exportRefusedReason = null;

    /**
     * Whether plMail talks to the incoming mail server for this account: syncs
     * it, listens for push, and carries changes back (#575). Sending is
     * $sendEnabled, its own switch since #628.
     *
     * The column that used to be `is_active`, renamed for what it always did —
     * the calendars never read it, so "switched off" only ever meant the mail.
     * Off keeps the mail that is already here: the account stays in the sidebar
     * while it holds any, and its own pages list it. What it leaves is
     * everything unified — the shared inboxes, the badge counts, search across
     * accounts, new-mail notifications — and every path to the server, in both
     * directions. See AccountService for the rule all three switches share.
     */
    #[ORM\Column(options: ['default' => true])]
    public bool $mailEnabled = true;

    /**
     * Set up by an administrator for its owner (#988), rather than added by
     * the owner. The owner keeps everything that is theirs to keep — the name
     * shown, the signature, the colour, labels and rules — but cannot remove
     * it, only hide it, and changes its server settings only where the policy
     * PolicyKey::ManagedServerSettings allows. Nobody reads its password back,
     * the administrator included: the form leaves it empty and keeps the
     * stored one unless a new one is typed.
     *
     * While team features are off it is an ordinary mailbox: removable and
     * editable like any other.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $managed = false;

    /**
     * Hidden by its owner (#988): the way to put away a mailbox they cannot
     * remove. Unlike switching mail off it keeps syncing, so the mailbox is
     * current the moment it is shown again and stays current for anybody it
     * is shared with (#597). What it leaves is what the owner sees: the
     * sidebar, the lists and their counts, search, the senders in Compose and
     * new-mail notifications. Settings → Accounts still lists it, with the
     * switch to show it again.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $hidden = false;

    /**
     * Its custom labels are its own rather than its owner's (#1014): set by
     * MailboxLabels::adopt(), and from then on the sync files its folders
     * under labels of the mailbox, which every member sees and which stay
     * when somebody's access goes. Every mailbox is adopted since #1347 — when
     * it is added, or by MailboxLabelsUpgradeTask for one added before — so
     * false is only an account that task has not reached yet.
     *
     * Never cleared. Pausing team features or taking the last access row away
     * leaves the labels where they are — the owner still reaches them as a
     * member with every right — rather than moving them back and forth.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $ownsLabels = false;

    /**
     * Whose custom labels this mailbox's folders and tags are: the mailbox's
     * own once it owns labels, else its owner's.
     */
    public User|Account|null $labelOwner {
        get => true === $this->ownsLabels ? $this : $this->usr;
    }

    /**
     * The Gmail account that collects this account's mail (Gmailify), said by
     * its owner. Null, the default, when none does.
     *
     * It used to be worked out: any other account whose address stood in a
     * message's headers was taken for one Gmail collects for. An iCloud account
     * added under the Gmail address, because the Apple ID is that address, was
     * handed the whole Gmail mailbox that way (#842): Gmail stamps its own
     * address on everything, and nothing in a message tells a login name from
     * a mailbox. Only the person knows, so the person says.
     *
     * On the collected account and not on the Gmail one, which is where the
     * switch used to be: there, one switch covered every other account, and
     * turning it on for one claimed mail for all of them.
     *
     * Written through GmailCollection, which also takes the links off when it
     * is cleared.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'gmail_collected_by_id', nullable: true, onDelete: 'SET NULL')]
    public ?self $gmailCollectedBy = null;

    /**
     * Whether this account is offered as a sender and whether anything leaves
     * through it — composed mail, scheduled sends, read receipts (#628).
     *
     * Apart from $mailEnabled so either half can exist alone: an SMTP relay
     * with no mailbox behind it, or a mailbox whose provider offers no SMTP.
     * Off is not a pause of something queued — a draft that comes due on an
     * account that cannot send is refused and says why on the draft, as it
     * did when mail as a whole was off.
     */
    #[ORM\Column(options: ['default' => true])]
    public bool $sendEnabled = true;

    /**
     * Whether this account's calendars sync. Off holds them still: the events
     * stay, a local edit waits as pending, and both go out when it is on again.
     */
    #[ORM\Column(options: ['default' => true])]
    public bool $calendarEnabled = true;

    /** The same, for the account's address books. */
    #[ORM\Column(options: ['default' => true])]
    public bool $contactsEnabled = true;

    /**
     * The same, for its Microsoft To Do lists. Off by default, unlike the others:
     * an account connected before To Do was asked for has no grant for it.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $tasksEnabled = false;

    /**
     * The services that are switched on, in AccountService order.
     *
     * Virtual: it is the columns above read together, for the places
     * that want them as a set — the OAuth scopes asked for, the health check
     * that measures a grant against what it should cover.
     *
     * @var list<AccountService>
     */
    public array $services {
        get => array_values(array_filter(
            AccountService::cases(),
            fn (AccountService $service): bool => $this->offers($service) && $this->isEnabled($service),
        ));
    }

    /**
     * Whether this account can be used for the service at all. Tasks are
     * Microsoft To Do, so only a Microsoft OAuth account has them; everything else
     * every account has. A switch not offered is not drawn and not counted.
     */
    /**
     * A mailbox nobody owns (#1092): its owner row is a holder, not a
     * person, and everybody reaches it through an access row.
     */
    public bool $isOrganisation {
        get => true === $this->usr?->mailboxHolder;
    }

    public function offers(AccountService $service): bool
    {
        // Not through an organisation sign-in (#1085): To Do is a person's,
        // and an app-only token is nobody.
        return AccountService::Tasks !== $service
            || (AuthType::OAuth2->value === $this->authType && MailProvider::Microsoft->value === $this->oauthProvider && null === $this->organisationSignIn);
    }

    /**
     * Stays a method: it takes the service and answers for it, which no single
     * property can.
     */
    public function isEnabled(AccountService $service): bool
    {
        return match ($service) {
            AccountService::Mail     => $this->mailEnabled,
            AccountService::Send     => $this->sendEnabled,
            AccountService::Calendar => $this->calendarEnabled,
            AccountService::Contacts => $this->contactsEnabled,
            AccountService::Tasks    => $this->tasksEnabled,
        };
    }

    /**
     * Whether this service needs a server the account has not been given
     * (#628), so switching it on could only fail.
     *
     * Only a password account can be short of one: Gmail and Microsoft find
     * their own servers. Receiving needs the incoming host. Sending needs the
     * SMTP host, except on JMAP, whose server takes submissions itself. An
     * account added to send through a relay has no incoming host, and one
     * added to read a mailbox may have no SMTP; either has to be completed in
     * the account form before the other half is switched on.
     *
     * Stays a method: it takes the service and answers for it.
     */
    public function lacksServerFor(AccountService $service): bool
    {
        if (AuthType::Password->value !== $this->authType) {
            return false;
        }

        return match ($service) {
            AccountService::Mail     => null === $this->imapHost || '' === trim($this->imapHost),
            AccountService::Send     => false === $this->isJmap() && (null === $this->smtpHost || '' === trim($this->smtpHost)),
            AccountService::Calendar => false,
            AccountService::Contacts => false,
            AccountService::Tasks    => false,
        };
    }

    /** The one place a switch is written, so a caller cannot name a column that is not one. */
    public function enable(AccountService $service, bool $enabled): static
    {
        match ($service) {
            AccountService::Mail     => $this->mailEnabled     = $enabled,
            AccountService::Send     => $this->sendEnabled     = $enabled,
            AccountService::Calendar => $this->calendarEnabled = $enabled,
            AccountService::Contacts => $this->contactsEnabled = $enabled,
            AccountService::Tasks    => $this->tasksEnabled    = $enabled,
        };

        return $this;
    }

    /**
     * When this account last synced without error.
     *
     * Present since the first migration and, until now, written by nothing and
     * read by nothing — a column that looked like it meant something and did
     * not. SyncAccountMessageHandler sets it now, which is what gives
     * lastSyncError below something to be measured against.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $lastSyncedAt = null;

    /**
     * How often, in minutes, the scheduled poll syncs this account (#202).
     *
     * One of SYNC_INTERVALS. Per account rather than one setting for the
     * install, because the account that needs it short is the one without a
     * faster path: an IMAP account whose folders have IDLE switched off, or a
     * POP3 one. The rest keep the old quarter hour, which is the default, so an
     * upgrade changes nothing until somebody picks another value.
     *
     * The scheduler asks every minute (`app:mail:sync --due`) and dispatches
     * only the accounts this has run out for; see $lastPolledAt.
     */
    #[ORM\Column(options: ['default' => 15])]
    public int $syncIntervalMinutes = 15;

    /** The choices the account list offers for $syncIntervalMinutes. */
    public const array SYNC_INTERVALS = [1, 5, 15, 30, 60];

    /**
     * When the scheduled poll last dispatched a sync for this account.
     *
     * Not $lastSyncedAt. That one is when a sync FINISHED cleanly, and it is
     * also written by syncs nobody scheduled (IDLE, push, the refresh button),
     * so measuring the interval from it would let a busy account go unpolled
     * and a failing one be re-polled every minute. This is written by the poll
     * alone, at dispatch, which is the moment the interval is about.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $lastPolledAt = null;

    /**
     * Whether the scheduled poll should sync this account at $now.
     *
     * Thirty seconds early counts as due. The scheduler fires on the minute
     * and the dispatch is stamped a moment later, so an account polled at
     * 10:00:02 is asked again at 10:05:00, 2 seconds short of five minutes;
     * without the slack every interval would come out one minute long.
     */
    public function isPollDue(DateTimeImmutable $now): bool
    {
        if (null === $this->lastPolledAt) {
            return true;
        }

        return $now->getTimestamp() - $this->lastPolledAt->getTimestamp() >= $this->syncIntervalMinutes * 60 - 30;
    }

    /**
     * Why this account's last sync failed, or null when it did not.
     *
     * A mail account recorded NOTHING about failing. Calendar has had a full
     * account of it for as long as it has synced — a failure count, a backoff
     * ladder, a message, and a rule for which failures are worth a log line —
     * and the mailbox, which is the thing the application is for, had a
     * timestamp nobody wrote. An IMAP server that had been refusing
     * connections for a week was indistinguishable from one that synced a
     * minute ago.
     *
     * Truncated like Calendar::recordSyncFailure() and Integration::recordFailure():
     * a provider stack trace is not a message.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $lastSyncError = null;

    /**
     * Consecutive failed syncs, reset by the first success.
     *
     * The health page waits for this to reach a threshold before saying
     * anything, which is the whole reason it is counted rather than merely
     * flagged. A dropped connection at three in the morning is not news; the
     * same mailbox failing every attempt for a day is. Reporting the first
     * failure would put a card on the page for every transient blip and teach
     * people to ignore the page.
     */
    #[ORM\Column(options: ['default' => 0])]
    public int $syncFailureCount = 0;

    /**
     * The last `[ALERT]` the IMAP server sent, verbatim.
     *
     * RFC 3501 §7.1 is not ambiguous about this: "The human-readable text
     * contains a special alert that MUST be presented to the user in a fashion
     * that calls the user's attention to the message." plMail read those lines
     * off the socket and dropped them, which made it a MUST-violating client.
     *
     * What actually arrives this way is the mail nobody else will tell you
     * about: `Quota exceeded (mailbox for user is full)`, `Your password
     * expires in 3 days`, an app-password deprecation notice, a server about to
     * be migrated. The quota one matters most here — plMail's own preset list
     * is dominated by German consumer ISPs with small free tiers, and an
     * over-quota mailbox is one where new mail simply stops arriving, with
     * nothing on screen to say why.
     *
     * Cleared by the next connection that carries none, on the same contract as
     * $exportRefusedReason: it describes the present, not a bad afternoon.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $imapServerAlert = null;

    /**
     * How many times this account has had to re-enumerate its whole mailbox.
     *
     * Both providers hand out a sync cursor that can expire — Gmail's historyId
     * after about thirty days, Graph's delta link on its own schedule — and the
     * answer to either is to list everything again and work out what is missing.
     * That recovery is correct and normal, occasionally.
     *
     * It is not normal often. A cursor that keeps expiring means the account is
     * not being synced inside the window the provider keeps, or a worker is
     * dying mid-batch and never committing the new one — and the symptom of
     * that is a mailbox that is intermittently behind, which looks like nothing
     * in particular from the outside.
     *
     * Recorded rather than surfaced on its own: one re-sync is housekeeping and
     * a card about it would be noise. It rides along as evidence on the card
     * that fires when syncing is actually failing — see HealthFact, which
     * exists so somebody can check the reasoning rather than take a verdict on
     * faith.
     */
    #[ORM\Column(options: ['default' => 0])]
    public int $fullResyncCount = 0;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $lastFullResyncAt = null;

    /** A cursor expired and the whole mailbox had to be listed again. */
    public function recordFullResync(): void
    {
        ++$this->fullResyncCount;
        $this->lastFullResyncAt = new DateTimeImmutable();
    }


    #[ORM\Column(length: 255, nullable: true)]
    public ?string $gmailHistoryId = null;

    /**
     * When the users.watch() registration for this mailbox expires.
     * Google watch registrations last at most 7 days and must be renewed.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $gmailWatchExpiry = null;

    /**
     * The resource name returned by users.watch() — stored so we can call
     * users.stop() if the account is disconnected.
     */
    #[ORM\Column(length: 512, nullable: true)]
    public ?string $gmailWatchResourceName = null;

    /**
     * @var Collection<int, EmailAlias>
     */
    #[ORM\OneToMany(targetEntity: EmailAlias::class, mappedBy: 'account', cascade: ['persist'], orphanRemoval: true)]
    public private(set) Collection $aliases;

    /**
     * @var Collection<int, Mailbox>
     */
    #[ORM\OneToMany(targetEntity: Mailbox::class, mappedBy: 'account')]
    public private(set) Collection $mailboxes;

    /**
     * @var Collection<int, MessageThread>
     */
    #[ORM\OneToMany(targetEntity: MessageThread::class, mappedBy: 'account')]
    public private(set) Collection $messageThreads;

    /**
     * Not every message hangs off a mailbox or a thread (drafts and
     * partially-synced rows can have both null), so the account owns them
     * directly too — otherwise deleting it trips message.account_id.
     *
     * Deleting an account cascades in the database, not in the ORM: a mailbox
     * can hold six figures of messages and hydrating them all just to issue
     * one DELETE each would exhaust memory. See the join columns on Message.
     *
     * @var Collection<int, Message>
     */
    #[ORM\OneToMany(targetEntity: Message::class, mappedBy: 'account')]
    public private(set) Collection $messages;

    /**
     * Free-form per-account settings. Empty by default; readers assume their
     * defaults at the call site via getSetting($key, $default).
     */
    #[ORM\Column(type: Types::JSONB, options: ['default' => '{}'])]
    private array $settings = [];

    /**
     * Last time Google's Pub/Sub push actually reached /gmail/push for this
     * account — distinguishes "watch registered but subscription broken"
     * from "healthy but quiet".
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $gmailLastPushAt = null;

    /**
     * Last time this mailbox was found to have CHANGED in a way push announces:
     * the moment the history advanced with a change to mail in the inbox,
     * whoever noticed it.
     *
     * The counterpart gmailLastPushAt needed to mean anything. Elapsed silence
     * on its own cannot tell a broken push from a quiet mailbox, and every
     * threshold that tries is a guess that either cries wolf at people who get
     * little mail or stays quiet for a day and a half at people whose push has
     * died. This column removes the guess: an inbox change recorded well after
     * the last push is a change that push failed to announce — evidence, not
     * an inference. Changes elsewhere in the mailbox (sent mail, archived and
     * filtered mail, spam) are never pushed and so never recorded here; see
     * GmailApiSyncer::announcedByPush().
     *
     * A genuinely quiet mailbox never advances its history, so it never
     * produces this evidence and never raises anything, at any hour. That is
     * the false-alarm case handled by construction rather than by a constant.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $gmailHistoryAdvancedAt = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $oauthLastRefreshAt = null;

    /**
     * When the refresh token this account is currently holding was issued.
     *
     * Not the same as {@see $oauthLastRefreshAt}, which moves every hour. This
     * moves only when the provider hands over a NEW refresh token, which for
     * Google means the moment somebody completed the consent screen — so it is
     * the age of the GRANT rather than of the access token.
     *
     * It exists to answer one question: how long did this sign-in last before
     * it died? Google expires refresh tokens issued by an OAuth app still in
     * "Testing" publishing status after about a week, and a self-hosted install
     * is usually left in Testing because publishing means verification. The
     * symptom is an account that stops every seven days for ever, with an
     * `invalid_grant` that says nothing about why — and the only thing that
     * distinguishes it from a revoked password is the interval.
     *
     * Null for every account connected before this was recorded, and that stays
     * null until the next reconnect. Nothing infers anything from a null.
     */
    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $oauthGrantedAt = null;

    /**
     * How many hours the PREVIOUS sign-in lasted before it was revoked.
     *
     * Kept across the reconnect on purpose: it is the only evidence that
     * survives it, and the whole point is to be able to say "this will happen
     * again in a week" the moment somebody has just fixed it — which is the one
     * moment they are looking at the account and could act on the cause.
     *
     * One observation is enough to be worth mentioning and not enough to be
     * certain, and the wording says so.
     */
    #[ORM\Column(nullable: true)]
    public ?int $oauthPriorGrantHours = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $oauthLastRefreshError = null;

    /**
     * The addresses of this shared mailbox an administrator put in the Web
     * Key Directory (#1035), as they stood then: an alias added later is not
     * published until an administrator says so again (WkdDirectory).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    public array $wkdPublished = [];

    /**
     * @var array<string, string>  graphFolderId => deltaLink
     */
    #[ORM\Column(type: Types::JSON)]
    public array $graphDeltaLinks = [];

    /**
     * Whether this mailbox honours Prefer: IdType="ImmutableId".
     * Null = not yet probed. False is survivable — dedup keys on the RFC
     * Message-ID — but means messages re-address on every folder move.
     */
    #[ORM\Column(nullable: true)]
    public ?bool $graphImmutableIds = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $pushEnabled = false;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $graphSubscriptionId = null;

    #[ORM\Column(length: 128, nullable: true)]
    public ?string $graphSubscriptionClientState = null;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $graphSubscriptionExpiresAt = null;

    public function __construct()
    {
        $this->aliases = new ArrayCollection();
        $this->mailboxes = new ArrayCollection();
        $this->messageThreads = new ArrayCollection();
        $this->messages = new ArrayCollection();
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Which calendar events extracted from this account's mail land on.
     *
     * Absent means the user's default calendar, which is where a person looks
     * for their own appointments — so this only has to exist for the user who
     * wants a particular mailbox's bookings kept apart, and the account's own
     * calendar (provisioned with the account) is the obvious thing to point it
     * at.
     */
    public const string SETTING_CALENDAR_TARGET = 'calendar.target_id';

    /**
     * How far back a backfill has actually walked, or absent if none has ever
     * finished. 0 means it reached the whole mailbox; a positive count is a
     * stopping point left over from the retired newest-N cap, and the mail
     * below it is still owed.
     */
    public const string SETTING_BACKFILL_TARGET = 'sync.backfill_target';

    /** When the last sync of this account began. See $syncBeganAt. */
    public const string SETTING_SYNC_BEGAN_AT = 'sync.began_at';

    /** When this account's first import last did something. See $importBeatAt. */
    public const string SETTING_IMPORT_BEAT_AT = 'sync.import_beat_at';

    /** How many messages the provider says the mailbox holds. See $importTotal. */
    public const string SETTING_IMPORT_TOTAL = 'sync.import_total';

    /** When the last backfill listing ran, to keep runs from overlapping. */
    public const string SETTING_BACKFILL_RAN_AT = 'sync.backfill_ran_at';

    /** Where a backfill listing that is under way has got to. See $backfillPageToken. */
    public const string SETTING_BACKFILL_PAGE_TOKEN = 'sync.backfill_page_token';

    /**
     * What a POP3 account does with a message once it is stored here. See
     * $pop3DeleteMode.
     */
    public const string SETTING_POP3_DELETE_MODE = 'sync.pop3.delete_mode';

    /**
     * Set while a POP3 account's first pass after a protocol switch is still
     * to finish. See $pop3Adopting.
     */
    public const string SETTING_POP3_ADOPTING = 'sync.pop3.adopting';

    /**
     * Where a JMAP account's session resource is, when it is not at the
     * well-known path on the incoming host. See $jmapSessionUrl.
     */
    public const string SETTING_JMAP_SESSION_URL = 'sync.jmap.session_url';

    /** Whether a JMAP account's password is a bearer token. See $jmapTokenAuth. */
    public const string SETTING_JMAP_TOKEN_AUTH = 'sync.jmap.token_auth';

    /** A JMAP account's sync states, by data type. See jmapState(). */
    public const string SETTING_JMAP_STATES = 'sync.jmap.states';

    /** Where a JMAP account's first import has got to. See $jmapImport. */
    public const string SETTING_JMAP_IMPORT = 'sync.jmap.import';

    /** A JMAP account's PushSubscription on its server. See $jmapPushSubscription. */
    public const string SETTING_JMAP_PUSH_SUBSCRIPTION = 'sync.jmap.push_subscription';

    /** Unfetched messages the listing under way has found so far. */
    public const string SETTING_BACKFILL_PENDING = 'sync.backfill_pending';

    /** Consecutive backfill listings that still found unfetched messages. */
    public const string SETTING_BACKFILL_ATTEMPTS = 'sync.backfill_attempts';

    /** The Microsoft folders whose history is still to be read. See $graphImport. */
    public const string SETTING_GRAPH_IMPORT = 'sync.graph_import';

    /** Removals a Microsoft import was not yet able to judge. See $graphRemovals. */
    public const string SETTING_GRAPH_REMOVALS = 'sync.graph_removals';

    /** Which Microsoft folder is the Inbox, Sent and so on. See $graphWellKnownFolders. */
    public const string SETTING_GRAPH_WELL_KNOWN = 'sync.graph_well_known';

    /**
     * What this account does when a sender asks for a read receipt, for any
     * address that has no answer of its own.
     *
     * Absent means ReadReceiptMode::Never, and that default is the feature's
     * whole privacy posture rather than a convenience: a user who never opens
     * this panel must never emit a receipt. Every read of this setting goes
     * through ReadReceiptMode::fromSetting(), which turns anything it does not
     * recognise — absent, null, a value from a future version, a hand-edited
     * jsonb blob — into Never, so there is no shape of stored data that
     * accidentally starts answering.
     */
    public const string SETTING_READ_RECEIPT_DEFAULT = 'compose.read_receipt.default';

    /**
     * The per-alias override, keyed by alias id.
     *
     * Per alias rather than per account because that is the granularity people
     * actually want: a work address that answers receipts and a personal one
     * that never does are the same mailbox here, and one switch for both makes
     * the cautious answer the only usable one. Keyed into the existing jsonb
     * bag rather than given a column on EmailAlias, for the same reason the
     * signature setting is — see SETTING_CALENDAR_TARGET above, and note that
     * a deleted alias simply leaves a key nothing ever reads again.
     */
    public static function readReceiptAliasSetting(int $aliasId): string
    {
        return 'compose.read_receipt.alias.' . $aliasId;
    }

    /**
     * The HTML signature this account signs with, for any address that has no
     * signature of its own.
     *
     * Absent means no signature at all. The stored value is sanitised HTML —
     * SignatureProvider is the only writer and MailBodySanitizer::sanitizeFragment()
     * is what it writes through, because this string is injected verbatim into
     * every outgoing message and the settings panel that fills it is a
     * contenteditable, which is to say user input with a paste buffer attached.
     */
    public const string SETTING_SIGNATURE = 'compose.signature';

    /**
     * The signature a reply from this account signs with, where it differs
     * from a new message's (#695).
     *
     * Same three states as signatureAliasSetting(), read by the key's
     * PRESENCE: absent means replies sign like new mail, the empty string
     * means replies sign with nothing — the short "thanks" that should not
     * carry a full business card — and HTML is the reply's own. It stands
     * where SETTING_SIGNATURE stands, so an address with a signature of its
     * own still signs its replies with that one.
     */
    public const string SETTING_REPLY_SIGNATURE = 'compose.signature.reply';

    /**
     * The per-alias signature override, keyed by alias id.
     *
     * Same shape and same reasoning as readReceiptAliasSetting() above — per
     * alias because one mailbox holding a work address and a personal one
     * wants two different sign-offs, and in the jsonb bag rather than in a
     * column on EmailAlias because neither needs a migration to exist.
     *
     * The key's PRESENCE is the state, not its value. An absent key means this
     * alias has no opinion and inherits the account signature; a key holding
     * the empty string means this alias deliberately signs with nothing. Those
     * are different answers and writers must use unsetSetting() for the first
     * rather than storing null — see unsetSetting() below.
     */
    public static function signatureAliasSetting(int $aliasId): string
    {
        return 'compose.signature.alias.' . $aliasId;
    }

    /**
     * The addresses every message from this account is Bcc'd to (#692), for
     * any sending address that has no list of its own.
     *
     * A list of bare, lowercased addresses. Absent and an empty list say the
     * same thing here — no copy — because at the account level there is
     * nothing further up to inherit from. DefaultBccProvider is the only
     * reader and ComposeDefaultsController the only writer besides
     * "Identity/set" and a restore.
     */
    public const string SETTING_DEFAULT_BCC = 'compose.bcc';

    /**
     * The per-alias Bcc override, keyed by alias id.
     *
     * Same shape as signatureAliasSetting(): the key's PRESENCE is the state.
     * Absent means this address takes the account's list; an empty list means
     * this address deliberately Bccs nobody, which is what a personal alias on
     * a work mailbox that copies everything to an archive wants.
     */
    public static function defaultBccAliasSetting(int $aliasId): string
    {
        return 'compose.bcc.alias.' . $aliasId;
    }

    /**
     * Where replies to mail from this account go by default (#1237), when not
     * to the address it was sent from.
     *
     * Shaped exactly like SETTING_DEFAULT_BCC: a list of bare, lowercased
     * addresses, absent and empty meaning the same at the account level.
     */
    public const string SETTING_DEFAULT_REPLY_TO = 'compose.reply_to';

    /**
     * The per-alias Reply-To override, keyed by alias id, read by its key's
     * presence like defaultBccAliasSetting(): absent follows the account, an
     * empty list means this address deliberately has no Reply-To.
     */
    public static function defaultReplyToAliasSetting(int $aliasId): string
    {
        return 'compose.reply_to.alias.' . $aliasId;
    }

    /**
     * The domains whose every address reaches this mailbox: a catch-all.
     *
     * A list of lowercased domain names. Any address at one of them counts as
     * this account's own for answering: a reply to mail that came in for
     * `anything@example.com` goes out from `anything@example.com`, without
     * that address ever having been added as an alias.
     *
     * A setting and not an EmailAlias row holding `*@example.com`, because an
     * alias row is an address everywhere it is read — it gets a signature
     * panel, a read-receipt mode, a JMAP identity, a line in the backup — and
     * a pattern is none of those things. Twenty callers would each have had to
     * learn to skip it.
     */
    public const string SETTING_CATCH_ALL_DOMAINS = 'mail.catch_all_domains';

    /**
     * A sync that worked, recorded the same way a calendar records one.
     *
     * Mirrors Calendar::recordSyncSuccess() down to the name, and for the
     * reason that class gives: a connection that has quietly stopped working
     * should say so in the same way wherever it is listed, and two spellings of
     * "it is fine now" is how one of them ends up not clearing the error.
     *
     * One success earns the whole count back. Decaying it instead would leave a
     * mailbox that recovered still on the health page, with nothing on screen
     * to explain why it looks broken.
     */
    public function recordSyncSuccess(): void
    {
        $this->lastSyncedAt      = new DateTimeImmutable();
        $this->lastSyncError     = null;
        $this->syncFailureCount  = 0;
    }

    /**
     * A sync that did not, and how many in a row that makes.
     *
     * The count is what lets the health page stay quiet about a dropped
     * connection and speak up about a mailbox that has been failing all day —
     * see AccountHealthInspector, which is the only reader of it.
     *
     * Truncated: a provider stack trace is not a message, and this string is
     * shown to a person.
     */
    public function recordSyncFailure(string $reason): void
    {
        $this->lastSyncError = mb_substr($reason, 0, 500);
        ++$this->syncFailureCount;
    }

    /**
     * Whether this account keeps the decrypted text of its end-to-end
     * encrypted mail on the server, so that search, parcels, dates and rules
     * work on it (Settings → Encryption → Decrypted mail on this server).
     *
     * OFF unless the person switches it on, and only honoured while the
     * installation allows it (DecryptedMailPolicy). Per account because the
     * reason to want it is per provider: somebody with a Gmail address may be
     * encrypting against Google, and have no quarrel with their own server.
     */
    public const string SETTING_KEEP_DECRYPTED = 'crypto.keep_decrypted';

    /**
     * Whether the model features — classification, embeddings, summaries, the
     * writing assistant's context — may read that decrypted text too. A
     * separate switch, off by default, and for a model host outside the
     * installation's own network only with a consent of its own, recorded for
     * that host (SETTING_KEEP_DECRYPTED_AI_HOST): a host changed later is a
     * host nobody agreed to.
     */
    public const string SETTING_KEEP_DECRYPTED_AI      = 'crypto.keep_decrypted_ai';
    public const string SETTING_KEEP_DECRYPTED_AI_HOST = 'crypto.keep_decrypted_ai_host';

    /**
     * Whether labels on this plain IMAP account's mail are written to the
     * server as IMAP keywords, where a folder allows them (#221 step 2). Off by
     * default, because other mail apps then show them: until it is switched
     * on, a label on IMAP stays in plMail, as it always has.
     */
    public const string SETTING_LABELS_AS_KEYWORDS = 'labels.imap_keywords';

    /**
     * Where a new folder on this plain IMAP account goes unless the person
     * picks another place: the raw path of the folder it goes inside, absent
     * for the top level (#221). Set by the last choice in New folder and in
     * "Make it a folder", so a server whose own folders sit under the inbox
     * (Stalwart, FranklyMail) is answered once and not every time. A path and
     * not a Mailbox id, so a folder that is renamed or deleted on the server
     * reads as "not there any more", and the top level is offered instead.
     */
    public const string SETTING_NEW_FOLDER_PARENT = 'folders.new_parent';

    /**
     * Whether a category put on or taken off a message in Outlook puts the
     * label on or takes it off in plMail (#221 step 4). Microsoft only, off by
     * default: until it is on, categories are read at import and pushed from
     * plMail, as they always were, and a change made in Outlook to mail
     * already here is not followed.
     */
    public const string SETTING_FOLLOW_OUTLOOK_CATEGORIES = 'labels.outlook_categories';

    /**
     * Whether "Move to" offers this Gmail account's labels as well as its
     * system places (#221 step 3). Gmail has no folders: a move to a label is
     * Gmail's own — the label goes on and the inbox comes off — so it is a
     * choice, not a given. Off by default, and then labels are put on with
     * "Label as", as tags.
     */
    public const string SETTING_GMAIL_MOVE_TO_LABELS = 'labels.gmail_move_to';

    /** Virtual, out of the settings bag — see SETTING_GMAIL_MOVE_TO_LABELS. */
    public bool $gmailMoveOffersLabels {
        get => true === $this->isGmail() && true === $this->getSetting(self::SETTING_GMAIL_MOVE_TO_LABELS, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_GMAIL_MOVE_TO_LABELS, $on ? true : null);
        }
    }

    /**
     * Whether a reply opens on this account's default address rather than on
     * the address the mail was sent to (#700) — Gmail's "When replying to a
     * message: Always reply from default address".
     *
     * Off by default, which is the behaviour ReplyFromResolver describes: an
     * address somebody was given is the one their answer comes from. On, for
     * the account whose provider still lists an address it no longer sends
     * from — a forwarding-only address that one large provider drops mail
     * from — where disabling the alias was the only way out, and also took it
     * out of the From menu for the time it was wanted on purpose.
     *
     * The default address is the one a new message opens on, the account's
     * primary. Picking another From by hand is still possible on every reply.
     */
    public const string SETTING_REPLY_FROM_DEFAULT = 'compose.reply_from_default';

    /** Virtual, out of the settings bag — see SETTING_REPLY_FROM_DEFAULT. */
    public bool $repliesFromDefault {
        get => true === $this->getSetting(self::SETTING_REPLY_FROM_DEFAULT, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_REPLY_FROM_DEFAULT, $on ? true : null);
        }
    }

    /** Virtual, out of the settings bag — see SETTING_FOLLOW_OUTLOOK_CATEGORIES. */
    public bool $followsOutlookCategories {
        get => true === $this->isMicrosoft() && true === $this->getSetting(self::SETTING_FOLLOW_OUTLOOK_CATEGORIES, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_FOLLOW_OUTLOOK_CATEGORIES, $on ? true : null);
        }
    }

    /**
     * Whether this Microsoft account sends over Outlook's SMTP submission
     * instead of Graph's sendMail (#1067). Off by default: Graph is the send
     * path, and the one every Microsoft account had before.
     *
     * The switch exists because Graph is not reliable for every mailbox. From
     * some time after September 2026, Microsoft accepted every sendMail from a
     * personal outlook.com account, filed it in Sent Items and never delivered
     * it, with no bounce — Graph Explorer, Microsoft's own client, the same
     * (#1045). Webmail and SMTP still delivered. Which path works can change on
     * Microsoft's side without notice, so the account owner chooses rather
     * than plMail guessing from the account type.
     */
    public const string SETTING_OUTLOOK_SMTP_SEND = 'send.outlook_smtp';

    /**
     * The largest message, in bytes of MIME, this account's way out was last
     * found to accept, and when that was asked (#1205). See SendSizeLimit,
     * which reads, asks and decides; these only keep the answer. Null bytes
     * with a time is an answer too: the server names no limit.
     */
    public const string SETTING_SEND_SIZE_LIMIT = 'send.size_limit';
    public const string SETTING_SEND_SIZE_CHECKED_AT = 'send.size_limit_checked_at';

    /** Virtual, out of the settings bag — see SETTING_SEND_SIZE_LIMIT. */
    public ?int $sendSizeLimit {
        get {
            $bytes = $this->getSetting(self::SETTING_SEND_SIZE_LIMIT);

            return is_int($bytes) && $bytes > 0 ? $bytes : null;
        }
        set(?int $bytes) {
            $this->setSetting(self::SETTING_SEND_SIZE_LIMIT, null !== $bytes && $bytes > 0 ? $bytes : null);
        }
    }

    /** Virtual, out of the settings bag — see SETTING_SEND_SIZE_CHECKED_AT. */
    public ?DateTimeImmutable $sendSizeCheckedAt {
        get {
            $timestamp = $this->getSetting(self::SETTING_SEND_SIZE_CHECKED_AT);

            return is_int($timestamp) ? (new DateTimeImmutable())->setTimestamp($timestamp) : null;
        }
        set(?DateTimeImmutable $at) {
            $this->setSetting(self::SETTING_SEND_SIZE_CHECKED_AT, $at?->getTimestamp());
        }
    }

    /** Virtual, out of the settings bag — see SETTING_OUTLOOK_SMTP_SEND. */
    public bool $sendsOverOutlookSmtp {
        get => true === $this->isMicrosoft() && true === $this->getSetting(self::SETTING_OUTLOOK_SMTP_SEND, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_OUTLOOK_SMTP_SEND, $on ? true : null);
        }
    }

    /**
     * Whether this account's mail leaves through Microsoft Graph: a Microsoft
     * account that sends, with "Send over SMTP" off. The accounts the warning
     * after connecting is for (OAuthController), because Graph has been
     * accepting mail it then never delivers (#1045).
     */
    public function sendsThroughGraph(): bool
    {
        return true === $this->isMicrosoft() && true === $this->sendEnabled && false === $this->sendsOverOutlookSmtp;
    }

    /** Virtual, out of the settings bag — see SETTING_NEW_FOLDER_PARENT. */
    public ?string $newFolderParentPath {
        get {
            $path = $this->getSetting(self::SETTING_NEW_FOLDER_PARENT);

            return is_string($path) && '' !== $path ? $path : null;
        }
        set(?string $path) {
            $this->setSetting(self::SETTING_NEW_FOLDER_PARENT, null === $path || '' === $path ? null : $path);
        }
    }

    /** Virtual, out of the settings bag — see SETTING_LABELS_AS_KEYWORDS. */
    public bool $labelsAsKeywords {
        get => true === $this->isPlainImap() && true === $this->getSetting(self::SETTING_LABELS_AS_KEYWORDS, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_LABELS_AS_KEYWORDS, $on ? true : null);
        }
    }

    /** Virtual, out of the settings bag — see SETTING_KEEP_DECRYPTED. */
    public bool $keepDecrypted {
        get => true === $this->getSetting(self::SETTING_KEEP_DECRYPTED, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_KEEP_DECRYPTED, $on ? true : null);
        }
    }

    /** Virtual, out of the settings bag — see SETTING_KEEP_DECRYPTED_AI. */
    public bool $keepDecryptedAi {
        get => true === $this->getSetting(self::SETTING_KEEP_DECRYPTED_AI, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_KEEP_DECRYPTED_AI, $on ? true : null);
        }
    }

    public function getSetting(string $key, mixed $default = null): mixed
    {
        if (true === array_key_exists($key, $this->settings)) {
            return $this->settings[$key];
        }

        return $default;
    }

    public function setSetting(string $key, mixed $value): static
    {
        $this->settings[$key] = $value;

        return $this;
    }

    /**
     * Remove a key entirely, which is not the same as setting it to null.
     *
     * Readers that layer settings — a per-alias override on top of an account
     * default — distinguish "this level has no opinion" from "this level says
     * no" by whether the key is there at all. Writing null would make an alias
     * that means "follow the default" indistinguishable from one that means
     * "never", and the default would stop reaching it.
     */
    public function unsetSetting(string $key): static
    {
        unset($this->settings[$key]);

        return $this;
    }

    /**
     * Whether this account's mail is read from a POP3 server.
     *
     * The counterpart of isGmail()/isMicrosoft(), and deliberately shaped the
     * same way: a question about stored state that every caller may ask
     * without opening anything. Unlike those two it can be true at the same
     * time as neither — a plain IMAP account answers false to all three.
     */
    public function isPop3(): bool
    {
        return $this->incomingProtocol->isPop3();
    }

    /**
     * Whether this account speaks IMAP and no API — the road that has
     * folders, flags and a folder tree to read.
     *
     * The one predicate that replaces "not Gmail and not Microsoft" wherever
     * the code then goes on to open an IMAP connection. POP3 accounts are
     * excluded here and handled by their own syncer; see Pop3AccountSyncer.
     */
    public function isPlainImap(): bool
    {
        return false === $this->isGmail()
            && false === $this->isMicrosoft()
            && false === $this->isPop3()
            && false === $this->isJmap();
    }

    /**
     * Whether this account's mail is read over JMAP.
     *
     * Shaped like isPop3(): a question about the protocol column, answerable
     * without opening anything. Excluded from isPlainImap() for the reason POP3
     * is — every caller of that predicate goes on to open an IMAP connection —
     * and from the Gmail and Microsoft answers by construction, since a JMAP
     * account signs in with a password or a token and never with OAuth.
     */
    public function isJmap(): bool
    {
        return $this->incomingProtocol->isJmap();
    }

    /**
     * Which provider this account talks to, read off the pair of columns that
     * actually record it.
     *
     * Both stay methods: there is no boolean column here. They answer a
     * question about $authType and $oauthProvider, which is an interpretation
     * of two strings rather than the plain read $mailEnabled and $pushEnabled are.
     */
    public function isMicrosoft(): bool
    {
        if (AuthType::OAuth2->value !== $this->authType) {
            return false;
        }

        return MailProvider::Microsoft->value === $this->oauthProvider;
    }

    public function isGmail(): bool
    {
        return AuthType::OAuth2->value === $this->authType
            && MailProvider::Google->value === $this->oauthProvider;
    }

    /**
     * How far back a completed backfill reached: 0 for the whole mailbox, a
     * positive count for the newest N, null when none has ever finished.
     *
     * Virtual, so there is no column behind it — the value lives in the
     * settings bag, and Doctrine refuses to map a property whose hooks do not
     * touch a backing store.
     */
    public ?int $backfillTarget {
        get {
            $target = $this->getSetting(self::SETTING_BACKFILL_TARGET);

            return null === $target ? null : max(0, (int) $target);
        }
        set (?int $target) {
            $this->setSetting(
                self::SETTING_BACKFILL_TARGET,
                null === $target ? null : max(0, $target),
            );
        }
    }

    /**
     * Virtual for the same reason as $backfillTarget, and stored as a Unix timestamp
     * because the bag is JSON and a DateTimeImmutable does not survive it.
     */
    public ?DateTimeImmutable $backfillRanAt {
        get {
            $timestamp = $this->getSetting(self::SETTING_BACKFILL_RAN_AT);

            if (null === $timestamp) {
                return null;
            }

            return (new DateTimeImmutable())->setTimestamp((int) $timestamp);
        }
        set (?DateTimeImmutable $ranAt) {
            $this->setSetting(
                self::SETTING_BACKFILL_RAN_AT,
                $ranAt?->getTimestamp(),
            );
        }
    }

    /**
     * The token for the next page of a backfill listing that is under way, or
     * null between listings.
     *
     * A listing is walked a page at a time by MailImporter, each page a job of
     * its own, and this is what one job leaves for the next. Null therefore
     * means "the next page asked for is the first of a new listing", which is
     * when the hourly cooldown is checked.
     */
    public ?string $backfillPageToken {
        get {
            $token = $this->getSetting(self::SETTING_BACKFILL_PAGE_TOKEN);

            return is_string($token) && '' !== $token ? $token : null;
        }
        set (?string $token) {
            $this->setSetting(self::SETTING_BACKFILL_PAGE_TOKEN, $token);
        }
    }

    /**
     * How many unfetched messages the listing under way has turned up, across
     * the pages walked so far. Handed to the settling at the end, which used
     * to be given the count of one whole listing made in one go.
     */
    public int $backfillPending {
        get => max(0, (int) $this->getSetting(self::SETTING_BACKFILL_PENDING, 0));
        set (int $pending) {
            $this->setSetting(self::SETTING_BACKFILL_PENDING, max(0, $pending));
        }
    }

    /**
     * When the last sync of this account began, whether or not it went through.
     *
     * Beside $lastSyncedAt, which is when one last FINISHED cleanly, because
     * the pair answers a question neither can alone: was there a sync that
     * started after a given moment and succeeded? See isSyncedSince().
     *
     * Virtual and a Unix timestamp, like $backfillRanAt.
     */
    public ?DateTimeImmutable $syncBeganAt {
        get {
            $timestamp = $this->getSetting(self::SETTING_SYNC_BEGAN_AT);

            return null === $timestamp ? null : (new DateTimeImmutable())->setTimestamp((int) $timestamp);
        }
        set (?DateTimeImmutable $beganAt) {
            $this->setSetting(self::SETTING_SYNC_BEGAN_AT, $beganAt?->getTimestamp());
        }
    }

    /**
     * Whether a sync that began after $requestedAt has already gone through.
     *
     * The test for a redundant sync request. "Began after" is the whole of it:
     * a sync that was already running when the request was made may have read
     * the server before whatever prompted the request arrived, so its success
     * says nothing about it. One that started later has seen it.
     *
     * Strictly after, to the second. A sync beginning in the same second as
     * the request is not counted, which costs one repeated sync now and then
     * and never costs mail.
     */
    public function isSyncedSince(int $requestedAt): bool
    {
        $beganAt = $this->syncBeganAt;

        return null !== $beganAt
            && $beganAt->getTimestamp() > $requestedAt
            && null !== $this->lastSyncedAt
            && $this->lastSyncedAt >= $beganAt
            && null === $this->lastSyncError;
    }

    /**
     * When this account's first import last did something: planned a folder,
     * stored a page.
     *
     * Two readers. The import's own safety net, which starts a fresh chain of
     * pages only when this has gone quiet (see MailImporter::ensureRunning()),
     * and the progress line in the topbar, which says "waiting" rather than
     * showing a bar that has stopped moving.
     *
     * Virtual and a Unix timestamp, like $backfillRanAt.
     */
    public ?DateTimeImmutable $importBeatAt {
        get {
            $timestamp = $this->getSetting(self::SETTING_IMPORT_BEAT_AT);

            return null === $timestamp ? null : (new DateTimeImmutable())->setTimestamp((int) $timestamp);
        }
        set (?DateTimeImmutable $beatAt) {
            $this->setSetting(self::SETTING_IMPORT_BEAT_AT, $beatAt?->getTimestamp());
        }
    }

    /**
     * How many messages the provider says this mailbox holds, as of the moment
     * its import was planned. Gmail answers that in one call and Microsoft in
     * its folder list; an IMAP account's total is the sum of its folders'
     * (Mailbox::$importTotal).
     *
     * For the progress line and nothing else. It is a snapshot and is allowed
     * to be a little wrong — mail arrives and is deleted while an import runs.
     */
    public ?int $importTotal {
        get {
            $total = $this->getSetting(self::SETTING_IMPORT_TOTAL);

            return null === $total ? null : max(0, (int) $total);
        }
        set (?int $total) {
            $this->setSetting(self::SETTING_IMPORT_TOTAL, $total);
        }
    }

    /**
     * The Microsoft folders whose history has not been read to its end, in the
     * order they are to be read.
     *
     * A Microsoft folder is followed by a delta link (see $graphDeltaLinks),
     * and the only way to be given one is to enumerate the folder once. That
     * enumeration IS the import, so a folder is in exactly one of two places:
     * it has a delta link and the sync follows it, or it has an entry here and
     * MailImporter is reading it a page at a time.
     *
     * Each entry is the folder's id, the moment it was planned — the sync asks
     * for mail received since then, because a folder with no delta link has no
     * other way to say that something new arrived — and the link to the next
     * page of an enumeration that is under way, null before the first.
     *
     * A list and not a map keyed by folder id: the order is the point, and a
     * JSON object does not promise to keep one.
     *
     * @var list<array{folder: string, since: int, next: string|null}>
     */
    public array $graphImport {
        get {
            $entries = $this->getSetting(self::SETTING_GRAPH_IMPORT, []);
            $clean   = [];

            foreach (is_array($entries) ? $entries : [] as $entry) {
                if (false === is_array($entry) || false === is_string($entry['folder'] ?? null)) {
                    continue;
                }

                $next = $entry['next'] ?? null;

                $clean[] = [
                    'folder' => $entry['folder'],
                    'since'  => (int) ($entry['since'] ?? 0),
                    'next'   => is_string($next) && '' !== $next ? $next : null,
                ];
            }

            return $clean;
        }
        set (array $entries) {
            $this->setSetting(self::SETTING_GRAPH_IMPORT, array_values($entries));
        }
    }

    /**
     * Messages Microsoft reported as gone from a folder while another folder
     * was still being imported.
     *
     * "Gone from a folder" is a deletion only if the message arrived in no
     * other, and a folder whose history is still being read cannot say whether
     * it did. A removal is reported once, so the ones that could not be judged
     * are kept here and judged by the first sync that has every folder's
     * answer. See GraphApiSyncer::sync().
     *
     * @var list<string>
     */
    public array $graphRemovals {
        get {
            $ids = $this->getSetting(self::SETTING_GRAPH_REMOVALS, []);

            return array_values(array_filter(is_array($ids) ? $ids : [], is_string(...)));
        }
        set (array $ids) {
            $this->setSetting(self::SETTING_GRAPH_REMOVALS, array_values($ids));
        }
    }

    /**
     * Which of a Microsoft mailbox's folders is the Inbox, Sent, Drafts and the
     * rest, as Graph last said, with what the folder list looked like then.
     *
     * Graph only says it one folder at a time — `GET /me/mailFolders/inbox` —
     * so finding out costs a request per name, thirteen of them, and that was
     * done on every sync although the answer almost never changes. It was more
     * than half of what a sync of an idle mailbox sent. It is kept here instead
     * and asked again only when it may have changed; GraphFolderSyncer decides
     * when.
     *
     * `folders` is wellKnownName => folder id, `listing` a fingerprint of every
     * folder id in the list at the time, `at` when it was asked.
     *
     * Virtual, out of the settings bag, like $graphImport.
     *
     * @var array{folders: array<string,string>, listing: string, at: int}|null
     */
    public ?array $graphWellKnownFolders {
        get {
            $kept = $this->getSetting(self::SETTING_GRAPH_WELL_KNOWN);

            if (false === is_array($kept) || false === is_array($kept['folders'] ?? null) || false === is_string($kept['listing'] ?? null)) {
                return null;
            }

            $folders = [];

            foreach ($kept['folders'] as $name => $id) {
                if (is_string($name) && is_string($id) && '' !== $id) {
                    $folders[$name] = $id;
                }
            }

            return [
                'folders' => $folders,
                'listing' => $kept['listing'],
                'at'      => (int) ($kept['at'] ?? 0),
            ];
        }
        set (?array $kept) {
            $this->setSetting(self::SETTING_GRAPH_WELL_KNOWN, $kept);
        }
    }

    /**
     * What a POP3 sync does with a message it has just stored.
     *
     * Virtual on the jsonb bag, like $backfillTarget, and read through
     * Pop3DeleteMode::fromSetting() so an unrecognised value — a restored
     * backup, a hand edit, a value from a future version — reads as Keep
     * rather than as Delete. That is the one direction this must fail in.
     */
    public Pop3DeleteMode $pop3DeleteMode {
        get => Pop3DeleteMode::fromSetting($this->getSetting(self::SETTING_POP3_DELETE_MODE));
        set (Pop3DeleteMode $mode) {
            $this->setSetting(self::SETTING_POP3_DELETE_MODE, $mode->value);
        }
    }

    /**
     * Whether the next POP3 pass should recognise mail this account already
     * holds, rather than store it again.
     *
     * Set by IncomingProtocolSwitch when an IMAP account becomes a POP3 one:
     * the server's mailbox then is, message for message, mail the account
     * already has — the IMAP sync fetched it. POP3 has nothing to match those
     * rows on but the headers, so while this is set a message the account
     * already holds — by Message-ID, or by sender, subject and Date header
     * when it has none — is recorded as stored and not fetched. Cleared once
     * a pass has walked the whole server listing.
     *
     * Only for that pass, and not as the rule: in normal running a repeated
     * Message-ID is a second copy that arrived (a mail sent to two of the
     * user's addresses), and it is stored like any other — see
     * Pop3AccountSyncer on why recognition is by UIDL.
     */
    public bool $pop3Adopting {
        get => true === $this->getSetting(self::SETTING_POP3_ADOPTING, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_POP3_ADOPTING, $on ? true : null);
        }
    }

    /**
     * The JMAP session URL, when the server does not answer at
     * https://{imapHost}/.well-known/jmap.
     *
     * In the settings bag rather than a column: it is null for nearly every
     * account, since RFC 8620 §2.2 has servers publish the well-known path and
     * Stalwart, Fastmail and Cyrus all do. It exists for the server behind a
     * reverse proxy that only forwards /jmap, which is the one setup where the
     * host is right and the path is not.
     */
    public ?string $jmapSessionUrl {
        get {
            $url = $this->getSetting(self::SETTING_JMAP_SESSION_URL);

            return true === is_string($url) && '' !== trim($url) ? trim($url) : null;
        }
        set (?string $url) {
            $url = null === $url ? null : trim($url);

            $this->setSetting(self::SETTING_JMAP_SESSION_URL, '' === $url ? null : $url);
        }
    }

    /**
     * Whether the JMAP password is sent as `Authorization: Bearer`.
     *
     * Off means HTTP Basic with the username, which is what Stalwart's app
     * passwords are for. On is Fastmail's shape: an API token that is the
     * whole credential, with no username in it. Stored in the same encrypted
     * password column either way, because it is the same secret and the
     * column already keeps it the way a secret should be kept.
     */
    public bool $jmapTokenAuth {
        get => true === $this->getSetting(self::SETTING_JMAP_TOKEN_AUTH, false);
        set(bool $on) {
            $this->setSetting(self::SETTING_JMAP_TOKEN_AUTH, $on ? true : null);
        }
    }

    /**
     * The state string this account last synced a JMAP data type to.
     *
     * One map, keyed by type name (`Mailbox`, `Email`, `CalendarEvent`, …),
     * because they are one concept: RFC 8620's state is per type, every
     * `/changes` call starts from one, and push announces new ones by type
     * name. Per-calendar and per-address-book states do not live here — those
     * belong on the Calendar and AddressBook rows, as every other provider's
     * sync tokens do.
     *
     * Stays a method: it takes the type name.
     */
    public function jmapState(string $type): ?string
    {
        $states = $this->getSetting(self::SETTING_JMAP_STATES);
        $state  = true === is_array($states) ? ($states[$type] ?? null) : null;

        return true === is_string($state) && '' !== $state ? $state : null;
    }

    /**
     * Where a JMAP account's import of its history has got to, or null when
     * there is none to do.
     *
     * Two phases, Inbox first and then everything, read newest first with
     * Email/query. `anchor` is the last Email id read, which is what the next
     * page starts after: an anchor stays put when mail arrives or is deleted
     * above it, where a position would shift and skip. `position` is kept
     * beside it for the one case an anchor cannot serve — the Email it names
     * was destroyed in the meantime — when it is the best guess there is.
     *
     * Virtual, out of the settings bag, like $graphImport.
     *
     * @var array{phase: string, anchor: string|null, position: int}|null
     */
    public ?array $jmapImport {
        get {
            $plan = $this->getSetting(self::SETTING_JMAP_IMPORT);

            if (false === is_array($plan) || false === in_array($plan['phase'] ?? null, ['inbox', 'all'], true)) {
                return null;
            }

            $anchor = $plan['anchor'] ?? null;

            return [
                'phase'    => (string) $plan['phase'],
                'anchor'   => is_string($anchor) && '' !== $anchor ? $anchor : null,
                'position' => max(0, (int) ($plan['position'] ?? 0)),
            ];
        }
        set (?array $plan) {
            $this->setSetting(self::SETTING_JMAP_IMPORT, $plan);
        }
    }

    public function needsJmapImport(): bool
    {
        return null !== $this->jmapImport;
    }

    /**
     * The PushSubscription this account holds on its JMAP server, or null.
     *
     * `verified` is whether the server has proved it can reach plMail's
     * callback — RFC 8620 §7.2.2 has it POST a verification code first, and
     * nothing is pushed until the client echoes it back. `expires` is a Unix
     * timestamp. `token` is the secret in the callback URL, which is how the
     * callback knows a POST came from the server it was given to. Virtual,
     * out of the settings bag: one small record that only the subscription
     * manager writes.
     *
     * @var array{id: string, verified: bool, expires: int, token: string}|null
     */
    public ?array $jmapPushSubscription {
        get {
            $subscription = $this->getSetting(self::SETTING_JMAP_PUSH_SUBSCRIPTION);

            if (false === is_array($subscription) || false === is_string($subscription['id'] ?? null)) {
                return null;
            }

            return [
                'id'       => $subscription['id'],
                'verified' => true === ($subscription['verified'] ?? false),
                'expires'  => (int) ($subscription['expires'] ?? 0),
                'token'    => (string) ($subscription['token'] ?? ''),
            ];
        }
        set (?array $subscription) {
            $this->setSetting(self::SETTING_JMAP_PUSH_SUBSCRIPTION, $subscription);
        }
    }

    /**
     * Whether the server is pushing to plMail's callback right now, so the
     * EventSource stream app:jmap:listen would otherwise hold is not needed.
     *
     * Verified and not yet expired: an unverified subscription is one the
     * server could not reach, and that is exactly the install the stream is
     * for.
     */
    public function hasLiveJmapPushSubscription(?DateTimeImmutable $now = null): bool
    {
        $subscription = $this->jmapPushSubscription;

        return null !== $subscription
            && true === $subscription['verified']
            && $subscription['expires'] > ($now ?? new DateTimeImmutable())->getTimestamp();
    }

    /**
     * Record the state a JMAP data type has been synced to, or forget it.
     *
     * Null forgets it, which is what a resync does: the next pass reads the
     * whole collection instead of asking for changes.
     */
    public function rememberJmapState(string $type, ?string $state): static
    {
        $states = $this->getSetting(self::SETTING_JMAP_STATES);
        $states = true === is_array($states) ? $states : [];

        if (null === $state || '' === $state) {
            unset($states[$type]);
        } else {
            $states[$type] = $state;
        }

        return $this->setSetting(self::SETTING_JMAP_STATES, [] === $states ? null : $states);
    }

    /** Whether a Microsoft account has folders whose history is still to be read. */
    public function needsGraphImport(): bool
    {
        return [] !== $this->graphImport;
    }

    /** Virtual for the same reason as $backfillTarget. */
    public int $backfillAttempts {
        get => max(0, (int) $this->getSetting(self::SETTING_BACKFILL_ATTEMPTS, 0));
        set (int $attempts) {
            $this->setSetting(self::SETTING_BACKFILL_ATTEMPTS, max(0, $attempts));
        }
    }

    /**
     * Have the next sync list the whole mailbox again, as a first import does.
     *
     * A finished Gmail import (backfillTarget 0) is followed by its history
     * alone after that, and nothing ever lists the mailbox again. Two things
     * need it to: a history cursor Gmail has let expire (GmailApiSyncer), and
     * messages that were declined under a rule that has since changed, once
     * their record is forgotten (`app:gmail:skipped --forget`, #823). The
     * listing fetches only the ids neither stored nor declined, so a mailbox
     * that lost nothing costs one listing and fetches nothing.
     *
     * Clears when the last listing ran too, so the cooldown between listings
     * does not hold this one back.
     */
    public function reopenBackfill(): void
    {
        $this->backfillTarget    = null;
        $this->backfillRanAt     = null;
        $this->backfillAttempts  = 0;
        $this->backfillPageToken = null;
    }

    /**
     * Whether a backfill still has ground to cover.
     *
     * Only a backfill that reached 0 — the whole mailbox — is finished. Null is
     * one that has never completed, and a positive count is one that stopped at
     * the newest N because the retired sync cap said so. Neither is complete,
     * so both read as still owing: with no cap left to satisfy, 0 is the only
     * value that can mean "everything is in".
     */
    public function needsBackfill(): bool
    {
        return 0 !== $this->backfillTarget;
    }

    /**
     * Only Gmail, Microsoft and JMAP can mirror label structure. On plain
     * IMAP a label is a physical folder, so create/delete would move real
     * mail — a different and riskier operation than this toggle promises. A
     * JMAP mailbox is a label in the Gmail sense: a message in it stays in
     * every other one, and destroying it is refused while it holds mail.
     */
    public function supportsLabelSync(): bool
    {
        return true === $this->isGmail() || true === $this->isMicrosoft() || true === $this->isJmap();
    }

    public function addAlias(EmailAlias $alias): static
    {
        if (false === $this->aliases->contains($alias)) {
            $this->aliases->add($alias);
        }

        return $this;
    }

    public function removeAlias(EmailAlias $alias): static
    {
        $this->aliases->removeElement($alias);

        return $this;
    }

    /**
     * Virtual, so there is no column behind it — the aliases are the state and
     * this is only a view of them.
     */
    public ?EmailAlias $primaryAlias {
        get {
            foreach ($this->aliases as $alias) {
                if (EmailAliasStatus::Primary === $alias->status) {
                    return $alias;
                }
            }

            return null;
        }
    }

    /**
     * The address to show in the UI and default the From to. Falls back to the
     * legacy email/username while an account has no aliases yet (pre-seed).
     *
     * Virtual for the same reason as $primaryAlias.
     */
    /**
     * The account's name in the interface: its nickname, or its address when
     * it has none (#673). For naming the account — a list entry, a menu, a
     * tooltip — and never for an address to send from or match against; that
     * stays $displayAddress.
     */
    public ?string $label {
        get {
            return $this->nickname ?? $this->displayAddress;
        }
    }

    public ?string $displayAddress {
        get {
            $primary = $this->primaryAlias;

            if (null !== $primary) {
                return $primary->address;
            }

            return $this->email ?? $this->username;
        }
    }

    /**
     * Sendable aliases (Primary first), for the From dropdown.
     *
     * Virtual for the same reason as $primaryAlias.
     *
     * @var list<EmailAlias>
     */
    public array $sendableAliases {
        get {
            $sendable = [];

            foreach ($this->aliases as $alias) {
                if (true === $alias->status->isSendable()) {
                    $sendable[] = $alias;
                }
            }

            usort(
                $sendable,
                static fn (EmailAlias $a, EmailAlias $b): int
                => (EmailAliasStatus::Primary === $b->status ? 1 : 0)
                    - (EmailAliasStatus::Primary === $a->status ? 1 : 0),
            );

            return $sendable;
        }
    }

    /**
     * Lowercased addresses that count as "this account" for ownership matching
     * and reply self-exclusion. Once any alias exists it is authoritative
     * (so an Inactive alias genuinely stops being claimed); before seeding it
     * falls back to the legacy email/username so behaviour is unchanged.
     *
     * Virtual for the same reason as $primaryAlias.
     *
     * @var list<string>
     */
    public array $ownedAddresses {
        get {
            $owned = [];

            foreach ($this->aliases as $alias) {
                if (true === $alias->status->countsForOwnership()) {
                    $owned[] = $alias->address;
                }
            }

            if (count($owned) > 0) {
                return array_values(array_unique($owned));
            }

            $fallback = array_filter([
                null !== $this->email ? strtolower($this->email) : null,
                null !== $this->username ? strtolower($this->username) : null,
            ]);

            return array_values(array_unique($fallback));
        }
    }

    /**
     * The catch-all domains of this account, lowercased. See
     * SETTING_CATCH_ALL_DOMAINS.
     *
     * Filtered on the way out as well as on the way in: the bag is jsonb, and
     * a hand-edited or restored value that is not a list of strings must read
     * as "none" rather than reach a comparison.
     *
     * @var list<string>
     */
    public array $catchAllDomains {
        get {
            $stored = $this->getSetting(self::SETTING_CATCH_ALL_DOMAINS, []);

            if (false === is_array($stored)) {
                return [];
            }

            $domains = [];

            foreach ($stored as $domain) {
                if (true === is_string($domain) && '' !== trim($domain)) {
                    $domains[] = strtolower(trim($domain));
                }
            }

            return array_values(array_unique($domains));
        }
        set {
            $domains = [];

            foreach ($value as $domain) {
                $domains[] = strtolower(trim($domain));
            }

            $domains = array_values(array_unique(array_filter($domains, static fn (string $domain): bool => '' !== $domain)));

            if ([] === $domains) {
                $this->unsetSetting(self::SETTING_CATCH_ALL_DOMAINS);

                return;
            }

            $this->setSetting(self::SETTING_CATCH_ALL_DOMAINS, $domains);
        }
    }

    /**
     * Whether an address is at one of this account's catch-all domains.
     *
     * The domain is compared whole: `example.com` does not cover
     * `mail.example.com`, because a catch-all is configured per domain at the
     * provider and a subdomain is a different one.
     */
    public function catchesAddress(?string $address): bool
    {
        $address = strtolower(trim((string) $address));
        $at      = strrpos($address, '@');

        if (false === $at || 0 === $at) {
            return false;
        }

        return in_array(substr($address, $at + 1), $this->catchAllDomains, true);
    }

    /**
     * Whether this account may put an address in From: a sendable alias, the
     * display address of an account with no alias rows yet, or anything at a
     * catch-all domain.
     *
     * The one answer the From selector, a reply's choice of sender and the
     * token that comes back from the browser all have to share.
     */
    public function maySendAs(?string $address): bool
    {
        $address = strtolower(trim((string) $address));

        if ('' === $address) {
            return false;
        }

        $sendable = $this->sendableAliases;

        foreach ($sendable as $alias) {
            if ($alias->address === $address) {
                return true;
            }
        }

        if ([] === $sendable && strtolower((string) $this->displayAddress) === $address) {
            return true;
        }

        return $this->catchesAddress($address);
    }

    /**
     * The display name mail from one address goes out under.
     *
     * The alias's own name when it has one, the account's otherwise — the same
     * rule the From selector labels its options by, so what the selector shows
     * is what the recipient sees. An address with no alias row (a catch-all
     * address, an account not yet seeded) has only the account's name to use.
     *
     * `$chosen` is a name somebody picked for this address in the From menu
     * (#764). It is used when the address may send under it — its own name or
     * one of its other names — and ignored otherwise, so a name taken off the
     * address since a draft was written falls back to the address's name
     * rather than going out unchecked. A draft carries its name in
     * Message::$fromName, which is what the send passes here.
     */
    public function senderNameFor(?string $address, ?string $chosen = null): ?string
    {
        $address = strtolower(trim((string) $address));

        foreach ($this->aliases as $alias) {
            if ($alias->address !== $address) {
                continue;
            }

            if (true === $alias->sendsUnder($chosen)) {
                return $chosen;
            }

            if (null !== $alias->displayName) {
                return $alias->displayName;
            }
        }

        return $this->name;
    }
}
