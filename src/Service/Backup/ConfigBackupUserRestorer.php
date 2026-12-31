<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Domain\Enum\Account\AccountService;
use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Crypto\AddressKeyOrigin;
use App\Domain\Enum\Crypto\AddressKeyStatus;
use App\Domain\Enum\Crypto\ContactKeyOrigin;
use App\Domain\Enum\Crypto\ContactKeyStatus;
use App\Domain\Enum\Crypto\KeyPublicationState;
use App\Domain\Enum\Crypto\KeyringRoot;
use App\Domain\Enum\Crypto\SmimeCertificateStatus;
use App\Domain\Enum\Crypto\PgpScheme;
use App\Domain\Enum\Crypto\RecipientPolicy;
use App\Domain\Enum\Crypto\UserKeyCopyKind;
use App\Domain\Enum\Crypto\UserKeyStatus;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Calendar\ShareWindow;
use App\Domain\Enum\Integration\Provider;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Calendar\BookingPage;
use App\Entity\Embeddable\MessageList;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\ContactCertificate;
use App\Entity\Crypto\ContactKey;
use App\Entity\Crypto\KeyPublication;
use App\Entity\Crypto\ReceivingKey;
use App\Entity\Crypto\SmimeCertificate;
use App\Entity\Crypto\UserKey;
use App\Entity\Crypto\UserKeyCopy;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarShareLink;
use App\Entity\Integration\Integration;
use App\Entity\Label\Label;
use App\Domain\Enum\User\ApiTokenScope;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\Mail\UnifiedInboxAccount;
use App\Domain\Enum\Mail\UnifiedInboxIcon;
use App\Entity\Rule\MailRule;
use App\Entity\User\ApiToken;
use App\Entity\User\User;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\AccountCreator;
use App\Service\Mail\DefaultBccProvider;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Putting a person, and everything they had configured, into an installation
 * that does not have them.
 *
 * ## The one policy, stated once
 *
 * **A user this install already has is never overwritten.** Matched by email,
 * found, skipped — the whole subtree with them, whole. That is the rule the
 * feature is designed around rather than a caution attached to it, and the
 * reasoning is that a backup is a photograph of a moment that has passed. An
 * admin restoring a three-month-old file onto a live install is not asking for
 * February's passwords back; they are usually recovering one thing and taking
 * everything else along by accident. Overwriting would reset today's password
 * to February's, revoke the app passwords made since, and put back a TOTP
 * secret whose owner re-enrolled in March — each one silently, each one locking
 * somebody out of their own mail, and none of it visible on any page
 * afterwards. Skipping is recoverable: the operator can look, see "kept as they
 * are", and go and do the one thing they actually wanted by hand.
 *
 * **Skipping is all-or-nothing, and that is the interesting half.** A merge
 * would be worse than either extreme. Adding "just the mail accounts the live
 * user does not have" from a file means adding a mailbox with a password from
 * February to an account whose owner has since changed it, and a filter that
 * moves mail into a label the file thinks exists. The subtree is internally
 * consistent — rules point at labels, calendars at integrations, share links at
 * calendars — and half of it grafted onto a live user's half is a shape neither
 * install ever had. So: the person exists, or the person is created with
 * everything; there is no third outcome.
 *
 * A **soft-deleted** user counts as existing. They hold the email address
 * against a unique index, so creating over them is impossible anyway — but the
 * real reason is that `deletedAt` is somebody's decision, and quietly restoring
 * a removed account is the one failure mode worse than not restoring one.
 *
 * ## Ids in the file are the source's, and never reach this database
 *
 * Everything inside a user points at everything else by the id it had on the
 * other host: a rule condition says `hasLabel: 41`, a calendar says
 * `integrationId: 7`. Those numbers name rows in a database that is not this
 * one, and writing one through would attach a rule to a stranger's label.
 *
 * So the restore is two passes, and the shape is worth stating because it is
 * the only thing here that is not obvious: **create the rows, keeping a map
 * from the source's id to the entity that replaced it; then wire everything up
 * through the map.** Nothing reads an id off the document except to look it up,
 * and a lookup that misses drops the reference rather than guessing — a filter
 * that quietly stops applying one label is a much smaller wrong than one that
 * applies somebody else's.
 *
 * ## Why this does not go through AccountCreator
 *
 * {@see \App\Service\Mail\AccountCreator} is the path a *new* mail account
 * takes, and everything it adds is an invention: AliasSeeder makes the first
 * alias, CalendarProvisioner makes the default calendar, resequence() decides a
 * sort order and which account is primary. A restore has the real ones in its
 * hand — the alias the user renamed, the calendar they coloured, the order they
 * dragged things into — so running the provisioning would either duplicate them
 * or overwrite them with defaults. It also ends in probe(), which opens a live
 * IMAP connection to decide whether the account works; twenty restored
 * mailboxes would be twenty connections to somebody else's servers from inside
 * an import transaction.
 *
 * The rule the brief asks for is honoured by its intent rather than its letter:
 * nothing here is a bare insert of a partial row. What the provisioning path
 * would have created, the document already carries.
 */
final readonly class ConfigBackupUserRestorer
{
    public function __construct(
        private UserRepository         $users,
        private EntityManagerInterface $entityManager,
        private AccountCreator         $accountCreator,
        private OrganisationSignInRepository $signIns,
    ) {
    }

    /**
     * The id of the user this install already has under that address, deleted
     * or not, without hydrating them.
     *
     * Deleted ones count, and finding them takes two columns rather than one.
     * This used to ask about `email` alone, on the stated grounds that a
     * tombstone still holds the address against the unique index. It stopped:
     * the admin delete action frees the address on purpose, rewriting it to
     * `deleted-<id>@invalid` so the same person can be added back — and from
     * then on this returned null for every removed user, the plan called them
     * Absent, and the restore recreated them live, with the password hash, TOTP
     * secret, recovery codes and mailbox credentials the removal had ended.
     * Listed on the review page as an ordinary creation, indistinguishable from
     * a genuinely new colleague.
     *
     * `emailAtDeletion` is the copy the rewrite would otherwise have destroyed,
     * so the question this asks is now the question the policy depends on: has
     * this install ever had somebody under that address. Rows tombstoned before
     * that column existed have nothing recorded and remain invisible here —
     * a finite set that only shrinks, and better than a guess.
     *
     * **An id and not an entity, and that is not a micro-optimisation.**
     * findOneBy() builds a User, and building a User decrypts its TOTP secret —
     * so on an install whose APP_ENCRYPTION_KEY was rotated without
     * re-encrypting, merely *asking whether somebody exists* throws a
     * ConversionException out of the hydrator, and the review page an operator
     * needs in order to understand that mess is the page that cannot render.
     * Asking the database for a number instead is the only form of the question
     * that always has an answer. {@see ConfigBackupUsers::liveVersionOf()} does
     * the hydrating, where a failure has somewhere sensible to go.
     */
    public function existingId(string $email): ?int
    {
        // Live first, tombstone second, and asked as two queries rather than
        // one OR with an ordering. An address can be held, released and taken
        // again, so both may match — and the live row must win, because
        // liveVersionOf() can read a real user from it and the review then says
        // "differs" instead of the "deleted or unreadable" a null forces it to.
        // Expressing that preference inside one query means ordering by
        // deletedAt and depending on where the engine puts NULLs, which in
        // PostgreSQL is last for ASC — the wrong end, and wrong quietly.
        return $this->users->findIdByEmail($email)
            ?? $this->users->findIdByEmailAtDeletion($email);
    }

    /**
     * Create one user and everything under them.
     *
     * No flush of its own beyond the two it needs to obtain ids — the caller
     * owns the transaction, and {@see ConfigBackupImporter} runs the whole
     * import inside one so that a document that fails halfway leaves no half a
     * person behind.
     *
     * @param array<string, mixed> $document
     */
    public function restore(string $email, array $document): User
    {
        $user = $this->createUser($email, $document);

        $this->entityManager->persist($user);

        $accounts     = $this->createAccounts($user, $this->rows($document, 'accounts'));
        $integrations = $this->createIntegrations($user, $this->rows($document, 'integrations'));
        $labels       = $this->createLabels($user, $this->rows($document, 'labels'), $accounts);
        $categories   = $this->createInboxCategories($user, $this->rows($document, 'inboxCategories'));

        $groups       = $this->createUnifiedInboxes($user, $this->rows($document, 'unifiedInboxes'), $accounts);
        $calendars    = $this->createCalendars($user, $this->rows($document, 'calendars'), $accounts, $integrations);

        $this->createAppPasswords($user, $this->rows($document, 'appPasswords'));
        $this->createKeyring($user, $this->map($document, 'keyring'));
        $this->createContactKeys($user, $this->rows($document, 'contactKeys'));
        $this->createContactCertificates($user, $this->rows($document, 'contactCertificates'));
        $this->createShareLinks($user, $this->rows($document, 'shareLinks'), $calendars);
        $this->createBookingPages($user, $this->rows($document, 'bookingPages'), $calendars);

        // Everything above holds entity references, which Doctrine resolves by
        // itself. The two below need the ids those rows are about to be given,
        // so they wait for the insert.
        $this->entityManager->flush();

        $this->retargetAccountCalendars($accounts, $calendars);
        $this->applyAliasOverrides($accounts, $this->rows($document, 'accounts'));
        $this->createRules($user, $this->rows($document, 'rules'), $accounts, $labels, $integrations, $categories);
        $this->retargetTabOrder($user, $categories);
        $this->retargetWorkspaces($user, $groups);
        $this->retargetTabIconInbox($user, $groups);
        $this->retargetSidebars($user, $accounts, $labels, $groups, $calendars);

        $this->entityManager->flush();

        return $user;
    }

    /**
     * A workspace names its account groups by id (#783), rows in the source
     * database. Each is rewritten to the group it became; one the file did
     * not carry is dropped, and a workspace left with none shows every
     * account, as it does when its groups are deleted. A backup written
     * before groups had ids in the file restores every workspace that way.
     *
     * @param array<int, UnifiedInbox> $groups keyed by the id in the file
     */
    private function retargetWorkspaces(User $user, array $groups): void
    {
        $document = $user->getSetting(User::SETTING_WORKSPACES);

        if (false === is_array($document) || false === is_array($document['workspaces'] ?? null)) {
            return;
        }

        foreach ($document['workspaces'] as $index => $workspace) {
            if (false === is_array($workspace) || false === is_array($workspace['groups'] ?? null)) {
                continue;
            }

            $ids = [];

            foreach ($workspace['groups'] as $id) {
                $group = is_int($id) ? ($groups[$id] ?? null) : null;

                if (null !== $group?->id) {
                    $ids[] = (int) $group->id;
                }
            }

            $document['workspaces'][$index]['groups'] = [] === $ids ? null : $ids;
        }

        $user->setSetting(User::SETTING_WORKSPACES, $document);
    }

    /**
     * The account group the tab icon counts (#662), by its id in the source
     * database: rewritten to the group it became, or dropped when the file
     * did not carry it, which counts every group, the default.
     *
     * @param array<int, UnifiedInbox> $groups keyed by the id in the file
     */
    private function retargetTabIconInbox(User $user, array $groups): void
    {
        $id = $user->tabIconCountInbox;

        if (null !== $id) {
            $group                   = $groups[$id] ?? null;
            $user->tabIconCountInbox = null === $group?->id ? null : (int) $group->id;
        }
    }

    /**
     * The user's own sidebars (#783) point at accounts, labels, account
     * groups and calendars by id. Each is rewritten to the row it became and
     * dropped when the file did not carry it; a task list never travels, so
     * its rows go. Headings, the clock, system rows and live blocks hold no id
     * and come over as they were.
     *
     * @param array<int, Account>      $accounts
     * @param array<int, Label>        $labels
     * @param array<int, UnifiedInbox> $groups
     * @param array<int, Calendar>     $calendars
     */
    private function retargetSidebars(User $user, array $accounts, array $labels, array $groups, array $calendars): void
    {
        $stored = $user->getSetting(User::SETTING_SIDEBARS);

        if (false === is_array($stored)) {
            return;
        }

        $maps = ['acc' => ['acc', $accounts], 'label' => ['label', $labels], 'inbox' => ['inbox', $groups], 'cal' => ['cal', $calendars]];

        foreach ($stored as $index => $sidebar) {
            if (false === is_array($sidebar) || false === is_array($sidebar['entries'] ?? null)) {
                continue;
            }

            $entries = [];

            foreach ($sidebar['entries'] as $entry) {
                $type = is_array($entry) ? ($entry['t'] ?? null) : null;

                if ('tasks' === $type) {
                    continue;
                }

                if (is_string($type) && isset($maps[$type])) {
                    [$key, $map] = $maps[$type];
                    $row         = is_int($entry[$key] ?? null) ? ($map[$entry[$key]] ?? null) : null;

                    if (null === $row?->id) {
                        continue;
                    }

                    $entry[$key] = (int) $row->id;
                }

                $entries[] = $entry;
            }

            $stored[$index]['entries'] = $entries;
        }

        $user->setSetting(User::SETTING_SIDEBARS, $stored);
    }

    /**
     * The tab order names the person's own tabs by their category ids, which
     * were rows in the source database. Each is rewritten to the row it became,
     * and dropped when the file did not carry that category — left as it was,
     * the number could name somebody else's tab on this installation, though
     * InboxTabs would only ever show the reader their own.
     *
     * @param array<int, InboxCategory> $categories keyed by the id in the file
     */
    private function retargetTabOrder(User $user, array $categories): void
    {
        $keys = [];

        foreach ($user->categorySorting->tabOrder as $key) {
            if (false === \App\Domain\DTO\Mail\InboxTab::looksCustom($key, $match)) {
                $keys[] = $key;

                continue;
            }

            $category = $categories[(int) $match[1]] ?? null;

            if (null !== $category?->id) {
                $keys[] = $category->tabKey();
            }
        }

        $user->categorySorting->arrange($keys);
    }

    // ── Private: the user row ─────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $document
     */
    private function createUser(string $email, array $document): User
    {
        $user = new User();

        $user->email     = $email;
        $user->nameFirst = $this->text($document, 'nameFirst');
        $user->nameLast  = $this->text($document, 'nameLast');
        $user->jobTitle  = $this->text($document, 'jobTitle');
        $user->phone     = $this->text($document, 'phone');
        // The hash exactly as it was stored. Portable by construction — it
        // names its own algorithm and cost — and the only thing that lets a
        // restored user sign in with the password they already know. The
        // plaintext was never anywhere to carry.
        $user->password = $this->text($document, 'password');

        // Absent from documents written before passwords were stretched in the
        // browser, and those hashes are all of the password itself — which is
        // exactly what leaving the salt null says.
        $kdf        = $this->map($document, 'passwordKdf');
        $salt       = $this->text($kdf, 'salt');
        $iterations = $this->number($kdf, 'iterations');

        if (null !== $salt && null !== $iterations && null !== $user->password) {
            $user->useClientDerivedPassword($user->password, $salt, $iterations);
        }

        $user->passwordChangeRequired = true === ($document['passwordChangeRequired'] ?? false);

        // Absent from documents written before the passphrase existed, whose
        // keyrings all hang off the password — the default this leaves.
        $root = $this->map($document, 'keyringRoot');

        $user->restoreKeyringRoot(
            KeyringRoot::tryFrom((string) $this->text($root, 'root')) ?? KeyringRoot::Password,
            $this->text($root, 'salt'),
            $this->number($root, 'iterations'),
        );
        $user->locale   = $this->text($document, 'locale');
        // The set hook drops an identifier this build does not recognise, which
        // is the right answer for a backup from a host with a newer tzdata.
        $user->timezone = $this->text($document, 'timezone');
        $user->roles    = $this->roles($document);

        $user->appearance->applyArray($this->map($document, 'appearance'));
        // An empty map leaves the defaults, which is the right answer for a
        // document written before these existed: the defaults are what the
        // application already did.
        $user->aiPreferences->applyArray($this->map($document, 'aiPreferences'));
        // The same again, and here the empty map is every backup written
        // before this key was carried — which is all of them up to v0.3.2.
        // Those restore onto rules, the provider's categories and a tabbed
        // inbox: what such a restore has always produced, so an old file does
        // not start behaving differently.
        $user->categorySorting->applyArray($this->map($document, 'categorySorting'));
        // A document from before #608 has no `messageList`, and five of its
        // settings in `appearance` under their old names; they are read from
        // there first, so such a restore keeps the list it had. A document
        // that has both is one written since, whose `appearance` no longer
        // carries them, so the order only matters for the old kind.
        $user->messageList->applyArray([
            ...MessageList::fromLegacyAppearance($this->map($document, 'appearance')),
            ...$this->map($document, 'messageList'),
        ]);

        foreach ($this->map($document, 'settings') as $key => $value) {
            $user->setSetting($key, $value);
        }

        $twoFactor = $this->map($document, 'twoFactor');

        $user->restoreTwoFactor(
            $this->text($twoFactor, 'secret'),
            $this->moment($twoFactor, 'confirmedAt'),
        );

        $user->backupCodes = array_values(array_filter(
            is_array($twoFactor['recoveryCodes'] ?? null) ? $twoFactor['recoveryCodes'] : [],
            'is_string',
        ));

        if (null !== $createdAt = $this->moment($document, 'createdAt')) {
            $user->restoreCreatedAt($createdAt);
        }

        // A suspended account comes back suspended. Absent from a document
        // written before the column existed, and moment() answers null for
        // that — which is also what every account that was not suspended
        // carries, so the two cases need no telling apart.
        $user->deactivatedAt = $this->moment($document, 'deactivatedAt');

        // A holder of an organisation mailbox (#1092) stays one; absent from
        // older documents, which held none.
        $user->mailboxHolder = true === ($document['mailboxHolder'] ?? false);

        return $user;
    }

    /**
     * The explicit roles, filtered to the ones this build grants.
     *
     * A role string from a file is an authorisation decision arriving from
     * outside, and the file is only as trustworthy as the password that opened
     * it. Filtering to the known set means a hand-edited document cannot invent
     * `ROLE_SUPER_ADMIN` and have the security layer take it seriously — and
     * costs nothing, because plMail has exactly one role worth storing.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function roles(array $document): array
    {
        $roles = is_array($document['roles'] ?? null) ? $document['roles'] : [];

        return array_values(array_filter(
            array_filter($roles, 'is_string'),
            static fn (string $role): bool => User::ROLE_ADMIN === $role,
        ));
    }

    // ── Private: the subtree ──────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, Account>
     */
    private function createAccounts(User $user, array $rows): array
    {
        $created = [];

        foreach ($rows as $row) {
            $account = new Account();

            $account->usr               = $user;
            $account->name              = $this->text($row, 'name');
            $account->email             = $this->text($row, 'email');
            $account->sortOrder         = $this->number($row, 'sortOrder') ?? 0;
            $account->isPrimary         = true === ($row['isPrimary'] ?? false);
            // Falls back to sortOrder, which is exactly what the colour used to
            // be derived from — so a file written before colorIndex existed
            // restores the colours that backup's accounts were actually wearing.
            $account->colorIndex        = $this->number($row, 'colorIndex')
                ?? $account->sortOrder;
            // Held to the same shape AccountController::colour() accepts, since
            // templates print it as a CSS colour: a hand-edited file must not
            // be a way to put anything else there.
            $customColor                = $this->text($row, 'customColor');
            $account->customColor       = null !== $customColor && 1 === preg_match(Account::CUSTOM_COLOR_PATTERN, $customColor)
                ? strtolower($customColor)
                : null;
            $account->imapHost          = $this->text($row, 'imapHost');
            $account->imapPort          = $this->number($row, 'imapPort');
            $account->imapEncryption    = $this->text($row, 'imapEncryption');
            $account->smtpHost          = $this->text($row, 'smtpHost');
            $account->smtpPort          = $this->number($row, 'smtpPort');
            $account->smtpEncryption    = $this->text($row, 'smtpEncryption');
            $account->username          = $this->text($row, 'username');
            $account->password          = $this->text($row, 'password');
            // Absent from a backup made before the field existed, which reads
            // as null: one password for both, as that account had.
            $account->smtpPassword      = $this->text($row, 'smtpPassword');
            // The same for the sending username (#660): absent is null, the
            // account's own username.
            $account->smtpUsername      = $this->text($row, 'smtpUsername');
            $account->authType          = $this->text($row, 'authType');
            $account->oauthProvider     = $this->text($row, 'oauthProvider');
            $account->oauthAccessToken  = $this->text($row, 'oauthAccessToken');
            $account->oauthRefreshToken = $this->text($row, 'oauthRefreshToken');
            $account->oauthTokenExpiry  = $this->moment($row, 'oauthTokenExpiry');
            // The organisation sign-in its tokens come from (#1083), restored
            // with the database section before the users.
            $signInName                  = $this->text($row, 'organisationSignIn');
            $account->organisationSignIn = null === $signInName ? null : $this->signIns->findOneByName($signInName);
            $account->oauthGrantedScopes = $this->text($row, 'oauthGrantedScopes');
            // A file made before #575 has only `isActive`, which paused mail
            // and contacts together and never touched the calendars — read as
            // exactly that, so a restore lands where the old install was.
            $legacyActive               = true === ($row['isActive'] ?? false);
            $account->mailEnabled       = true === ($row['mailEnabled'] ?? $legacyActive);
            $account->calendarEnabled   = true === ($row['calendarEnabled'] ?? true);
            $account->contactsEnabled   = true === ($row['contactsEnabled'] ?? $legacyActive);
            // Off when the backup predates it, as the migration leaves every account.
            $account->tasksEnabled      = true === ($row['tasksEnabled'] ?? false);
            // A file made before #628 has no send switch: read as the
            // migration filled it — on where mail was, unless the account
            // had no server to send through.
            $account->sendEnabled       = true === ($row['sendEnabled']
                ?? (true === $account->mailEnabled && false === $account->lacksServerFor(AccountService::Send)));
            $account->pushEnabled       = true === ($row['pushEnabled'] ?? false);
            // Neither before #988.
            $account->managed           = true === ($row['managed'] ?? false);
            $account->hidden            = true === ($row['hidden'] ?? false);
            // Nothing before #1035.
            $account->wkdPublished      = array_values(array_filter(
                is_array($row['wkdPublished'] ?? null) ? $row['wkdPublished'] : [],
                static fn (mixed $email): bool => is_string($email) && false !== filter_var($email, FILTER_VALIDATE_EMAIL),
            ));

            foreach ($this->map($row, 'settings') as $key => $value) {
                // calendar.target_id is a calendar id from the other database
                // and is rewritten once the calendars exist — see
                // retargetAccountCalendars(). Written through here first so the
                // key's presence survives even if the calendar it names did
                // not make it into the file.
                $account->setSetting($key, $value);
            }

            $this->entityManager->persist($account);
            $this->createAliases($account, $this->rows($row, 'aliases'));

            $created[$this->number($row, 'id') ?? 0] = $account;
        }

        // A second pass, because the Gmail account may come after the one it
        // collects for. A backup from before #842 has none, and the accounts
        // come back unlinked: its one switch per Gmail account does not say
        // whose mail that account collects.
        foreach ($rows as $row) {
            $account = $created[$this->number($row, 'id') ?? 0] ?? null;
            $carrier = $created[$this->number($row, 'gmailCollectedBy') ?? 0] ?? null;

            if (null !== $account && null !== $carrier && $account !== $carrier && true === $carrier->isGmail()) {
                $account->gmailCollectedBy = $carrier;
            }
        }

        // A backup written before isPrimary was authoritative can carry none at
        // all, or — from an install that had drifted — two. Either way the user
        // must come out of a restore with exactly one sending account, and the
        // one the old position-0 rule would have chosen.
        $ordered = $created;
        usort($ordered, static fn (Account $a, Account $b): int => $a->sortOrder <=> $b->sortOrder);

        $this->accountCreator->ensurePrimary($ordered);

        return $created;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function createAliases(Account $account, array $rows): void
    {
        foreach ($rows as $row) {
            $address = $this->text($row, 'address');

            if (null === $address) {
                continue;
            }

            $alias = new EmailAlias(
                $account,
                $address,
                EmailAliasSource::tryFrom((string) $this->text($row, 'source')) ?? EmailAliasSource::Manual,
                EmailAliasStatus::tryFrom((string) $this->text($row, 'status')) ?? EmailAliasStatus::Active,
                $this->text($row, 'displayName'),
            );

            // The address's other names (#764), through the same method the
            // settings page adds them with, so a file is held to the same
            // rules — trimmed, no duplicates, no more than the limit.
            $otherNames = $row['otherNames'] ?? [];

            foreach (true === is_array($otherNames) ? $otherNames : [] as $name) {
                if (true === is_string($name)) {
                    $alias->addOtherName($name);
                }
            }

            $account->aliases->add($alias);

            $this->entityManager->persist($alias);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, Integration>
     */
    private function createIntegrations(User $user, array $rows): array
    {
        $created = [];

        foreach ($rows as $row) {
            // A provider this build has never heard of is skipped, exactly as
            // ConfigBackupDatabase skips an unknown provider registration: a
            // backup from a newer plMail restores the parts this one
            // understands instead of failing whole.
            $provider = Provider::tryFrom((string) $this->text($row, 'provider'));

            if (null === $provider) {
                continue;
            }

            $integration = new Integration($user, $provider, (string) ($this->text($row, 'name') ?? ''));

            $integration->baseUrl           = $this->text($row, 'baseUrl');
            $integration->username          = $this->text($row, 'username');
            // The set hook recomputes secretHint from this, so the list page
            // shows the same few characters it showed on the other install.
            $integration->secret            = $this->text($row, 'secret');
            $integration->oauthAccessToken  = $this->text($row, 'oauthAccessToken');
            $integration->oauthRefreshToken = $this->text($row, 'oauthRefreshToken');
            $integration->oauthTokenExpiry  = $this->moment($row, 'oauthTokenExpiry');
            $integration->oauthGrantedScopes = $this->text($row, 'oauthGrantedScopes');
            $integration->isActive          = true === ($row['isActive'] ?? true);
            $integration->settings          = $this->map($row, 'settings');

            $this->entityManager->persist($integration);

            $created[$this->number($row, 'id') ?? 0] = $integration;
        }

        return $created;
    }

    /**
     * Labels, created flat and then given their parents.
     *
     * Two passes over one list because the document's order is the source
     * table's and a child can precede its parent in it. Wiring afterwards makes
     * the order irrelevant, which is cheaper than sorting a tree that might
     * contain a cycle a corrupt file invented.
     *
     * A row with an accountId is a shared mailbox's own label (#1014) and goes
     * back to that mailbox, which owns its labels again; one whose mailbox did
     * not come back is left out, as it would be nobody's.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, Account>        $accounts restored accounts by their id in the document
     *
     * @return array<int, Label>
     */
    private function createLabels(User $user, array $rows, array $accounts): array
    {
        $created = [];

        foreach ($rows as $row) {
            $accountId = $this->number($row, 'accountId');
            $mailbox   = null === $accountId ? null : ($accounts[$accountId] ?? null);

            if (null !== $accountId && null === $mailbox) {
                continue;
            }

            $label = new Label();

            if (null !== $mailbox) {
                $label->owner        = $mailbox;
                $mailbox->ownsLabels = true;
            } else {
                $label->usr = $user;
            }

            $label->name      = $this->text($row, 'name');
            $label->role      = LabelRole::tryFrom((string) $this->text($row, 'role'));
            $label->color     = $this->text($row, 'color');
            $label->isVisible = true === ($row['isVisible'] ?? true);
            $label->sortOrder = $this->number($row, 'sortOrder');

            $this->entityManager->persist($label);

            $created[$this->number($row, 'id') ?? 0] = $label;
        }

        foreach ($rows as $row) {
            $label  = $created[$this->number($row, 'id') ?? 0] ?? null;
            $parent = $created[$this->number($row, 'parentId') ?? 0] ?? null;

            // Never itself: a document claiming a label is its own parent would
            // otherwise produce a row whose fullName getter recurses forever.
            if (null !== $label && null !== $parent && $label !== $parent) {
                $label->parent = $parent;
            }
        }

        return $created;
    }

    /**
     * @param list<array<string, mixed>>  $rows
     * @param array<int, Account>         $accounts
     * @param array<int, Integration>     $integrations
     *
     * @return array<int, Calendar>
     */
    private function createCalendars(User $user, array $rows, array $accounts, array $integrations): array
    {
        $created = [];

        foreach ($rows as $row) {
            $calendar = new Calendar();

            $calendar->usr = $user;
            // A calendar mirroring a mailbox, or subscribed through an
            // integration: both are looked up in the maps, and a reference the
            // file names but does not carry becomes null — a local calendar
            // rather than one pointing at nothing.
            $calendar->account     = $accounts[$this->number($row, 'accountId') ?? 0] ?? null;
            $calendar->integration = $integrations[$this->number($row, 'integrationId') ?? 0] ?? null;
            $calendar->name        = (string) ($this->text($row, 'name') ?? '');
            $calendar->color       = (string) ($this->text($row, 'color') ?? Calendar::DEFAULT_COLOR);
            $calendar->timeZone    = $this->text($row, 'timeZone');
            $calendar->role        = CalendarRole::tryFrom((string) $this->text($row, 'role')) ?? CalendarRole::Custom;
            $calendar->isVisible   = true === ($row['isVisible'] ?? true);
            $calendar->isDefault   = true === ($row['isDefault'] ?? false);
            $calendar->isReadOnly  = true === ($row['isReadOnly'] ?? false);
            $calendar->sortOrder   = $this->number($row, 'sortOrder') ?? 0;
            $calendar->remoteId    = $this->text($row, 'remoteId');
            $calendar->settings    = $this->map($row, 'settings');

            $this->entityManager->persist($calendar);

            $created[$this->number($row, 'id') ?? 0] = $calendar;
        }

        return $created;
    }

    /**
     * The keyring, blob for blob. Absent from every document written before it
     * existed, which restores as an account without one — what it was.
     *
     * A row the restorer cannot place (an unknown status, an address key whose
     * user key is not in the file) is left out rather than guessed at: an
     * address key under the wrong user key opens with nothing.
     *
     * @param array<string, mixed> $keyring
     */
    private function createKeyring(User $user, array $keyring): void
    {
        $userKeys = [];

        foreach ($this->rows($keyring, 'userKeys') as $row) {
            $wrapped = $this->text($row, 'wrapped');
            $status  = UserKeyStatus::tryFrom((string) $this->text($row, 'status'));

            if (null === $wrapped || null === $status) {
                continue;
            }

            $userKey = UserKey::restore($user, $wrapped, $status, $this->moment($row, 'lockedAt'));

            if (null !== $createdAt = $this->moment($row, 'createdAt')) {
                $userKey->restoreCreatedAt($createdAt);
            }

            $this->entityManager->persist($userKey);
            $userKeys[$this->number($row, 'id') ?? 0] = $userKey;

            foreach ($this->rows($row, 'copies') as $copyRow) {
                $kind        = UserKeyCopyKind::tryFrom((string) $this->text($copyRow, 'kind'));
                $copyWrapped = $this->text($copyRow, 'wrapped');

                if (null === $kind || null === $copyWrapped) {
                    continue;
                }

                $copy             = new UserKeyCopy($userKey, $kind, $copyWrapped, $this->text($copyRow, 'label'));
                $copy->lastUsedAt = $this->moment($copyRow, 'lastUsedAt');

                if (null !== $copyCreatedAt = $this->moment($copyRow, 'createdAt')) {
                    $copy->restoreCreatedAt($copyCreatedAt);
                }

                $this->entityManager->persist($copy);
            }
        }

        foreach ($this->rows($keyring, 'addressKeys') as $row) {
            $userKey     = $userKeys[$this->number($row, 'userKeyId') ?? 0] ?? null;
            $origin      = AddressKeyOrigin::tryFrom((string) $this->text($row, 'origin'));
            $status      = AddressKeyStatus::tryFrom((string) $this->text($row, 'status'));
            $fingerprint = $this->text($row, 'fingerprint');
            $publicKey   = $this->text($row, 'publicKey');
            $privateKey  = $this->text($row, 'privateKey');
            $token       = $this->text($row, 'token');

            if (null === $userKey || null === $origin || null === $status || null === $fingerprint
                || null === $publicKey || null === $privateKey || null === $token) {
                continue;
            }

            $key = new AddressKey(
                $user,
                $userKey,
                $fingerprint,
                $publicKey,
                $privateKey,
                $token,
                $origin,
                $this->moment($row, 'expiresAt'),
                $this->text($row, 'revocationCertificate'),
            );
            $key->restoreStatus($status);
            $key->firstUsedAt = $this->moment($row, 'firstUsedAt');

            if (null !== $createdAt = $this->moment($row, 'createdAt')) {
                $key->restoreCreatedAt($createdAt);
            }

            foreach ($this->rows($row, 'addresses') as $binding) {
                $email = $this->text($binding, 'email');

                if (null !== $email) {
                    $key->bind($email, true === ($binding['primary'] ?? false));
                }
            }

            if (null !== $revoked = $this->text($row, 'revokedPublicKey')) {
                $key->keepRevocation($revoked);
            }

            $this->entityManager->persist($key);

            // Where the key is published (phase 6g). Absent from documents
            // written before it.
            foreach ($this->rows($row, 'publications') as $publication) {
                $host      = $this->text($publication, 'host');
                $email     = $this->text($publication, 'email');
                $state     = KeyPublicationState::tryFrom((string) $this->text($publication, 'state'));
                $checkedAt = $this->moment($publication, 'checkedAt');

                if (null !== $host && null !== $email && null !== $state && null !== $checkedAt) {
                    $this->entityManager->persist(new KeyPublication($key, $host, $email, $state, $checkedAt));
                }
            }
        }

        // The S/MIME certificates, whose private keys are wrapped under the
        // user keys above. Absent from documents written before phase 6c.
        foreach ($this->rows($keyring, 'smimeCertificates') as $row) {
            $userKey     = $userKeys[$this->number($row, 'userKeyId') ?? 0] ?? null;
            $status      = SmimeCertificateStatus::tryFrom((string) $this->text($row, 'status'));
            $fingerprint = $this->text($row, 'fingerprint');
            $pem         = $this->text($row, 'certificate');
            $privateKey  = $this->text($row, 'privateKey');
            $notBefore   = $this->moment($row, 'notBefore');
            $notAfter    = $this->moment($row, 'notAfter');
            $addresses   = array_values(array_filter((array) ($row['addresses'] ?? []), 'is_string'));

            if (null === $userKey || null === $status || null === $fingerprint || null === $pem
                || null === $privateKey || null === $notBefore || null === $notAfter || [] === $addresses) {
                continue;
            }

            $certificate = new SmimeCertificate(
                $user,
                $userKey,
                $fingerprint,
                $pem,
                $this->text($row, 'chain') ?? '',
                $privateKey,
                $addresses,
                $this->text($row, 'subject') ?? '',
                $this->text($row, 'issuer') ?? '',
                $notBefore,
                $notAfter,
            );
            $certificate->restoreStatus($status);

            if (null !== $createdAt = $this->moment($row, 'createdAt')) {
                $certificate->restoreCreatedAt($createdAt);
            }

            $this->entityManager->persist($certificate);
        }

        // Receiving keys (#1032), locked under the user keys above. Absent
        // from documents written before them.
        foreach ($this->rows($keyring, 'receivingKeys') as $row) {
            $userKey     = $userKeys[$this->number($row, 'userKeyId') ?? 0] ?? null;
            $fingerprint = $this->text($row, 'fingerprint');
            $publicKey   = $this->text($row, 'publicKey');
            $privateKey  = $this->text($row, 'privateKey');
            $token       = $this->text($row, 'token');

            if (null === $userKey || null === $fingerprint || null === $publicKey || null === $privateKey || null === $token) {
                continue;
            }

            $receiving = new ReceivingKey($userKey, $fingerprint, $publicKey, $privateKey, $token);

            if (null !== $createdAt = $this->moment($row, 'createdAt')) {
                $receiving->restoreCreatedAt($createdAt);
            }

            $this->entityManager->persist($receiving);
        }
    }

    /**
     * Contacts' S/MIME certificates. Absent from documents written before
     * they existed, which restores as a person with none. A second Current
     * row for one address comes back Changed, as createContactKeys() has it.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function createContactCertificates(User $user, array $rows): void
    {
        $current = [];
        $seen    = [];

        foreach ($rows as $row) {
            $email       = $this->text($row, 'email');
            $fingerprint = $this->text($row, 'fingerprint');
            $pem         = $this->text($row, 'certificate');
            $status      = ContactKeyStatus::tryFrom((string) $this->text($row, 'status'));
            $notBefore   = $this->moment($row, 'notBefore');
            $notAfter    = $this->moment($row, 'notAfter');
            $firstSeenAt = $this->moment($row, 'firstSeenAt') ?? new DateTimeImmutable();

            if (null === $email || null === $fingerprint || null === $pem || null === $status || null === $notBefore || null === $notAfter) {
                continue;
            }

            $email = strtolower($email);
            $key   = $email . ' ' . strtolower($fingerprint);

            if (true === isset($seen[$key])) {
                continue;
            }

            if (ContactKeyStatus::Current === $status && true === isset($current[$email])) {
                $status = ContactKeyStatus::Changed;
            }

            $certificate = new ContactCertificate(
                $user,
                $email,
                $fingerprint,
                $pem,
                true === ($row['verified'] ?? false),
                $status,
                $this->text($row, 'subject') ?? '',
                $this->text($row, 'issuer') ?? '',
                $notBefore,
                $notAfter,
                $firstSeenAt,
            );
            $certificate->restoreSeen($firstSeenAt, $this->moment($row, 'lastSeenAt') ?? $firstSeenAt);

            $seen[$key] = true;

            if (ContactKeyStatus::Current === $status) {
                $current[$email] = true;
            }

            $this->entityManager->persist($certificate);
        }
    }

    /**
     * Contacts' keys. Absent from documents written before they existed,
     * which restores as a person with none — what they had.
     *
     * A second Current row for one address is restored as Changed rather
     * than dropped or allowed to break the unique index: a hand-edited file
     * can say anything, and "the person decides" is the safe reading.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function createContactKeys(User $user, array $rows): void
    {
        $current = [];
        $seen    = [];

        foreach ($rows as $row) {
            $email       = $this->text($row, 'email');
            $fingerprint = $this->text($row, 'fingerprint');
            $publicKey   = $this->text($row, 'publicKey');
            $origin      = ContactKeyOrigin::tryFrom((string) $this->text($row, 'origin'));
            $status      = ContactKeyStatus::tryFrom((string) $this->text($row, 'status'));
            $firstSeenAt = $this->moment($row, 'firstSeenAt') ?? new DateTimeImmutable();

            if (null === $email || null === $fingerprint || null === $publicKey || null === $origin || null === $status) {
                continue;
            }

            $email = strtolower($email);

            if (true === isset($seen[$email . ' ' . strtolower($fingerprint)])) {
                continue;
            }

            if (ContactKeyStatus::Current === $status && true === isset($current[$email])) {
                $status = ContactKeyStatus::Changed;
            }

            $key = new ContactKey($user, $email, $fingerprint, $publicKey, $origin, $status, $this->moment($row, 'expiresAt'), $firstSeenAt, $this->text($row, 'originHost'));
            $key->restoreState(true === ($row['pinned'] ?? false), $firstSeenAt, $this->moment($row, 'lastSeenAt') ?? $firstSeenAt);
            $key->encrypt = RecipientPolicy::tryFrom((string) $this->text($row, 'encrypt')) ?? RecipientPolicy::Auto;
            $key->sign    = RecipientPolicy::tryFrom((string) $this->text($row, 'sign')) ?? RecipientPolicy::Auto;
            $key->scheme  = PgpScheme::tryFrom((string) $this->text($row, 'scheme')) ?? PgpScheme::Mime;

            $seen[$email . ' ' . strtolower($fingerprint)] = true;

            if (ContactKeyStatus::Current === $status) {
                $current[$email] = true;
            }

            $this->entityManager->persist($key);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function createAppPasswords(User $user, array $rows): void
    {
        foreach ($rows as $row) {
            $tokenHash = $this->text($row, 'tokenHash');

            // No digest, no credential. A row without one could only be
            // restored by minting a new secret nobody has, which would show the
            // operator an app password that cannot work — see ApiToken::restore().
            if (null === $tokenHash) {
                continue;
            }

            $this->entityManager->persist(ApiToken::restore(
                $user,
                (string) ($this->text($row, 'name') ?? ''),
                $tokenHash,
                (string) ($this->text($row, 'hint') ?? ''),
                $this->moment($row, 'lastUsedAt'),
                $this->moment($row, 'revokedAt'),
                $this->moment($row, 'createdAt'),
                $this->scopes($row),
            ));
        }
    }

    /**
     * The scopes an app password was exported with, or null when the file
     * predates them.
     *
     * Null is not "none" here — ApiToken::restore() reads it as all of them,
     * because a version-1 or version-2 document describes tokens created when
     * scopes did not exist and every one of them had full access. Passing an
     * empty list instead would silently downgrade every restored client.
     *
     * @param array<string, mixed> $row
     *
     * @return list<ApiTokenScope>|null
     */
    private function scopes(array $row): ?array
    {
        if (false === array_key_exists('scopes', $row)) {
            return null;
        }

        return ApiTokenScope::fromStored($row['scopes']);
    }

    /**
     * The inbox tabs the person made, keyed by the id they had in the file.
     *
     * Keyed so createRules() can rewrite a "File in category" action to the new
     * row. A file written before categories existed has no such section, and
     * `rows()` reads a missing section as none.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, InboxCategory>
     */
    private function createInboxCategories(User $user, array $rows): array
    {
        $created = [];

        foreach ($rows as $row) {
            // A hand-edited file is not trusted: the column is forty characters
            // wide and a name that long would abort this person's whole restore
            // on a varchar error. Trimmed and cut to length, and a row with no
            // name left is skipped — the filters that named it lose that action,
            // as for any category the file does not carry.
            $name = mb_substr(trim((string) ($this->text($row, 'name') ?? '')), 0, InboxCategory::NAME_MAX_LENGTH);

            if ('' === $name) {
                continue;
            }

            $category           = new InboxCategory();
            $category->usr      = $user;
            $category->name     = $name;

            // A BUILT-IN ROW KEEPS ITS KEY, and with it its description — the
            // reader's own wording, which is what the assistant chooses by. It
            // is also what stops the row from being a second Promotions tab:
            // the strip draws those from the enum, and a row without a key is a
            // tab of the reader's own with the same name.
            $providerKey = $this->text($row, 'providerKey');

            if (null !== $providerKey && null !== MessageCategory::tryFrom($providerKey)) {
                $category->providerKey = $providerKey;
                $category->isPrimary   = 'primary' === $providerKey;

                $description = $this->text($row, 'description');

                $category->description = null === $description
                    ? null
                    : mb_substr($description, 0, InboxCategory::DESCRIPTION_MAX_LENGTH);
            } else {
                // A FILE WRITTEN BEFORE TABS WERE ROWS carries the six seeded
                // rows with only a name: restored as they stand they would all
                // come back as tabs of the reader's own — a second "Primary",
                // six `c<id>` keys instead of the built-in words, and no tab
                // for the provider labels to land in. The NAME is the same
                // evidence the migration used, so it adopts them here too.
                $this->adoptByDefaultName($category);
            }

            $this->entityManager->persist($category);

            $sourceId = $this->number($row, 'id');

            if (null !== $sourceId) {
                $created[$sourceId] = $category;
            }
        }

        return $created;
    }

    /**
     * Give a restored row the provider key of the built-in it is named after.
     *
     * Only when this file carried no key at all for it, and only for a name
     * that is a built-in's shipped name — the reader's own "Shipping" stays
     * theirs. The name is matched case-insensitively, as the migration does.
     */
    private function adoptByDefaultName(InboxCategory $category): void
    {
        foreach (\App\Domain\Enum\Mail\DefaultTab::cases() as $tab) {
            if (mb_strtolower($tab->shippedName()) !== mb_strtolower($category->name)) {
                continue;
            }

            $category->providerKey = $tab->value;
            $category->isPrimary   = $tab->isPrimary();
            $category->description ??= $tab->shippedDescription();

            return;
        }
    }

    /**
     * The unified inboxes (#265), in the order the file lists them, each with
     * the accounts it was assigned — named by their ids in the file and
     * rewritten to the accounts created above. An id the file has no account
     * for is dropped. An account may be in several (#783: account groups), but
     * in each once.
     *
     * A hand-edited file is not trusted: a name is trimmed and cut to the
     * column, an empty one is plMail's own word, an icon outside the set is the
     * inbox tray, and a second Other is restored as an inbox of the person's
     * own rather than tripping the one-Other index and aborting the restore.
     * A file without the section — every backup written before #265 — restores
     * none, and the person gets the starting rows on their first page.
     *
     * Returned by the id in the file, for the workspaces and sidebars that
     * name them (#783); a file written before it carried those ids gives none.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, Account>        $accounts keyed by the id in the file
     *
     * @return array<int, UnifiedInbox> keyed by the id in the file
     */
    private function createUnifiedInboxes(User $user, array $rows, array $accounts): array
    {
        $position = 0;
        $hasOther = false;
        $created  = [];

        foreach ($rows as $row) {
            $name    = mb_substr(trim((string) ($this->text($row, 'name') ?? '')), 0, UnifiedInbox::NAME_MAX_LENGTH);
            $isOther = true === ($row['isOther'] ?? false) && false === $hasOther;

            $inbox = new UnifiedInbox(
                $user,
                '' === $name ? null : $name,
                UnifiedInboxIcon::of((string) ($this->text($row, 'icon') ?? ''))->value,
                $position++,
                $isOther,
            );

            $hasOther = $hasOther || $isOther;

            $this->entityManager->persist($inbox);

            $sourceId = $this->number($row, 'id');

            if (null !== $sourceId) {
                $created[$sourceId] = $inbox;
            }

            $ids    = $row['accountIds'] ?? [];
            $placed = [];

            foreach (is_array($ids) ? $ids : [] as $id) {
                $account = is_int($id) ? ($accounts[$id] ?? null) : null;

                if (null === $account || true === isset($placed[$id])) {
                    continue;
                }

                $placed[$id] = true;

                $this->entityManager->persist(new UnifiedInboxAccount($inbox, $account));
            }
        }

        return $created;
    }

    /**
     * Filters, with every id in them rewritten.
     *
     * The three places an id hides are the account the rule is scoped to, the
     * `hasLabel`/`notLabel` conditions in the tree, and the `labelId` /
     * `integrationId` keys on the actions. They are enumerated here rather than
     * discovered, because a filter is compiled to SQL and a rewriting pass that
     * guessed which numbers were ids would eventually rewrite a message size.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, Account>        $accounts
     * @param array<int, Label>          $labels
     * @param array<int, Integration>    $integrations
     * @param array<int, InboxCategory>  $categories
     */
    private function createRules(User $user, array $rows, array $accounts, array $labels, array $integrations, array $categories): void
    {
        foreach ($rows as $row) {
            $rule    = new MailRule();
            $account = $accounts[$this->number($row, 'accountId') ?? 0] ?? null;

            // A shared mailbox's own rule (#1016) comes back as the mailbox's,
            // or not at all: without it, it would turn into one for every account.
            if (true === ($row['mailbox'] ?? false)) {
                if (null === $account) {
                    continue;
                }

                $account->ownsLabels = true;
            }

            $rule->usr            = true === ($row['mailbox'] ?? false) ? null : $user;
            $rule->name           = $this->text($row, 'name');
            $rule->account        = $account;
            $rule->conditions     = $this->remapConditions($this->map($row, 'conditions'), $labels);
            $rule->actions        = $this->remapActions($this->rows($row, 'actions'), $labels, $integrations, $categories);
            $rule->isEnabled      = true === ($row['isEnabled'] ?? true);
            $rule->sortOrder      = $this->number($row, 'sortOrder') ?? 0;
            $rule->stopProcessing = true === ($row['stopProcessing'] ?? false);

            $this->entityManager->persist($rule);
        }
    }

    /**
     * Walk the condition tree and rewrite the two conditions that hold a label
     * id.
     *
     * Recursive because the tree is: an operator node carries a `conditions`
     * list of further nodes. A condition naming a label the file did not carry
     * is dropped, which is the same choice made everywhere else here — a filter
     * that tests one thing fewer still does something sensible, and one testing
     * a stranger's label does not.
     *
     * @param array<string, mixed> $node
     * @param array<int, Label>    $labels
     *
     * @return array<string, mixed>
     */
    private function remapConditions(array $node, array $labels): array
    {
        $remapped = [];

        foreach ($node as $key => $value) {
            if ('conditions' === $key && is_array($value)) {
                $children = [];

                foreach ($value as $child) {
                    if (false === is_array($child)) {
                        continue;
                    }

                    $mapped = $this->remapConditions($child, $labels);

                    if ([] !== $mapped) {
                        $children[] = $mapped;
                    }
                }

                $remapped[$key] = $children;

                continue;
            }

            if ('hasLabel' === $key || 'notLabel' === $key) {
                $label = is_int($value) ? ($labels[$value] ?? null) : null;

                if (null === $label || null === $label->id) {
                    // The whole node goes, not just the key: a condition object
                    // with its subject removed would compile to SQL that
                    // matches everything.
                    return [];
                }

                $remapped[$key] = $label->id;

                continue;
            }

            $remapped[$key] = $value;
        }

        return $remapped;
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @param array<int, Label>          $labels
     * @param array<int, Integration>    $integrations
     * @param array<int, InboxCategory>  $categories
     *
     * @return list<array<string, mixed>>
     */
    private function remapActions(array $actions, array $labels, array $integrations, array $categories): array
    {
        $remapped = [];

        foreach ($actions as $action) {
            if (true === array_key_exists('labelId', $action)) {
                $labelId = $action['labelId'];
                $label   = is_int($labelId) ? ($labels[$labelId] ?? null) : null;

                if (null === $label || null === $label->id) {
                    continue;
                }

                $action['labelId'] = $label->id;
            }

            if (true === array_key_exists('categoryId', $action)) {
                $categoryId = $action['categoryId'];
                $category   = is_int($categoryId) ? ($categories[$categoryId] ?? null) : null;

                // Dropped like a label the file does not carry, and for the same
                // reason: an action with its target removed would file nothing,
                // and one left pointing at the old number could file into a
                // stranger's tab.
                if (null === $category || null === $category->id) {
                    continue;
                }

                $action['categoryId'] = $category->id;
            }

            if (true === array_key_exists('integrationId', $action)) {
                $integrationId = $action['integrationId'];
                $integration   = is_int($integrationId) ? ($integrations[$integrationId] ?? null) : null;

                if (null === $integration || null === $integration->id) {
                    continue;
                }

                $action['integrationId'] = $integration->id;
            }

            $remapped[] = $action;
        }

        return $remapped;
    }

    /**
     * Point each restored account's "put invitations in this calendar" setting
     * at the calendar that replaced the one it named.
     *
     * After the flush, because the setting holds an id rather than a reference
     * and the replacement does not have one until then. A target the file did
     * not carry has the key removed rather than left pointing at a number: the
     * reader falls back to the user's default calendar, which is where a fresh
     * account would have put them anyway.
     *
     * @param array<int, Account>  $accounts
     * @param array<int, Calendar> $calendars
     */
    private function retargetAccountCalendars(array $accounts, array $calendars): void
    {
        foreach ($accounts as $account) {
            $target = $account->getSetting(Account::SETTING_CALENDAR_TARGET);

            if (false === is_int($target)) {
                continue;
            }

            $account->setSetting(Account::SETTING_CALENDAR_TARGET, ($calendars[$target] ?? null)?->id);
        }
    }

    /**
     * Put the per-alias signature, read-receipt, Bcc and Reply-To overrides back,
     * under the ids the aliases have on THIS install.
     *
     * The account settings bag keys them by alias row id, so they cannot be
     * copied across verbatim — `compose.signature.alias.41` on the source names
     * alias 41 there, which on the target is a different person's address or no
     * row at all. Carrying them in the bag would have been worse than dropping
     * them, and dropping them is what happened.
     *
     * So they travel inside their alias, where the ADDRESS identifies them, and
     * are written here once the inserts have handed out ids. The same shape and
     * the same moment as retargetAccountCalendars() above.
     *
     * Matched by address rather than by position: an alias the document lists
     * but the restore skipped (no address, so no row) would otherwise shift
     * every override after it onto the wrong address — signing mail from one
     * account with another one's footer, which is the kind of wrong that is
     * only noticed after it has been sent.
     *
     * @param array<int, Account>        $accounts keyed by the id they had in the file
     * @param list<array<string, mixed>> $rows     the account rows from the document
     */
    private function applyAliasOverrides(array $accounts, array $rows): void
    {
        foreach ($rows as $row) {
            $account = $accounts[$this->number($row, 'id') ?? 0] ?? null;

            if (null === $account) {
                continue;
            }

            $byAddress = [];

            foreach ($account->aliases as $alias) {
                if (true === $alias instanceof EmailAlias && null !== $alias->id) {
                    $byAddress[$alias->address] = $alias->id;
                }
            }

            foreach ($this->rows($row, 'aliases') as $aliasRow) {
                $address = $this->text($aliasRow, 'address');
                $id      = null === $address ? null : ($byAddress[$address] ?? null);

                if (null === $id) {
                    continue;
                }

                // Presence, not truthiness. An empty-string signature is a
                // deliberate "this alias signs with nothing", which is a
                // different statement from inheriting the account's — see
                // Account::SETTING_SIGNATURE — and a null-check that treated
                // them alike would turn the first into the second.
                if (array_key_exists('signature', $aliasRow) && null !== $aliasRow['signature']) {
                    $account->setSetting(Account::signatureAliasSetting($id), $aliasRow['signature']);
                }

                if (array_key_exists('readReceiptDefault', $aliasRow) && null !== $aliasRow['readReceiptDefault']) {
                    $account->setSetting(Account::readReceiptAliasSetting($id), $aliasRow['readReceiptDefault']);
                }

                // An empty list is "this address Bccs nobody", as an empty
                // signature is "signs with nothing" — presence again. Read
                // through normalize() because a file is not trusted to hold
                // addresses.
                if (array_key_exists('defaultBcc', $aliasRow) && null !== $aliasRow['defaultBcc']) {
                    $account->setSetting(Account::defaultBccAliasSetting($id), DefaultBccProvider::normalize($aliasRow['defaultBcc']));
                }

                // The Reply-To override (#1237), by the same rules.
                if (array_key_exists('defaultReplyTo', $aliasRow) && null !== $aliasRow['defaultReplyTo']) {
                    $account->setSetting(Account::defaultReplyToAliasSetting($id), DefaultBccProvider::normalize($aliasRow['defaultReplyTo']));
                }
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, Calendar>       $calendars
     */
    private function createShareLinks(User $user, array $rows, array $calendars): void
    {
        foreach ($rows as $row) {
            $digest = $this->text($row, 'tokenDigest');

            // Without the digest the link cannot be the same link: the token
            // was never stored, so a new row would answer a URL nobody holds.
            if (null === $digest) {
                continue;
            }

            $link = new CalendarShareLink();

            $link->usr         = $user;
            $link->name        = (string) ($this->text($row, 'name') ?? '');
            $link->tokenDigest = $digest;
            $link->details     = array_values(array_filter(
                is_array($row['details'] ?? null) ? $row['details'] : [],
                'is_string',
            ));
            $link->windowMode  = ShareWindow::tryFrom((string) $this->text($row, 'windowMode')) ?? ShareWindow::Rolling;
            $link->rollingDays = $this->number($row, 'rollingDays') ?? 14;
            $link->startsOn    = $this->moment($row, 'startsOn');
            $link->endsOn      = $this->moment($row, 'endsOn');
            $link->revokedAt   = $this->moment($row, 'revokedAt');

            foreach ($this->references($row, 'calendarIds', $calendars) as $calendar) {
                $link->calendars->add($calendar);
            }

            $this->entityManager->persist($link);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, Calendar>       $calendars
     */
    private function createBookingPages(User $user, array $rows, array $calendars): void
    {
        foreach ($rows as $row) {
            $digest   = $this->text($row, 'tokenDigest');
            $calendar = $calendars[$this->number($row, 'calendarId') ?? 0] ?? null;

            // The calendar is a non-null column and the page is meaningless
            // without it: a booking page whose target did not travel has
            // nowhere to write the appointments it takes.
            if (null === $digest || null === $calendar) {
                continue;
            }

            $page = new BookingPage();

            $page->usr           = $user;
            $page->calendar      = $calendar;
            $page->name          = (string) ($this->text($row, 'name') ?? '');
            $page->description   = $this->text($row, 'description');
            $page->tokenDigest   = $digest;
            $page->isEnabled     = true === ($row['isEnabled'] ?? true);
            $page->timeZone      = (string) ($this->text($row, 'timeZone') ?? 'UTC');
            $page->weekdays      = array_values(array_filter(
                is_array($row['weekdays'] ?? null) ? $row['weekdays'] : [],
                'is_int',
            ));
            $page->startMinute   = $this->number($row, 'startMinute') ?? 540;
            $page->endMinute     = $this->number($row, 'endMinute') ?? 1020;
            $page->slotMinutes   = $this->number($row, 'slotMinutes') ?? 30;
            $page->bufferMinutes = $this->number($row, 'bufferMinutes') ?? 0;
            $page->noticeMinutes = $this->number($row, 'noticeMinutes') ?? 120;
            $page->horizonDays   = $this->number($row, 'horizonDays') ?? 30;

            foreach ($this->references($row, 'busyCalendarIds', $calendars) as $busy) {
                $page->busyCalendars->add($busy);
            }

            $this->entityManager->persist($page);
        }
    }

    // ── Private: reading the document ─────────────────────────────────────────

    /**
     * @param array<string, mixed> $source
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $source, string $key): array
    {
        $rows   = $source[$key] ?? null;
        $result = [];

        if (false === is_array($rows)) {
            return $result;
        }

        foreach ($rows as $row) {
            if (is_array($row)) {
                $result[] = $row;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    private function map(array $source, string $key): array
    {
        $value  = $source[$key] ?? null;
        $result = [];

        if (false === is_array($value)) {
            return $result;
        }

        foreach ($value as $name => $entry) {
            if (is_string($name)) {
                $result[$name] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $source
     */
    private function text(array $source, string $key): ?string
    {
        $value = $source[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @param array<string, mixed> $source
     */
    private function number(array $source, string $key): ?int
    {
        $value = $source[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * A timestamp the file states, or null when it says nothing or says
     * nonsense.
     *
     * Swallowed rather than propagated, on ConfigBackupImporter::exportedAt()'s
     * reasoning: the credentials in this row are good, and refusing a whole
     * user over an unparseable date would be absurd.
     *
     * @param array<string, mixed> $source
     */
    private function moment(array $source, string $key): ?DateTimeImmutable
    {
        $value = $this->text($source, $key);

        if (null === $value) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The entities a list of source ids names, skipping the ones that did not
     * travel.
     *
     * @param array<string, mixed> $source
     * @param array<int, Calendar> $known
     *
     * @return list<Calendar>
     */
    private function references(array $source, string $key, array $known): array
    {
        $ids   = $source[$key] ?? null;
        $found = [];

        if (false === is_array($ids)) {
            return $found;
        }

        foreach ($ids as $id) {
            if (is_int($id) && null !== $entity = ($known[$id] ?? null)) {
                $found[] = $entity;
            }
        }

        return $found;
    }
}
