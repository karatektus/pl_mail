<?php

declare(strict_types=1);

namespace App\Jmap\Session;

use App\Domain\DTO\Push\NotifyScope;
use App\Domain\Enum\Template\DateFormatPreset;
use App\Domain\Enum\Template\TemplateVariable;
use App\Domain\Enum\Theme\ActionButtonStyle;
use App\Domain\Enum\Theme\BackgroundKind;
use App\Domain\Enum\Theme\BackgroundPreset;
use App\Domain\Enum\Theme\Density;
use App\Domain\Enum\Theme\FontFamily;
use App\Domain\Enum\Theme\Layout;
use App\Domain\Enum\Theme\LogoMotif;
use App\Domain\Enum\Theme\LogoStyle;
use App\Domain\Enum\Theme\Theme;
use App\Domain\Enum\Theme\UnreadEmphasis;
use App\Domain\DTO\Mail\MailboxRights;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Embeddable\Appearance;
use App\Entity\Embeddable\MessageList;
use App\Entity\Mail\Account;
use App\Service\Mail\SendSize\SendSizeLimit;
use App\Entity\User\User;
use App\Jmap\Account\Holdings;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\Owner;
use App\Jmap\Mail\SubmissionEnvelope;
use App\Jmap\Mapper\AppearanceMapper;
use App\Jmap\Mapper\MailRuleMapper;
use App\Jmap\Mapper\PreferencesMapper;
use App\Jmap\Method\Contact\ContactAutocompleteMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Query\EmailQueryRunner;
use App\Service\Mail\Document\AppPreviewGrant;
use App\Service\Settings\Catalogue\SettingType;
use App\Service\System\AppVersion;
use App\Service\Ai\AiPermissions;
use App\Service\Ai\Job\AiJobFeatureRegistry;
use App\Service\Calendar\RecurrenceMaterialiser;
use App\Jmap\Push\FcmSettings;
use App\Service\Crypto\DecryptedMail;
use App\Service\Crypto\DecryptedMailPolicy;
use App\Entity\Crypto\MailboxKeyCopy;
use App\Service\Crypto\MailboxKeys;
use App\Service\Crypto\SendingKey;
use App\Service\Crypto\RecipientKeys;
use App\Service\Health\AccountHealthInspector;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\SendPermission;
use App\Service\Policy\PolicyResolver;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\Mail\ThreadPinService;
use App\Service\User\DevicePairingService;
use App\Twig\SenderAvatarExtension;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds the JMAP Session object (RFC 8620 §2) returned from /jmap/session and
 * /.well-known/jmap. One JMAP account is exposed per connected mail account, so
 * a single login enumerates all of the user's mail; a unified inbox is a
 * client-side concern (one Email/query per account, merged in the client).
 *
 * NOTE — the ONLY place coupled to the mail-account entity shape. It reads:
 *   User::$accounts: iterable<Account>
 *   Account::$id: ?int
 *   Account::$email: ?string
 *   Account::$backfillTarget: ?int — how much of the mailbox is in
 *   Account::needsBackfill(): bool
 * Adjust these if the shape moves and nothing else changes. They are
 * properties, not accessors — this said getId() and getEmail() long after the
 * getters were gone, which is the one way a note like this can be worse than
 * absent: it is here to be trusted without checking. $backfillTarget is a
 * virtual property over the `settings` JSONB bag rather than a column, which
 * changes nothing here and everything in a migration.
 */
final class SessionBuilder
{
    public function __construct(
        private readonly JmapAccounts $jmapAccounts,
        private readonly AppearanceMapper $appearanceMapper,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly FcmSettings $fcmSettings,
        private readonly AccountHealthInspector $health,
        private readonly string $vapidPublicKey,
        private readonly ?DecryptedMailPolicy $decryptedMail = null,
        private readonly ?ThreadPinService $pins = null,
        private readonly ?AiJobFeatureRegistry $aiFeatures = null,
        private readonly ?SharedMailboxPreferences $preferences = null,
        private readonly ?SendPermission $sendPermission = null,
        private readonly ?PolicyResolver $policies = null,
        private readonly ?MailboxAccess $access = null,
        private readonly ?UserRepository $users = null,
        private readonly ?SendingKey $sendingKeys = null,
        private readonly ?MailboxKeys $mailboxKeys = null,
        private readonly ?PreferencesMapper $preferencesMapper = null,
        private readonly ?AiPermissions $aiPermissions = null,
        private readonly ?AppVersion $appVersion = null,
        private readonly ?SendSizeLimit $sendSizes = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function build(User $user): array
    {
        $apiUrl = $this->urlGenerator->generate('jmap_api', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $base = (string) preg_replace('#/jmap/api$#', '', $apiUrl);

        $accounts = [];
        $primaryId = null;
        // Calendars, task lists and address books are each published under
        // the account that owns them (pl_mail#923): a mail account's under its
        // id, a connection's under its own account, the user's own under
        // `local`. A client reads every account that lists the capability and
        // finds each collection once.
        $holdings = $this->jmapAccounts->holdings($user);

        foreach ($this->jmapAccounts->mailAccounts($user) as $account) {
            $accountId = (string) $account->id;
            $primaryId ??= $accountId;

            $accountCapabilities = [
                Capability::MAIL => $this->mailAccountCapabilities($account),
                Capability::SUBMISSION => $this->submissionCapabilities(),
                Capability::SYNC => $this->syncAccountCapabilities($account),
                // On every account. The address book is the user's, and
                // Contact/autocomplete returns no ids for a client to key by
                // (accountId, id) — so there is nothing here to draw once per
                // account, and a client composing from the second account can
                // ask the account it is composing from.
                Capability::CONTACTS => new \stdClass(),
                // Whether this account's encrypted mail is to be decrypted and
                // handed over (DecryptedMail/pending, DecryptedMail/store).
                Capability::KEYS => ['keepsDecryptedMail' => true === $this->decryptedMail?->keeps($account)],
                // The user's tabs, answered by every account — see
                // Capability::INBOX_TABS.
                Capability::INBOX_TABS => new \stdClass(),
                // The user's unified inboxes, likewise — see
                // Capability::UNIFIED_INBOXES.
                Capability::UNIFIED_INBOXES => new \stdClass(),
                // The merged label list's rows — Capability::LABEL_GROUPS.
                Capability::LABEL_GROUPS => new \stdClass(),
                // How this account is drawn: the colour of its dot and of
                // the corner mark on its rows, which an app draws itself and
                // so has to be told (pl_mail_android#132). See
                // Capability::ACCOUNT.
                Capability::ACCOUNT => $this->accountAppearance($account) + $this->sharedOwn($user, $account),
            ];

            $held = $holdings[$accountId] ?? null;

            $accounts[$accountId] = [
                'name' => (string) ($account->label ?? $account->email),
                'isPersonal' => true,
                'isReadOnly' => false,
                'accountCapabilities' => $accountCapabilities + (null === $held ? [] : $this->collectionCapabilities($held)),
            ];
        }

        // Mailboxes shared with this person (#1068), each an account of its
        // own after theirs. Not personal, and read-only for someone who may
        // only read: they can neither file, mark nor write in it. The user's
        // tabs, unified inboxes and address book are answered by their own
        // accounts, so they are not repeated here.
        foreach ($this->jmapAccounts->sharedMailAccounts($user) as $entry) {
            $account   = $entry['account'];
            $rights    = $entry['rights'];
            $accountId = (string) $account->id;

            $accountCapabilities = [
                Capability::MAIL => ['mayCreateTopLevelMailbox' => $rights->mayOrganize()] + $this->mailAccountCapabilities($account),
                Capability::SYNC => $this->syncAccountCapabilities($account),
                Capability::KEYS => ['keepsDecryptedMail' => true === $this->decryptedMail?->keeps($account)] + $this->mailboxKeyOf($user, $account),
                Capability::ACCOUNT => $this->sharedAppearance($user, $account),
                Capability::SHARED_MAILBOX => $this->sharedMailboxCapability($user, $account, $rights),
            ];

            if ($rights->maySend()) {
                $accountCapabilities[Capability::SUBMISSION] = $this->submissionCapabilities();
            }

            $held = $holdings[$accountId] ?? null;

            $accounts[$accountId] = [
                'name' => (string) ($this->preferences?->of($user, $account)->nickname ?? $account->label ?? $account->email),
                'isPersonal' => false,
                'isReadOnly' => false === $rights->mayFlag() && false === $rights->mayDraft(),
                // Its calendars, task lists and address books (#1073).
                'accountCapabilities' => $accountCapabilities + (null === $held ? [] : $this->collectionCapabilities($held)),
            ];
        }

        // The connections that carry calendars, lists or books, and the local
        // account: accounts with no mail, holding only those.
        foreach ($holdings as $accountId => $held) {
            if (null !== $held->owner->account || false === $held->holdsAnything()) {
                continue;
            }

            $accounts[$accountId] = [
                'name' => $held->owner->name(JmapAccounts::LOCAL_NAME),
                'isPersonal' => true,
                'isReadOnly' => false,
                'accountCapabilities' => $this->collectionCapabilities($held),
            ];
        }

        $primaryAccounts = [];

        if (null !== $primaryId) {
            $primaryAccounts[Capability::MAIL] = $primaryId;
            // Every account lists submission, so the primary one is the mail
            // one. Left out, a client that asks primaryAccounts which account
            // sends — plMail's own JMAP client does — finds none, and falls
            // back to SMTP while the capability says it need not.
            $primaryAccounts[Capability::SUBMISSION] = $primaryId;
            $primaryAccounts[Capability::CONTACTS] = $primaryId;
            $primaryAccounts[Capability::INBOX_TABS] = $primaryId;
            $primaryAccounts[Capability::UNIFIED_INBOXES] = $primaryId;
            $primaryAccounts[Capability::LABEL_GROUPS] = $primaryId;
        }

        // The local account is where a new calendar, list or card goes when
        // the client picks nothing, so it is the primary one for all three.
        $primaryAccounts[Capability::CALENDARS] = Owner::LOCAL;
        $primaryAccounts[Capability::TASKS] = Owner::LOCAL;
        $primaryAccounts[Capability::IETF_CONTACTS] = Owner::LOCAL;

        // Empty JMAP maps must serialise as {} rather than [].
        $accountsValue = new \stdClass();

        if (count($accounts) > 0) {
            $accountsValue = $accounts;
        }

        $primaryAccountsValue = new \stdClass();

        if (count($primaryAccounts) > 0) {
            $primaryAccountsValue = $primaryAccounts;
        }

        return [
            'capabilities' => [
                Capability::CORE => $this->coreCapabilities(),
                Capability::MAIL => new \stdClass(),
                Capability::SUBMISSION => new \stdClass(),
                Capability::PUSH => $this->pushCapabilities(),
                Capability::CALENDARS => new \stdClass(),
                Capability::TASKS => new \stdClass(),
                Capability::IETF_CONTACTS => new \stdClass(),
                Capability::APPEARANCE => $this->appearanceCapabilities($user),
                // Empty at the top level on purpose: backfill progress is a
                // property of one account, and every value lives in that
                // account's entry under the same URN.
                Capability::SYNC => new \stdClass(),
                Capability::ACCOUNT => new \stdClass(),
                // Empty at the top level: the rights are per shared account.
                Capability::SHARED_MAILBOX => new \stdClass(),
                Capability::POLICIES => $this->policiesCapabilities($user),
                Capability::CONTACTS => $this->contactsCapabilities($base),
                Capability::TEMPLATES => $this->templatesCapabilities(),
                Capability::KEYS => $this->keysCapabilities(),
                Capability::INBOX_TABS => new \stdClass(),
                // The icon names an inbox can carry, so a client can map the
                // whole set to its own glyphs before the first get answers.
                Capability::UNIFIED_INBOXES => [
                    'icons' => array_map(
                        static fn (\App\Domain\Enum\Mail\UnifiedInboxIcon $icon): string => $icon->value,
                        \App\Domain\Enum\Mail\UnifiedInboxIcon::cases(),
                    ),
                ],
                // The pin choices and count (#654), so an app can ask "pin
                // anyway?" as the web does. A hint, stale the way the
                // appearance above is: the count is as of this Session.
                Capability::PINS => [
                    'reminderAt'   => $user->pinReminderAt,
                    'durationDays' => $user->pinDurationDays,
                    'keepOnMove'   => $user->pinKeepOnMove,
                    'pinnedCount'  => $this->pins?->activeCount($user) ?? 0,
                ],
                // Conversations or single emails (#615), so an app lists the
                // way the person chose on the web: Email/query with
                // collapseThreads, or without.
                Capability::LIST_VIEW => [
                    'conversationView' => $user->conversationView,
                    // Labels listed under each account (#690, #698): a label's
                    // Mailboxes on several accounts are then rows of their own,
                    // and a rename from under one is Mailbox/set with
                    // "plmail:renameScope": "account".
                    'labelsByAccount' => $user->labelsByAccount,
                    // Each mailbox's labels kept apart in LABELS rather than
                    // merged into LabelGroup rows (#1347).
                    'labelsApart' => $user->labelsApart,
                ],
                // Whether every message's images load, and the methods for the
                // senders whose images do (pl_mail_android#57).
                Capability::REMOTE_IMAGES => [
                    'alwaysShowImages' => $user->alwaysShowImages,
                ],
                // Whether this person sends reactions (#1151). Email/get's
                // `canReact` already says it per Email; this is for a client
                // that wants to know before it asks.
                Capability::REACTIONS => [
                    'sendReactions' => $user->sendReactions,
                ],
                // Whether this person deletes for good (#1401): Email/purge is
                // refused while it is off, so an app draws no Delete now.
                Capability::DISPOSAL => [
                    'deleteNow' => $user->deleteNowButtons,
                ],
                // How long a preview page's grant lasts (#1404).
                Capability::ATTACHMENT_PREVIEW => [
                    'grantLifetime' => AppPreviewGrant::LIFETIME,
                ],
                // Saving an attachment to a connection, from the server
                // (pl_mail_android#24): Integration/get and /upload. Attaching
                // from one (pl_mail_android#176) shows previews from
                // `thumbnailUrl` (#943), a template like `downloadUrl` so a
                // proxy in front of the server stays the operator's business.
                Capability::INTEGRATIONS => [
                    'thumbnailUrl' => $base.'/jmap/integrations/{integrationId}/thumbnail?file={fileId}',
                ],
                // The AI features this person may ask for (#946), each with
                // what an app needs to offer it. A feature switched off — by
                // the installation or in their own Settings → AI — is absent,
                // so an empty object means "offer nothing". Advertised either
                // way, so an app can tell "nothing on" from "a server from
                // before AiJob".
                Capability::AI => [
                    'features' => (object) ($this->aiFeatures?->capabilitiesFor($user) ?? []),
                ],
                // What a scope key may look like, and the list a user who has
                // not chosen gets — so a client can draw its switches before
                // the first NotificationSettings/get answers.
                Capability::NOTIFICATIONS => [
                    'scopePrefixes' => [NotifyScope::CATEGORY_PREFIX, NotifyScope::TAB_PREFIX, NotifyScope::LABEL_PREFIX],
                    'defaultScopes' => [NotifyScope::PRIMARY],
                ],
                // The choices and ranges each Preferences property accepts
                // (#1119), so an app bounds its controls before the first get.
                Capability::PREFERENCES => ($this->preferencesMapper ?? new PreferencesMapper())->capability($user, $this->aiPermissions),
                // The filter vocabulary (#1121), so an app builds its editor
                // from what this server's rules accept.
                Capability::RULES => MailRuleMapper::capability(),
                // The settings catalogue (#1030): which kinds of control it
                // uses, so an app can tell a new one from a broken answer, and
                // the server's version as the web's footer shows it.
                Capability::USER_SETTINGS => [
                    'types'         => array_map(static fn (SettingType $type): string => $type->value, SettingType::cases()),
                    'serverVersion' => $this->appVersion?->label(),
                ],
            ],
            'accounts' => $accountsValue,
            'primaryAccounts' => $primaryAccountsValue,
            'username' => $user->getUserIdentifier(),
            'apiUrl' => $apiUrl,
            'downloadUrl' => $base.'/jmap/download/{accountId}/{blobId}/{name}?accept={type}',
            'uploadUrl' => $base.'/jmap/upload/{accountId}',
            'eventSourceUrl' => $base.'/jmap/eventsource?types={types}&closeafter={closeafter}&ping={ping}',
            'state' => $this->jmapAccounts->sessionState($user),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function coreCapabilities(): array
    {
        return [
            'maxSizeUpload' => 50_000_000,
            'maxConcurrentUpload' => 4,
            'maxSizeRequestObject' => 10_000_000,
            'maxConcurrentRequests' => 4,
            'maxCallsInRequest' => 32,
            'maxObjectsInGet' => 500,
            'maxObjectsInSet' => 500,
            'collationAlgorithms' => [
                'i;ascii-numeric',
                'i;ascii-casemap',
                'i;unicode-casemap',
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function mailAccountCapabilities(Account $account): array
    {
        return [
            'maxMailboxesPerEmail' => null,
            'maxMailboxDepth' => null,
            'maxSizeMailboxName' => 255,
            'maxSizeAttachmentsPerEmail' => $this->attachmentAllowance($account),
            // Every comparator Email/query takes (EmailQueryRunner). `pinned`
            // and `relevance` are plMail's (#654, #1402); `sentAt` was always
            // accepted and only missing from this list.
            'emailQuerySortOptions' => ['receivedAt', 'sentAt', 'from', 'to', 'subject', 'size', 'pinned', EmailQueryRunner::RELEVANCE],
            'mayCreateTopLevelMailbox' => true,
            // A plMail key in the standard object: Email/set stores an
            // `identityId` named on a draft. A client has to know before it
            // sends one, because a server from before this refuses the whole
            // patch for naming a property it cannot update — and the patch is
            // an autosave. Clients ignore keys they do not know.
            'draftIdentity' => true,
            // The domains every address of which this account may write from
            // (#1173), for a From picker that lets one be typed. An address
            // identity's id is `addr-` and its base64url; see IdentityResolver.
            // None for Gmail and Microsoft, which rewrite such a From.
            'catchAllDomains' => true === $account->isGmail() || true === $account->isMicrosoft()
                ? []
                : $account->catchAllDomains,
        ];
    }

    /**
     * The draft's account capability for tasks (#870).
     *
     * One list per task, as a plMail Task has one list. Repeating tasks are not
     * expanded — a plMail repeating task is one row that moves on when ticked,
     * with a finished entry left behind — so Task/query refuses
     * expandRecurrences and the duration it may span is none. Lists are made
     * in the local account only, so only that one may create them.
     *
     * @return array<string,mixed>
     */
    private function taskAccountCapabilities(bool $mayCreateTaskList): array
    {
        return [
            'maxTaskListsPerTask' => 1,
            'minDateTime' => '0001-01-01T00:00:00Z',
            'maxDateTime' => '9999-12-31T23:59:59Z',
            'maxExpandedQueryDuration' => 'P0D',
            'mayCreateTaskList' => $mayCreateTaskList,
        ];
    }

    /**
     * The calendar, task and contact capabilities of one owner account: the
     * ones for what it holds.
     *
     * @return array<string, mixed>
     */
    private function collectionCapabilities(Holdings $held): array
    {
        $capabilities = [];

        if (true === $held->calendars) {
            $capabilities[Capability::CALENDARS] = $this->calendarAccountCapabilities();
        }

        if (true === $held->tasks) {
            $capabilities[Capability::TASKS] = $this->taskAccountCapabilities($held->owner->isLocal());
        }

        if (true === $held->contacts) {
            $capabilities[Capability::IETF_CONTACTS] = [
                'maxAddressBooksPerCard' => 1,
                'mayCreateAddressBook' => false,
            ];
        }

        return $capabilities;
    }

    /**
     * The draft's account capability for calendars (draft-ietf-jmap-calendars
     * §1.5). One calendar per event, because plMail files an event in exactly
     * one. No expanded query longer than a year, and the horizon itself
     * stated: occurrences are materialised to RecurrenceMaterialiser's horizon
     * and no further, so a window past it would answer from a partial index.
     *
     * mayCreateCalendar is false because Calendar/set is not implemented: the
     * two provisioned roles are created by CalendarProvisioner and a subscribed
     * one by the subscribe flow, neither of which a JMAP create could stand in
     * for.
     *
     * @return array<string,mixed>
     */
    private function calendarAccountCapabilities(): array
    {
        return [
            'maxCalendarsPerEvent' => 1,
            'minDateTime' => '0001-01-01T00:00:00Z',
            'maxDateTime' => '9999-12-31T23:59:59Z',
            'maxExpandedQueryDuration' => 'P1Y',
            'maxParticipantsPerEvent' => 0,
            'mayCreateCalendar' => false,
            // A plMail key in the draft's object, as draftIdentity is in the
            // mail one: the window CalendarEvent/query can be trusted over,
            // stated rather than left for a client to discover as a recurring
            // meeting that stops. Clients ignore keys they do not know.
            'materialisedHorizon' => [
                'past' => RecurrenceMaterialiser::HORIZON_PAST,
                'future' => RecurrenceMaterialiser::HORIZON_FUTURE,
            ],
        ];
    }

    /**
     * How much of this account the server has actually got hold of, so a client
     * can say *why* a mail the user remembers is not in a search result.
     *
     * The server intends to hold everything — there is no retention setting any
     * more — so the only honest gap left is a backfill that has not finished
     * walking the mailbox yet. That is worth publishing on its own: without it,
     * mail the server has not fetched yet and mail the phone has not caught up
     * on look identical from the phone (an empty result) and they want opposite
     * reactions. The numbers are:
     *
     *  - `backfillTarget` — how far back a *completed* backfill actually
     *    reached: 0 for the whole mailbox, null when none has finished yet. A
     *    positive number is a stopping point left over from the retired sync
     *    cap, which is unfinished rather than complete.
     *  - `backfillPending` — whether anything is still owed. Account::
     *    needsBackfill() decides it, so it cannot disagree with the sync
     *    engine's own decision to keep walking back. It is NOT "a backfill is
     *    running this second" — nothing records that, and a client would read a
     *    running/not-running flag as progress.
     *  - `needsAttention` / `attentionKind` / `attentionSeverity` — whether
     *    this account has stopped working, and what kind of stopped. See
     *    below.
     *
     * ## Why health is published here at all
     *
     * A dead OAuth grant is invisible to a JMAP client. The account stays in
     * the session, every method keeps answering, and no mail ever arrives
     * again — so the phone shows an inbox that has simply gone quiet, with
     * nothing to explain it and nothing to press. The browser has had a clear
     * "reconnect this account" affordance since v0.0.34 and clients had no way
     * to know the same fact.
     *
     * The **kind and severity only**, never the rendered card. Titles, bodies
     * and repair buttons are translated Twig with routes attached, and a JMAP
     * client cannot use a Symfony route; what it needs is a token it can map to
     * its own sentence and its own screen. `account_reconnect` in particular
     * ends in an OAuth browser flow, so the honest thing for a phone to do is
     * say what is wrong and send the user to the web UI, which it can only do
     * if it is told.
     *
     * Costs nothing per request: AccountHealthInspector::inspectAccount() reads
     * fields already hydrated on the Account and issues no query.
     *
     * @return array<string,mixed>
     */
    /**
     * The account's colour, as `#rrggbb`: `color` for a light theme and
     * `darkColor` for a dark one — the two shades the web paints the palette
     * entry in, or the user's own colour as both (#638).
     *
     * Hexes rather than the palette index, so a client does not have to carry
     * a copy of the palette that goes stale the day it changes. Like every
     * value in the Session it is as fresh as the client's copy of the Session:
     * a colour changed on the web arrives with the next one it reads.
     *
     * @return array{color: string, darkColor: string}
     */
    /**
     * What the account can send in attachments, as RFC 8621 counts them: the
     * files' own bytes, before encoding (#1205).
     *
     * The account's limit is on the whole message, encoded (SendSizeLimit), so
     * it is turned back into file bytes: less the room for headers and body,
     * less a third for base64 and its line breaks. An app then refuses a file
     * the web would, before uploading it. 50 MB — RFC 8621's own example —
     * where the limit is not known yet, as this said before it was known at all.
     */
    private function attachmentAllowance(Account $account): int
    {
        $limit = $this->sendSizes?->limitFor($account);

        if (null === $limit) {
            return 50_000_000;
        }

        return max(0, intdiv(max(0, $limit - 64 * 1024) * 3 * 76, 4 * 78));
    }

    private function accountAppearance(Account $account): array
    {
        $shades = SenderAvatarExtension::accountShades($account);

        // `managed` and `hidden` since #988: an administrator set the mailbox
        // up, so an app offers no way to remove it, and its owner put it away,
        // so an app leaves it out of what it shows as the web does.
        return [
            'color'     => $shades['light'],
            'darkColor' => $shades['dark'],
            'managed'   => $account->managed,
            'hidden'    => $account->hidden,
        ];
    }

    /**
     * Whether the person's own mailbox is shared with anybody right now
     * (#1105), the web's `mailbox_shared()` for the account menu.
     *
     * An app needs it for the one case the policy alone gets wrong: with
     * "Share own mailboxes" switched off, the web still offers Share… on a
     * mailbox that already has shares, so the owner can take them away
     * (AccountShareController::remove() is allowed whatever the policy says).
     * Without this an app would hide the way out with the way in.
     *
     * One read for all of the person's accounts: MailboxAccess::isSharedFor()
     * answers their own from sharedWith(), which loads them together.
     *
     * @return array{shared: bool}
     */
    private function sharedOwn(User $user, Account $account): array
    {
        return ['shared' => true === $this->access?->isSharedFor($user, $account)];
    }

    /**
     * A shared mailbox's own key (#983, #1077): its fingerprint, and whether
     * this member holds a copy in their keyring (Keyring/get `mailboxKeys`).
     * Null when the mailbox has no key of its own; held false is the web's
     * "waiting for the key", which an administrator's browser hands over.
     *
     * @return array{mailboxKey: array{fingerprint: string, held: bool}|null}
     */
    private function mailboxKeyOf(User $user, Account $account): array
    {
        $key = $this->sendingKeys?->mailbox($account);

        return ['mailboxKey' => null === $key ? null : [
            'fingerprint' => $key->fingerprint,
            'held'        => [] !== array_filter(
                $this->mailboxKeys?->copiesFor($user) ?? [],
                static fn (MailboxKeyCopy $copy): bool => $copy->mailboxKey === $key,
            ),
        ]];
    }

    /**
     * How a shared mailbox is drawn for this member: its colour, or the one
     * they picked for it, and whether they put it away (#1068). Never
     * managed from their side: only the owner or an administrator removes it.
     *
     * @return array<string,mixed>
     */
    private function sharedAppearance(User $user, Account $account): array
    {
        $appearance = $this->accountAppearance($account);
        $preference = $this->preferences?->of($user, $account);

        if (null !== $preference && (null !== $preference->colorIndex || null !== $preference->customColor)) {
            $shades                  = SenderAvatarExtension::accountShades($account, $preference->colorIndex, $preference->customColor);
            $appearance['color']     = $shades['light'];
            $appearance['darkColor'] = $shades['dark'];
        }

        $appearance['managed'] = true;
        $appearance['hidden']  = true === $preference?->hidden;

        return $appearance;
    }

    /**
     * What this person may do in a shared mailbox (#1068), the rights the web
     * checks, spelled out so an app offers only what will be accepted.
     *
     * @return array<string,mixed>
     */
    private function sharedMailboxCapability(User $user, Account $account, MailboxRights $rights): array
    {
        // An organisation mailbox (#1092) has no owner to name: its holder
        // is nobody.
        $owner = true === $account->isOrganisation ? null : $account->usr;

        return [
            'organisation' => $account->isOrganisation,
            'owner'     => null === $owner ? null : [
                'id'    => (string) $owner->id,
                'name'  => self::nameOf($owner),
                'email' => $owner->email,
            ],
            'mail'      => null !== $rights->mail ? $rights->mail->value : ($rights->manage ? 'organize' : null),
            'send'      => $rights->sendMode()->value,
            'manage'    => $rights->mayManage(),
            'mayFlag'   => $rights->mayFlag(),
            'mayDraft'  => $rights->mayDraft(),
            'maySend'   => $rights->maySend(),
            // The mailbox's addresses this person may write from; Identity/get
            // lists the same ones.
            'addresses' => null === $this->sendPermission ? [] : $this->sendPermission->addressesFor($user, $account),
            'senderName' => $this->preferences?->of($user, $account)->senderName,
            // Everyone on the mailbox (#1070), for the names on presence and
            // assignment: the owner first, then the members. `mayBeAssigned`
            // is who Thread/set `assigneeId` accepts.
            'people'     => $this->peopleOf($account),
        ];
    }

    /** @return list<array{id: string, name: string, mayBeAssigned: bool}> */
    private function peopleOf(Account $account): array
    {
        if (null === $this->access || null === $this->users) {
            return [];
        }

        $members = $this->access->membersOf($account);
        $people  = [];
        $owner   = true === $account->isOrganisation ? null : $account->usr;

        if (null !== $owner) {
            $people[] = ['id' => (string) $owner->id, 'name' => self::nameOf($owner), 'mayBeAssigned' => true];
        }

        foreach ($this->users->findBy(['id' => array_keys($members)], ['nameFirst' => 'ASC', 'id' => 'ASC']) as $member) {
            if (null !== $member->deletedAt) {
                continue;
            }

            $people[] = ['id' => (string) $member->id, 'name' => self::nameOf($member), 'mayBeAssigned' => $members[$member->id]->maySend()];
        }

        return $people;
    }

    private static function nameOf(User $user): string
    {
        $name = trim(sprintf('%s %s', $user->nameFirst ?? '', $user->nameLast ?? ''));

        return '' === $name ? (string) $user->email : $name;
    }

    /**
     * What an administrator allows this person (#1069), added up over their
     * groups: each feature switch, and the rules for adding mailboxes.
     *
     * @return array<string,mixed>
     */
    private function policiesCapabilities(User $user): array
    {
        if (null === $this->policies) {
            return [];
        }

        $policies = $this->policies->for($user);
        $features = [];

        foreach (PolicyKey::listed() as $key) {
            if ($key->isFeature()) {
                $features[$key->value] = $policies->allows($key);
            }
        }

        return [
            // An app sends an administrator to Admin → Mailboxes for a broken
            // organisation mailbox, and anybody else to its manager (#1106).
            'isAdmin'   => in_array(User::ROLE_ADMIN, $user->getRoles(), true),
            'features'  => $features,
            'mailboxes' => [
                // yes, domains (only those below) or no
                'add'                   => $policies->value(PolicyKey::OwnMailboxes),
                'domains'               => $policies->mailboxDomains(),
                'max'                   => $policies->maxMailboxes(),
                'oauth'                 => $policies->allows(PolicyKey::OAuth),
                'managedServerSettings' => $policies->allows(PolicyKey::ManagedServerSettings),
                // Whether this person may share their own mailboxes (#1094).
                'shareOwn'              => $policies->allows(PolicyKey::ShareOwnMailboxes),
            ],
        ];
    }

    private function syncAccountCapabilities(Account $account): array
    {
        $issue = $this->health->inspectAccount($account);

        return [
            'backfillTarget' => $account->backfillTarget,
            'backfillPending' => $account->needsBackfill(),
            'needsAttention' => null !== $issue,
            'attentionKind' => $issue?->kind->value,
            'attentionSeverity' => $issue?->severity->value,
        ];
    }

    /**
     * The user's chosen appearance, plus the vocabulary it is drawn from.
     *
     * Per user, not per account — which is why it sits in the Session's
     * top-level capabilities rather than in accountCapabilities beside the
     * backfill numbers. A user has one theme and three mailboxes.
     *
     * The current values are a *hint*, and the compact subset for that reason:
     * the Session's `state` is a hash of the user's account ids, so it does
     * not move when a theme changes and a client holding an old Session holds
     * an old theme. Appearance/get is the authoritative read. What is here is
     * enough to paint the chrome on the first frame instead of flashing the
     * wrong palette while the first API call is in flight.
     *
     * The vocabularies and ranges are published because Appearance/set refuses
     * everything outside them. A closed vocabulary a client can only discover
     * by being refused is a client that ships a theme picker with a broken
     * entry; `layoutDefaults` is the knob preset each layout seeds, so a
     * client's sliders can sit where the web pane's do.
     *
     * `logoStyles` and `logoMotifs` are the exception to that sentence and are
     * published for the stronger version of the same reason. The logo
     * properties are read-only (see AppearanceMapper), so there is no refusal
     * for a client to learn the sets from — it simply receives a word, and a
     * word it does not recognise is indistinguishable from a bug. A client that
     * maps icons and colourways onto assets of its own needs the whole lists to
     * know when it is holding one it has nothing for. (The paint vocabulary is
     * `original` followed by `logoStyles`, so it needs no list of its own.)
     * They are published here rather than in the compact hint beside them
     * because a vocabulary is the same for every user and every release of the
     * server, so it cannot go stale in a cached Session the way a current value
     * can.
     *
     * @return array<string,mixed>
     */
    private function appearanceCapabilities(User $user): array
    {
        return [
            'appearance' => $this->appearanceMapper->compact($user->appearance),
            // Whether this person wants their inbox in category tabs — see
            // CategorySorting::$tabs. Not an appearance property, though
            // Appearance/get serves it and Appearance/set changes it
            // (android#11); published beside the hint because it is the
            // same kind of fact, one user-level choice about how the lists are
            // drawn, and a client that draws tabs of its own from
            // Thread.category has no other way to learn that it should not.
            // A hint like the one above it, and stale the same way.
            'inboxTabs' => $user->categorySorting->tabs,
            'themes' => array_column(Theme::cases(), 'value'),
            'logoStyles' => array_column(LogoStyle::cases(), 'value'),
            'logoMotifs' => array_column(LogoMotif::cases(), 'value'),
            'layouts' => array_column(Layout::cases(), 'value'),
            'densities' => array_column(Density::cases(), 'value'),
            'backgroundKinds' => array_column(BackgroundKind::cases(), 'value'),
            'backgroundPresets' => array_column(BackgroundPreset::cases(), 'value'),
            'unreadEmphases' => array_column(UnreadEmphasis::cases(), 'value'),
            'actionButtonStyles' => array_column(ActionButtonStyle::cases(), 'value'),
            'fontFamilies' => array_column(FontFamily::cases(), 'value'),
            'layoutDefaults' => array_combine(
                array_column(Layout::cases(), 'value'),
                array_map(static fn (Layout $layout): array => $layout->defaults(), Layout::cases()),
            ),
            // The clamps in Appearance's setters, read off the setters' own
            // constants and stated rather than discovered: a value outside
            // these is stored at the nearest end and reported back in
            // Appearance/set's `updated` map.
            'ranges' => [
                'paneAlpha' => Appearance::RANGE_PANE_ALPHA,
                'popoverAlpha' => Appearance::RANGE_POPOVER_ALPHA,
                'paneBlur' => Appearance::RANGE_PANE_BLUR,
                'radius' => Appearance::RANGE_RADIUS,
                'scrimAlpha' => Appearance::RANGE_SCRIM_ALPHA,
                'mainAlpha' => Appearance::RANGE_MAIN_ALPHA,
                'previewLines' => MessageList::RANGE_PREVIEW_LINES,
                'fontScale' => Appearance::RANGE_FONT_SCALE,
            ],
        ];
    }

    /**
     * The closed vocabularies a template is written in: which variables exist,
     * who fills each, and the date formats a `{{date}}` token may name.
     *
     * Published rather than left to the documentation because an editor has to
     * offer exactly these — a variable the server does not know is left in the
     * text as braces, and a client that offered one would be offering a typo.
     * `filledBy` is the split TemplateRenderer documents: "server" is always a
     * value in Template/render's answer, "recipient" is one only when a
     * recipient was given and could answer it.
     *
     * No per-account entry and no primary account: templates are the user's.
     *
     * @return array<string, mixed>
     */
    private function templatesCapabilities(): array
    {
        return [
            'variables' => array_map(
                static fn (TemplateVariable $variable): array => [
                    'name'     => $variable->value,
                    'group'    => $variable->group(),
                    'filledBy' => true === $variable->isRecipient() ? 'recipient' : 'server',
                ],
                TemplateVariable::cases(),
            ),
            'dateFormats'     => array_map(
                static fn (DateFormatPreset $preset): string => $preset->value,
                DateFormatPreset::cases(),
            ),
            'dateOffsetUnits' => ['d', 'w', 'm'],
            'maxNameLength'   => 255,
        ];
    }

    /**
     * The constants a client needs to open what Keyring/get hands it, the
     * same ones assets/crypto/aead.js and keyring.js use: every wrapping is
     * `v1.<iv>.<ciphertext>` (base64), AES-256-GCM with the purpose string as
     * associated data. See docs/CLIENT_DEVELOPMENT.md.
     *
     * @return array<string, mixed>
     */
    private function keysCapabilities(): array
    {
        return [
            'kdf'                     => ['algorithm' => 'PBKDF2-SHA256', 'wrapKeyInfo' => 'plmail/user-key-wrap'],
            'purposes'                => [
                'userKey'         => 'plmail/user-key',
                'addressKeyToken' => 'plmail/address-key-token',
                'pairingTransfer' => DevicePairingService::TRANSFER_PURPOSE,
                'smimeKey'        => 'plmail/smime-key',
                // A receiving key's token (#983, #1077): what opens the key a
                // shared mailbox's key copies are encrypted to. As in
                // assets/crypto/aead.js.
                'receivingKeyToken' => 'plmail/receiving-key-token',
            ],
            'decryptedMailAllowed'    => true === $this->decryptedMail?->allowedOnInstall(),
            'maxDecryptedMailSize'    => DecryptedMail::MAX_BYTES,
            'maxContactKeyLookups'    => RecipientKeys::MAX_RECIPIENTS,
        ];
    }

    /**
     * The two numbers Contact/autocomplete would otherwise make a client
     * discover: what it gets when it asks for nothing, and the point past which
     * a larger "limit" stops making the list longer. Server-wide rather than
     * per-account, because the address book is the user's and the cap is the
     * method's.
     *
     * Read off the method so there is one place per fact.
     *
     * @return array<string,mixed>
     */
    private function contactsCapabilities(string $base): array
    {
        return [
            'apiUrl' => $base.'/jmap/contacts',
            'maxSuggestions' => ContactAutocompleteMethod::MAX_LIMIT,
            'defaultSuggestions' => ContactAutocompleteMethod::DEFAULT_LIMIT,
        ];
    }

    /**
     * Which push transports this installation can actually deliver over.
     *
     * `vapidPublicKey` is what clients pass as applicationServerKey when
     * creating a browser push subscription; empty means Web Push is
     * unconfigured. `fcm` is the same signal for Firebase.
     *
     * **`fcm` is advertised even when false**, so a client can tell "this
     * server does not do FCM" from "this server is too old to know what FCM
     * is". A missing key would make those two indistinguishable, and the
     * sensible reaction to each is the opposite one.
     *
     * **`fcmConfig` is absent rather than null when FCM is off**, which is the
     * opposite rule and deliberate. `fcm` is a question every client asks, so it
     * always has an answer; fcmConfig is a set of values that either exist or do
     * not, and a null-valued object invites a client to read `.projectId` off it
     * and get null rather than to check first. Absence cannot be dereferenced.
     *
     * What it carries is the exact input to Android's FirebaseOptions.Builder,
     * and it is published because the plMail app ships as ONE APK from the Play
     * Store while every install has its own Firebase project — so the app cannot
     * bake in a google-services.json and initialises from this instead. All four
     * values ship inside every Firebase APK and are public by nature; the
     * service-account key that can actually send is encrypted and stays here.
     *
     * @return array<string,mixed>
     */
    private function pushCapabilities(): array
    {
        $capabilities = [
            'vapidPublicKey' => $this->vapidPublicKey,
            'fcm'            => $this->fcmSettings->isActive(),
            // An FCM subscription may carry RFC 8291 `keys`, and payloads with
            // content in them are then sealed to it (FcmPayloadCipher). Said
            // here so an app can tell a server that will use its key from an
            // older one that refuses the property outright.
            'fcmEncryption'  => true,
        ];

        $client = $this->fcmSettings->clientConfig();

        if (null !== $client) {
            $capabilities['fcmConfig'] = [
                'projectId'     => $client->projectId,
                'applicationId' => $client->applicationId,
                'apiKey'        => $client->apiKey,
                'senderId'      => $client->senderId,
                // The package the four values above were registered against,
                // and the only one of the five the client cannot work out for
                // itself. Firebase binds a mobilesdk_app_id to one Android
                // package and rejects a registration from any other, so an
                // instance whose project registers a package no plMail build
                // uses fails inside Google with nothing on the wire to say so.
                // Published so the app can compare it with its own
                // applicationId and name both -- see PushUnavailable's
                // PACKAGE_MISMATCH. Public like the rest: it is readable by
                // anyone who unzips the APK it belongs to.
                'packageName'   => $client->packageName,
            ];
        }

        return $capabilities;
    }

    /**
     * What a client may ask for when it sends, and how far ahead.
     *
     * maxDelayedSend was 0 — "this server does not do delayed send" — and is
     * now the real ceiling EmailSubmission/set enforces, read off the same
     * constant so the advertised number and the refusal can never disagree.
     *
     * The extension is advertised the way RFC 8621 §7 has it: FUTURERELEASE
     * (RFC 4865) with the two parameters that carry the request. It is not a
     * relay capability plMail discovered — nothing here speaks ESMTP to
     * announce it — but the hold is genuinely honoured, by keeping the
     * messenger envelope until the release time, and this is the vocabulary
     * the spec gives a client for asking.
     *
     * @return array<string,mixed>
     */
    private function submissionCapabilities(): array
    {
        return [
            'maxDelayedSend' => SubmissionEnvelope::MAX_HOLD_SECONDS,
            'submissionExtensions' => ['FUTURERELEASE' => ['HOLDFOR', 'HOLDUNTIL']],
        ];
    }
}
