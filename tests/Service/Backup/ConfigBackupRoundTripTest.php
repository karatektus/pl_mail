<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Domain\DTO\Layout\Workspaces;
use App\Domain\Enum\Crypto\KeyringRoot;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Ai\AiProvider;
use App\Domain\Enum\Ai\PromptSlot;
use App\Domain\Enum\Integration\Provider;
use App\Domain\Enum\Mail\CategorySource;
use App\Domain\Enum\MessageList\AttachmentDisplay;
use App\Domain\Enum\MessageList\RowPreview;
use App\Domain\Theme\Palette;
use App\Entity\Ai\AiSettings;
use App\Entity\Integration\IntegrationProviderConfig;
use App\Entity\Integration\MailProviderConfig;
use App\Entity\Mail\Account;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\UserKey;
use App\Entity\Crypto\UserKeyCopy;
use App\Domain\Enum\Crypto\AddressKeyOrigin;
use App\Domain\Enum\Crypto\UserKeyCopyKind;
use App\Entity\Mail\EmailAlias;
use App\Entity\Monitoring\LogSettings;
use App\Entity\User\User;
use App\Domain\Enum\Account\EmailAliasSource;
use App\Infrastructure\Doctrine\Type\EncryptedStringType;
use App\Infrastructure\Encryption\Encryptor;
use App\Repository\Ai\AiSettings\AiSettingsRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Monitoring\LogSettings\LogSettingsRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Backup\ConfigBackupExporter;
use App\Service\Backup\ConfigBackupImporter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An audit harness, not a regression guard: seal a filled-in installation,
 * open it as a different one, and print field by field what came back.
 *
 * Everything happens inside one transaction that is rolled back.
 */
final class ConfigBackupRoundTripTest extends KernelTestCase
{
    /** Two workspaces, the second active — nothing a fresh install would derive. */
    private const array WORKSPACES = [
        'workspaces' => [
            ['id' => 'w1', 'name' => 'Triage', 'layout' => ['t' => 'split', 'id' => 's1', 'dir' => 'row', 'sizes' => [0.4, 0.6], 'children' => [
                ['t' => 'pane', 'kind' => 'list'],
                ['t' => 'pane', 'kind' => 'message'],
            ]], 'groups' => null, 'sidebar' => 'mail', 'targets' => [], 'missing' => 'switch'],
            ['id' => 'w2', 'name' => 'Planning', 'layout' => ['t' => 'pane', 'kind' => 'calendar'], 'groups' => null, 'sidebar' => null, 'targets' => [], 'missing' => 'edge'],
        ],
        'active' => 1,
        'v'      => Workspaces::VERSION,
    ];

    private const string EMAIL = 'audit@round-trip.test';

    /** Shapes the keyring checks for; nothing ever opens them. */
    private const string KDF_SALT      = 'c2FsdHNhbHRzYWx0c2FsdA==';
    private const string PASSPHRASE_SALT = 'cGhyYXNlcGhyYXNlcGhyYQ==';
    private const string WRAPPED_KEY   = 'v1.AAAAAAAAAAAAAAAA.c29tZSB3cmFwcGVkIHVzZXIga2V5IGJ5dGVz';
    private const string ADDRESS_FPR   = '0123456789abcdef0123456789abcdef01234567';
    private const string CONTACT_FPR   = 'fedcba9876543210fedcba9876543210fedcba98';

    private const string PASSWORD = 'a long enough backup password';

    private const string PASSWORD_HASH = '$2y$13$0123456789012345678901uJ7yCgMbNoMYVUFsyDhV0EjJb9dRSkq';

    private const string MAILBOX_PASSWORD = 'the-imap-password-9f2a';

    private const string TOKEN_HASH = 'ff7c3f8f4e2b1a0d9c8b7a6958473625140312fedcba98765432100fedcba987';

    private const string AI_TOKEN = 'the-ollama-proxy-token-771c';

    private const string LIVE_PASSWORD_HASH = '$2y$13$LIVEhashLIVEhashLIVEhaOuUxDkQ4YlQzVy4kQdKmVQaSDBHm6VG';

    /**
     * What a round trip deliberately does NOT carry.
     *
     * This list used to be six times longer and every line on it was a defect —
     * signatures, insight choices, OAuth scopes, the whole assistant
     * configuration. Those are fixed; what is left is the set of things a
     * backup is right to drop, each with the reason.
     *
     * Pinned as an exact set, so it can only change on purpose. A field that
     * stops travelling fails here, which is the alarm. Fixing one of these
     * fails here too, which is the prompt to delete its line — and adding a
     * deliberate exclusion means writing down why, next to the others.
     *
     * @var list<string>
     */
    private const array KNOWN_LOSSES = [
        // A filename in a storage volume the envelope does not carry, the same
        // decision the avatar gets. Restoring the name of a file that is not
        // there would be worse than restoring nothing: the settings page would
        // offer a signature that renders as a broken image.
        'user.signature (file)',
        // A read marker, like admin.logs_seen_at beside it. It records when
        // this person last waved the insight strip away, not what they chose —
        // and the choice, insights.pane_disabled, does travel.
        'setting insights.pane_dismissed_at',
    ];
    private const string OTHER_KEY = 'YW5vdGhlciBpbnN0YWxsYXRpb25zIGtleSwgMzIgYnk=';

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    private ConfigBackupExporter $exporter;

    private ConfigBackupImporter $importer;

    private Encryptor $originalEncryptor;

    /** @var array<string, array{expected: mixed, actual: mixed}> */
    private array $report = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $container               = static::getContainer();
        $this->entityManager     = $container->get(EntityManagerInterface::class);
        $this->exporter          = $container->get(ConfigBackupExporter::class);
        $this->importer          = $container->get(ConfigBackupImporter::class);
        $this->originalEncryptor = $container->get(Encryptor::class);
        $this->connection        = $this->entityManager->getConnection();

        $this->connection->beginTransaction();
        $this->emptyTheInstall();
    }

    protected function tearDown(): void
    {
        EncryptedStringType::setEncryptor($this->originalEncryptor);

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheWholeRoundTripIntoAFreshInstall(): void
    {
        $aliasId = $this->seedTheInstall();

        $sealed = $this->exporter->export(self::PASSWORD);

        // ── The artefact is opaque ────────────────────────────────────────
        self::assertStringNotContainsString(self::PASSWORD, $sealed);
        self::assertStringNotContainsString(self::MAILBOX_PASSWORD, $sealed);
        self::assertStringNotContainsString(self::AI_TOKEN, $sealed);
        self::assertStringNotContainsString(self::EMAIL, $sealed);
        self::assertStringNotContainsString('imap.audit.test', $sealed);

        $this->becomeADifferentInstallation();

        $document = $this->importer->open($sealed, self::PASSWORD);
        $this->importer->apply($document);

        $this->entityManager->flush();
        $this->entityManager->clear();

        $container = static::getContainer();

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user, 'the user did not come back at all');

        $accounts = $container->get(AccountRepository::class)->findForUserOrdered($user);
        self::assertCount(1, $accounts);
        $account = $accounts[0];

        $restoredAlias = $account->aliases->first();
        self::assertInstanceOf(EmailAlias::class, $restoredAlias);

        // ── The user row ──────────────────────────────────────────────────
        $this->check('user.password (hash)', self::PASSWORD_HASH, $user->password);
        $this->check('user.locale', 'de', $user->locale);
        $this->check('user.timezone', 'Europe/Berlin', $user->timezone);
        $this->check('user.appearance.accent', '#123456', $user->appearance->accent);
        $this->check('user.appearance.fontScale', 1.125, $user->appearance->fontScale);
        $this->check('user.appearance.theme', 'dark', $user->appearance->theme->value);
        $this->check(
            'user.appearance.palette',
            array_replace(self::palette(), ['accentTextBound' => 1.0]),
            $user->appearance->importedPalette?->toArray(),
        );
        $this->check('user.messageList.preview', RowPreview::Two, $user->messageList->preview);
        $this->check('user.messageList.attachments', AttachmentDisplay::Chips, $user->messageList->attachments);
        $this->check('user.messageList.replied', true, $user->messageList->replied);
        $this->check('user.aiPreferences.aboutMe', 'Ich baue Fahrräder.', $user->aiPreferences->aboutMe);
        $this->check('user.categorySorting.source', CategorySource::Assistant->value, $user->categorySorting->source);
        $this->check('user.categorySorting.overrideProvider', true, $user->categorySorting->overrideProvider);
        $this->check('user.categorySorting.tabs', false, $user->categorySorting->tabs);
        $this->check('user.signature (file)', 'anna-signature.png', $user->signature);

        $this->check('user.kdfSalt', self::KDF_SALT, $user->kdfSalt);
        $this->check('user.kdfIterations', 600000, $user->kdfIterations);
        // A keyring set up with a passphrase on an account that later got a
        // password too (phase 6e): the passphrase stays what opens it.
        $this->check('user.keyringRoot', KeyringRoot::Passphrase, $user->keyringRoot);
        $this->check('user.passphraseSalt', self::PASSPHRASE_SALT, $user->passphraseSalt);
        $this->check('user.passphraseIterations', 700000, $user->passphraseIterations);

        // ── The keyring ───────────────────────────────────────────────────
        $userKeys = $container->get(\App\Repository\Crypto\UserKey\UserKeyRepository::class)->findForUser($user);
        self::assertCount(1, $userKeys, 'the user key did not come back');
        $this->check('userKey.wrapped', self::WRAPPED_KEY, $userKeys[0]->wrapped);

        $copies = $container->get(\App\Repository\Crypto\UserKeyCopy\UserKeyCopyRepository::class)->findForUser($user);
        self::assertCount(1, $copies, 'the recovery phrase copy did not come back');

        $addressKeys = $container->get(\App\Repository\Crypto\AddressKey\AddressKeyRepository::class)->findForUser($user);
        self::assertCount(1, $addressKeys, 'the address key did not come back');
        $this->check('addressKey.fingerprint', self::ADDRESS_FPR, $addressKeys[0]->fingerprint);
        $this->check('addressKey.userKey', $userKeys[0], $addressKeys[0]->userKey);
        $this->check('addressKey.addresses', ['anna@work.audit.test'], $addressKeys[0]->addresses());
        $this->check('addressKey.revokedPublicKey', "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nrevoked\n-----END PGP PUBLIC KEY BLOCK-----", $addressKeys[0]->revokedPublicKey);

        $publications = $container->get(\App\Repository\Crypto\KeyPublication\KeyPublicationRepository::class)->findForKey($addressKeys[0]);
        self::assertCount(1, $publications, 'where the key is published did not come back');
        $this->check('keyPublication.host', 'keys.openpgp.org', $publications[0]->host);
        $this->check('keyPublication.state', \App\Domain\Enum\Crypto\KeyPublicationState::Published, $publications[0]->state);
        $this->check('keyPublication.checkedAt', '2026-01-02 03:04:05', $publications[0]->checkedAt->format('Y-m-d H:i:s'));

        // ── Contacts' keys ────────────────────────────────────────────────
        $contactKeys = $container->get(\App\Repository\Crypto\ContactKey\ContactKeyRepository::class)->findForUser($user);
        self::assertCount(2, $contactKeys, 'the contact keys did not come back');
        $this->check('contactKey.fingerprint', self::CONTACT_FPR, $contactKeys[0]->fingerprint);
        $this->check('contactKey.pinned', true, $contactKeys[0]->pinned);
        $this->check('contactKey.encrypt', \App\Domain\Enum\Crypto\RecipientPolicy::Always, $contactKeys[0]->encrypt);
        $this->check('contactKey.scheme', \App\Domain\Enum\Crypto\PgpScheme::Inline, $contactKeys[0]->scheme);
        $this->check('contactKey (changed).status', \App\Domain\Enum\Crypto\ContactKeyStatus::Changed, $contactKeys[1]->status);
        $this->check('contactKey (changed).origin', \App\Domain\Enum\Crypto\ContactKeyOrigin::KeyServer, $contactKeys[1]->origin);
        $this->check('contactKey (changed).originHost', 'keys.openpgp.org', $contactKeys[1]->originHost);

        // ── S/MIME ────────────────────────────────────────────────────────
        $smime = $container->get(\App\Repository\Crypto\SmimeCertificate\SmimeCertificateRepository::class)->findForUser($user);
        self::assertCount(1, $smime, 'the S/MIME certificate did not come back');
        $this->check('smimeCertificate.privateKey', self::WRAPPED_KEY, $smime[0]->privateKey);
        $this->check('smimeCertificate.userKey', $userKeys[0], $smime[0]->userKey);
        $this->check('smimeCertificate.addresses', ['anna@work.audit.test'], $smime[0]->addresses);
        $this->check('smimeCertificate.status', \App\Domain\Enum\Crypto\SmimeCertificateStatus::Retired, $smime[0]->status);

        $certificates = $container->get(\App\Repository\Crypto\ContactCertificate\ContactCertificateRepository::class)->findForUser($user);
        self::assertCount(1, $certificates, 'the contact certificate did not come back');
        $this->check('contactCertificate.fingerprint', str_repeat('c', 64), $certificates[0]->fingerprint);
        $this->check('contactCertificate.verified', true, $certificates[0]->verified);

        // ── The user settings bag ─────────────────────────────────────────
        $this->check('setting display.clock', '24h', $user->getSetting(User::SETTING_CLOCK));
        $this->check('setting search.sort', 'oldest', $user->getSetting(User::SETTING_SEARCH_SORT));
        // Not the default workspace (the list and the calendar), so a restore
        // that dropped the key and derived the default would fail here. Read
        // back through the parser: the column is JSONB, which stores an
        // object's keys in an order of its own, and the order is not the
        // setting.
        $this->check('setting layout.workspaces', self::WORKSPACES, json_decode((string) json_encode(Workspaces::fromArray($user->getSetting(User::SETTING_WORKSPACES))?->toArray()), true));
        $this->check('setting sidebar.collapsed_sections', ['section:labels'], $user->getSetting(User::SETTING_SIDEBAR_COLLAPSED));
        $this->check('setting sidebar.more_rows', [], $user->getSetting(User::SETTING_SIDEBAR_MORE));
        $this->check('setting onboarding.completed_at', '2026-02-01T00:00:00+00:00', $user->getSetting(User::SETTING_ONBOARDING_COMPLETED_AT));
        $this->check('setting admin.collapsed_panels', ['health'], $user->getSetting(User::SETTING_ADMIN_COLLAPSED_PANELS));
        $this->check('setting insights.disabled_extractors', ['parcel'], $user->getSetting(User::SETTING_INSIGHTS_DISABLED));
        $this->check('setting insights.pane_disabled', true, $user->getSetting(User::SETTING_INSIGHT_PANE_DISABLED));
        $this->check('setting insights.pane_dismissed_at', '2026-08-01T00:00:00+00:00', $user->getSetting(User::SETTING_INSIGHT_PANE_DISMISSED_AT));
        $this->check('setting compose.forward_quote_collapsed', false, $user->getSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED));
        $this->check('setting compose.send_feedback', User::SEND_FEEDBACK_HOLD, $user->getSetting(User::SETTING_COMPOSE_SEND_FEEDBACK));
        $this->check('setting compose.undo_send_seconds', 30, $user->undoSendSeconds);
        $this->check('setting crypto.key_servers', false, $user->lookUpKeyServers);
        $this->check('setting crypto.own_encrypt', ['me@gmail.test' => 'never'], $user->ownAddressEncrypt);

        // ── The account ───────────────────────────────────────────────────
        $this->check('account.password (IMAP)', self::MAILBOX_PASSWORD, $account->password);
        $this->check('account.smtpPassword', 'the-smtp-password-4c1e', $account->smtpPassword);
        $this->check('account.smtpUsername', 'relay-user-4c1e', $account->smtpUsername);
        $this->check('account.imapHost', 'imap.audit.test', $account->imapHost);
        $this->check('account.colorIndex', 3, $account->colorIndex);
        $this->check('account.customColor', '#0072b2', $account->customColor);
        $this->check('account.oauthGrantedScopes', 'https://mail.google.com/ openid', $account->oauthGrantedScopes);
        // NOT carried: a settled 0 from the source would tell the target's
        // Gmail sync that its still-empty mailbox is complete.
        $this->check('account setting sync.backfill_target', null, $account->getSetting(Account::SETTING_BACKFILL_TARGET));
        $this->check('account setting compose.signature', '<p>Viele Grüße, Anna</p>', $account->getSetting(Account::SETTING_SIGNATURE));
        $this->check('account setting compose.read_receipt.default', 'ask', $account->getSetting(Account::SETTING_READ_RECEIPT_DEFAULT));
        $this->check('account setting compose.bcc', ['backup@audit.test'], $account->getSetting(Account::SETTING_DEFAULT_BCC));
        $this->check('account setting mail.catch_all_domains', ['shop.test'], $account->catchAllDomains);
        $this->check(
            'account setting compose.signature.alias.N',
            '<p>Anna, privat</p>',
            $account->getSetting(Account::signatureAliasSetting((int) $restoredAlias->id)),
        );
        $this->check(
            'account setting compose.read_receipt.alias.N',
            'always',
            $account->getSetting(Account::readReceiptAliasSetting((int) $restoredAlias->id)),
        );
        $this->check(
            'account setting compose.bcc.alias.N (empty is "nobody", and must survive as such)',
            [],
            $account->getSetting(Account::defaultBccAliasSetting((int) $restoredAlias->id)),
        );

        // ── The app password ──────────────────────────────────────────────
        $tokens = $container->get(\App\Repository\User\ApiToken\ApiTokenRepository::class)->findForUser($user);
        $this->check('appPassword count', 1, count($tokens));
        $this->check('appPassword.tokenHash', self::TOKEN_HASH, $tokens[0]->tokenHash ?? null);
        $this->check('appPassword.hint', 'ab12cd', $tokens[0]->hint ?? null);
        $this->check(
            'appPassword.createdAt (exported by ConfigBackupUsers)',
            '2026-03-01T10:00:00+00:00',
            $tokens[0]->createdAt?->format(\DateTimeInterface::ATOM),
        );

        // ── Instance-level rows ───────────────────────────────────────────
        $mailProvider = $this->connection->fetchAssociative(
            'SELECT client_id FROM mail_provider_config WHERE provider = ?',
            [MailProvider::Google->value],
        );
        $this->check('mailProviderConfig.clientId', 'a-google-client-id', $mailProvider['client_id'] ?? null);

        $integrationProvider = $this->connection->fetchAssociative(
            'SELECT base_url FROM integration_provider_config WHERE provider = ?',
            [Provider::Nextcloud->value],
        );
        $this->check('integrationProviderConfig.baseUrl', 'https://cloud.audit.test', $integrationProvider['base_url'] ?? null);

        $ai = $container->get(AiSettingsRepository::class)->current();
        $this->check('aiSettings row exists', true, $ai instanceof AiSettings);
        $this->check('aiSettings.baseUrl', 'http://10.0.0.5:11434', $ai?->baseUrl);
        $this->check('aiSettings.apiToken', self::AI_TOKEN, $ai?->apiToken);
        $this->check('aiSettings.provider', AiProvider::OpenAi, $ai?->provider);
        $this->check('aiSettings.headers', '{"X-Tenant":"acme"}', $ai?->headers);
        $this->check('aiSettings.chatModel', 'llama3.1:8b', $ai?->chatModel);
        $this->check('aiSettings.embeddingOwnConnection', true, $ai?->embeddingOwnConnection);
        $this->check('aiSettings.embeddingProvider', AiProvider::Ollama, $ai?->embeddingProvider);
        $this->check('aiSettings.embeddingBaseUrl', 'http://10.0.0.9:11434', $ai?->embeddingBaseUrl);
        $this->check('aiSettings.embeddingApiToken', 'a-search-token', $ai?->embeddingApiToken);
        $this->check('aiSettings.embeddingHeaders', '{"X-Home":"yes"}', $ai?->embeddingHeaders);
        $this->check('aiSettings.embeddingModel', 'nomic-embed-text', $ai?->embeddingModel);
        $this->check('aiSettings.embeddingDimensions', 768, $ai?->embeddingDimensions);
        $this->check('aiSettings.isEnabled', true, $ai?->isEnabled);
        $this->check('aiSettings.summaryEnabled', true, $ai?->summaryEnabled);
        $this->check('aiSettings.contactHelpEnabled', true, $ai?->contactHelpEnabled);
        $this->check('aiSettings.translationEnabled', true, $ai?->translationEnabled);
        $this->check('aiSettings.prompts.translation', 'Übersetze wörtlich.', $ai?->prompts->of(PromptSlot::Translation));
        $this->check('aiSettings.categoriseBacklogDays', 7, $ai?->categoriseBacklogDays);
        $this->check('aiSettings.prompts.summary', 'Fasse dich kurz.', $ai?->prompts->of(PromptSlot::Summary));

        $log = $container->get(LogSettingsRepository::class)->current();
        $this->check('logSettings.minimumLevel', 'debug', $log?->minimumLevel);

        // Every name in KNOWN_LOSSES is a defect this audit found, not a rule.
        // Pinned so that the set can only shrink: a new field that stops
        // travelling fails here, and fixing one of these fails here too, which
        // is the prompt to delete its line.
        self::assertSame(
            self::KNOWN_LOSSES,
            array_keys($this->losses()),
            'the set of fields lost in a config-backup round trip has changed',
        );
    }


    /**
     * The same sealed file opened on an install that already holds that
     * address, with different values on every row it touches.
     *
     * Two opposite policies meet here and both are deliberate. A person's row
     * is skipped whole — February's password must not silently replace today's,
     * and half a file grafted onto a live user is a shape neither install ever
     * had. The operator's own instance-level rows are overwritten, because
     * "put my configuration back" is the errand, and a restore that kept the
     * live values would do nothing at all.
     */
    public function testRestoringOverAnExistingUser(): void
    {
        $this->seedTheInstall();

        $sealed = $this->exporter->export(self::PASSWORD);

        // The live install now disagrees with the file about everything.
        $container = static::getContainer();
        $user      = $container->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        $user->nameFirst = 'Somebody Else';
        $user->password  = self::LIVE_PASSWORD_HASH;
        $user->appearance->accent = '#abcdef';
        $user->setSetting(User::SETTING_CLOCK, '12h');

        $liveAccounts = $container->get(AccountRepository::class)->findForUserOrdered($user);
        self::assertCount(1, $liveAccounts);
        $liveAccounts[0]->password = 'a-live-imap-password';

        $ai = $container->get(AiSettingsRepository::class)->current();
        self::assertInstanceOf(AiSettings::class, $ai);
        $ai->baseUrl = 'http://live-host:11434';

        $log = $container->get(LogSettingsRepository::class)->current();
        self::assertInstanceOf(LogSettings::class, $log);
        $log->minimumLevel = 'error';

        $this->entityManager->flush();
        $this->entityManager->clear();

        $plan = $this->importer->apply($this->importer->open($sealed, self::PASSWORD));

        $this->entityManager->flush();
        $this->entityManager->clear();

        $container = static::getContainer();

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        // ── The person is left exactly as they are ────────────────────────
        $this->check('COLLISION user.nameFirst (live kept?)', 'Somebody Else', $user->nameFirst);
        $this->check('COLLISION user.password (live kept?)', self::LIVE_PASSWORD_HASH, $user->password);
        $this->check('COLLISION user.appearance.accent (live kept?)', '#abcdef', $user->appearance->accent);
        $this->check('COLLISION user.setting display.clock (live kept?)', '12h', $user->getSetting(User::SETTING_CLOCK));

        $accounts = $container->get(AccountRepository::class)->findForUserOrdered($user);
        $account  = $accounts[0] ?? null;
        self::assertInstanceOf(Account::class, $account);

        $this->check('COLLISION account.password (live kept?)', 'a-live-imap-password', $account->password);
        $this->check('COLLISION account count (no graft?)', 1, count($accounts));
        $this->check('COLLISION user count (no duplicate?)', 1, $container->get(UserRepository::class)->countAll());

        // ── Instance-level rows have the OPPOSITE policy, and the file wins ─
        //
        // Worth stating because it has a sharp edge: a stale file will replace
        // a working model host with one that has moved. That is the same edge
        // the Firebase key and the provider registrations have always had, and
        // the review page names every row before anything is written.
        $ai = $container->get(AiSettingsRepository::class)->current();
        $this->check('COLLISION aiSettings.baseUrl (file wins?)', 'http://10.0.0.5:11434', $ai?->baseUrl);

        $log = $container->get(LogSettingsRepository::class)->current();
        $this->check('COLLISION logSettings.minimumLevel (file wins?)', 'debug', $log?->minimumLevel);

        $this->check('COLLISION plan keptUsers', 1, count($plan->keptUsers()));
        $this->check('COLLISION plan restoredUsers', 0, count($plan->restoredUsers()));

        self::assertSame(
            [],
            array_keys($this->losses()),
            'restoring over an existing install did not follow the two documented policies',
        );
    }

    /**
     * Record one field, so the whole picture can be asserted at once.
     *
     * Collected rather than asserted line by line, because the useful failure
     * here is the SET of fields that stopped travelling — one assertion naming
     * six lost settings is a defect report, six separate failures on the first
     * of them is a puzzle.
     */
    private function check(string $field, mixed $expected, mixed $actual): void
    {
        $this->report[$field] = ['expected' => $expected, 'actual' => $actual];
    }

    /** @return array<string, array{expected: mixed, actual: mixed}> */
    private function losses(): array
    {
        return array_filter($this->report, static fn (array $row): bool => $row['expected'] !== $row['actual']);
    }

    /**
     * A bound that comes from outside is searched for again, on the way in
     * and on restore, so the 0.8125 written here comes back as the 1.0 a
     * search of these colours gives.
     *
     * @return array{name: string, dark: bool, colours: array<string, string>, accentTextBound: float}
     */
    private static function palette(): array
    {
        return [
            'name'            => 'Blue dusk',
            'dark'            => true,
            'colours'         => array_replace(array_fill_keys(Palette::keys(), '#ffffff'), [
                'surface' => '#1a1b26',
                'page'    => '#16161e',
                'sunken'  => '#5c5c5c',
                'raised'  => '#1c1d29',
                'field'   => '#14141b',
            ]),
            'accentTextBound' => 0.8125,
        ];
    }

    /** @return int the id of the seeded alias */
    private function seedTheInstall(): int
    {
        $user = new User();

        $user->email     = self::EMAIL;
        $user->nameFirst = 'Anna';
        $user->nameLast  = 'Beispiel';
        $user->useClientDerivedPassword(self::PASSWORD_HASH, self::KDF_SALT, 600000);
        $user->usePassphraseRoot(self::PASSPHRASE_SALT, 700000);
        $user->roles     = [User::ROLE_ADMIN];
        $user->locale    = 'de';
        $user->timezone  = 'Europe/Berlin';
        $user->signature = 'anna-signature.png';

        $user->appearance->applyArray(['theme' => 'dark', 'palette' => self::palette()]);
        $user->appearance->accent       = '#123456';
        $user->appearance->fontScale    = 1.125;

        $user->messageList->preview     = RowPreview::Two;
        $user->messageList->attachments = AttachmentDisplay::Chips;
        $user->messageList->replied     = true;

        $user->aiPreferences->aboutMe = 'Ich baue Fahrräder.';

        $user->categorySorting->source           = CategorySource::Assistant->value;
        $user->categorySorting->overrideProvider = true;
        $user->categorySorting->tabs             = false;

        $user->setSetting(User::SETTING_CLOCK, '24h');
        $user->setSetting(User::SETTING_SEARCH_SORT, 'oldest');
        $user->setSetting(User::SETTING_WORKSPACES, self::WORKSPACES);
        $user->setSetting(User::SETTING_SIDEBAR_COLLAPSED, ['section:labels']);
        // The EMPTY list, the awkward one: "nothing behind More" is a choice
        // and the default is the key being absent, so a backup that dropped an
        // empty value would restore the default over somebody's decision.
        $user->setSetting(User::SETTING_SIDEBAR_MORE, []);
        $user->setSetting(User::SETTING_ONBOARDING_COMPLETED_AT, '2026-02-01T00:00:00+00:00');
        $user->setSetting(User::SETTING_ADMIN_COLLAPSED_PANELS, ['health']);
        $user->setSetting(User::SETTING_INSIGHTS_DISABLED, ['parcel']);
        $user->setSetting(User::SETTING_INSIGHT_PANE_DISABLED, true);
        $user->setSetting(User::SETTING_INSIGHT_PANE_DISMISSED_AT, '2026-08-01T00:00:00+00:00');
        $user->setSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED, false);
        $user->setSetting(User::SETTING_COMPOSE_SEND_FEEDBACK, User::SEND_FEEDBACK_HOLD);
        $user->undoSendSeconds = 30;
        $user->lookUpKeyServers = false;
        $user->ownAddressEncrypt = ['Me@Gmail.test' => 'never'];

        $this->entityManager->persist($user);

        $account = new Account();

        $account->usr                = $user;
        $account->name               = 'Work';
        $account->email              = 'anna@work.audit.test';
        $account->username           = 'anna@work.audit.test';
        $account->password           = self::MAILBOX_PASSWORD;
        $account->smtpPassword       = 'the-smtp-password-4c1e';
        $account->smtpUsername       = 'relay-user-4c1e';
        $account->imapHost           = 'imap.audit.test';
        $account->imapPort           = 993;
        $account->smtpHost           = 'smtp.audit.test';
        $account->smtpPort           = 587;
        $account->authType           = 'password';
        $account->mailEnabled        = true;
        $account->isPrimary          = true;
        $account->colorIndex         = 3;
        $account->customColor        = '#0072b2';
        $account->oauthGrantedScopes = 'https://mail.google.com/ openid';
        $account->setSetting(Account::SETTING_BACKFILL_TARGET, 0);
        $account->setSetting(Account::SETTING_SIGNATURE, '<p>Viele Grüße, Anna</p>');
        $account->setSetting(Account::SETTING_READ_RECEIPT_DEFAULT, 'ask');
        $account->setSetting(Account::SETTING_DEFAULT_BCC, ['backup@audit.test']);
        $account->catchAllDomains = ['shop.test'];

        $this->entityManager->persist($account);

        // The keyring: wrapped blobs the backup must carry byte for byte, or
        // the restored password opens nothing.
        $userKey = new UserKey($user, self::WRAPPED_KEY);
        $this->entityManager->persist($userKey);
        $this->entityManager->persist(new UserKeyCopy($userKey, UserKeyCopyKind::Phrase, self::WRAPPED_KEY));

        $addressKey = new AddressKey(
            $user,
            $userKey,
            self::ADDRESS_FPR,
            "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\npublic\n-----END PGP PUBLIC KEY BLOCK-----",
            "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\nprivate\n-----END PGP PRIVATE KEY BLOCK-----",
            self::WRAPPED_KEY,
            AddressKeyOrigin::Generated,
            null,
            null,
        );
        $addressKey->bind('anna@work.audit.test', true);
        $addressKey->keepRevocation("-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nrevoked\n-----END PGP PUBLIC KEY BLOCK-----");
        $this->entityManager->persist($addressKey);

        // Where she published it (phase 6g): which servers a revocation has to reach.
        $this->entityManager->persist(new \App\Entity\Crypto\KeyPublication($addressKey, 'keys.openpgp.org', 'anna@work.audit.test', \App\Domain\Enum\Crypto\KeyPublicationState::Published, new \DateTimeImmutable('2026-01-02 03:04:05')));

        // A contact's key she pinned, with her preferences for him, and a
        // changed one she has not decided about: decisions, which must travel.
        $contactKey = new \App\Entity\Crypto\ContactKey($user, 'ben@elsewhere.test', self::CONTACT_FPR, "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nben\n-----END PGP PUBLIC KEY BLOCK-----", \App\Domain\Enum\Crypto\ContactKeyOrigin::Wkd, \App\Domain\Enum\Crypto\ContactKeyStatus::Current, null, new \DateTimeImmutable('2026-01-02 03:04:05'));
        $contactKey->pin();
        $contactKey->encrypt = \App\Domain\Enum\Crypto\RecipientPolicy::Always;
        $contactKey->scheme  = \App\Domain\Enum\Crypto\PgpScheme::Inline;
        $this->entityManager->persist($contactKey);
        $this->entityManager->persist(new \App\Entity\Crypto\ContactKey($user, 'ben@elsewhere.test', str_repeat('e', 40), "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nnew\n-----END PGP PUBLIC KEY BLOCK-----", \App\Domain\Enum\Crypto\ContactKeyOrigin::KeyServer, \App\Domain\Enum\Crypto\ContactKeyStatus::Changed, null, new \DateTimeImmutable(), 'keys.openpgp.org'));

        // An S/MIME certificate of hers, retired by a renewal, and one of
        // Ben's that an authority vouched for.
        $smime = new \App\Entity\Crypto\SmimeCertificate($user, $userKey, str_repeat('a', 64), "-----BEGIN CERTIFICATE-----\nanna\n-----END CERTIFICATE-----\n", '', self::WRAPPED_KEY, ['anna@work.audit.test'], 'Anna', 'Audit CA', new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2027-01-01'));
        $smime->retire();
        $this->entityManager->persist($smime);
        $this->entityManager->persist(new \App\Entity\Crypto\ContactCertificate($user, 'ben@elsewhere.test', str_repeat('c', 64), "-----BEGIN CERTIFICATE-----\nben\n-----END CERTIFICATE-----\n", true, \App\Domain\Enum\Crypto\ContactKeyStatus::Current, 'Ben', 'Some CA', new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2026-01-02 03:04:05')));

        $token = \App\Entity\User\ApiToken::restore($user, 'iPhone', self::TOKEN_HASH, 'ab12cd', null, null);
        $this->entityManager->persist($token);

        $alias = new EmailAlias($account, 'anna+privat@work.audit.test', EmailAliasSource::Manual);
        $account->aliases->add($alias);
        $this->entityManager->persist($alias);

        $gmail = new MailProviderConfig(MailProvider::Google);
        $gmail->clientId     = 'a-google-client-id';
        $gmail->clientSecret = 'a-google-client-secret';
        $this->entityManager->persist($gmail);

        $nextcloud = new IntegrationProviderConfig(Provider::Nextcloud);
        $nextcloud->isEnabled = true;
        $nextcloud->baseUrl   = 'https://cloud.audit.test';
        $nextcloud->clientId  = 'a-nextcloud-client-id';
        $this->entityManager->persist($nextcloud);

        $ai = new AiSettings();
        $ai->isEnabled           = true;
        $ai->baseUrl             = 'http://10.0.0.5:11434';
        $ai->apiToken            = self::AI_TOKEN;
        $ai->provider            = AiProvider::OpenAi;
        $ai->headers             = '{"X-Tenant":"acme"}';
        $ai->chatModel           = 'llama3.1:8b';
        $ai->embeddingOwnConnection = true;
        $ai->embeddingProvider   = AiProvider::Ollama;
        $ai->embeddingBaseUrl    = 'http://10.0.0.9:11434';
        $ai->embeddingApiToken   = 'a-search-token';
        $ai->embeddingHeaders    = '{"X-Home":"yes"}';
        $ai->embeddingModel      = 'nomic-embed-text';
        $ai->embeddingDimensions = 768;
        $ai->searchEnabled       = true;
        $ai->summaryEnabled      = true;
        $ai->contactHelpEnabled  = true;
        $ai->translationEnabled  = true;
        $ai->prompts->put(PromptSlot::Translation, 'Übersetze wörtlich.');
        // Not the default, so a restore that dropped it would show.
        $ai->categoriseBacklogDays = 7;
        $ai->prompts->put(PromptSlot::Summary, 'Fasse dich kurz.');
        $this->entityManager->persist($ai);

        $log = new LogSettings();
        $log->minimumLevel = 'debug';
        $this->entityManager->persist($log);

        $this->entityManager->flush();

        // A creation date the file carries and the restore has to reproduce.
        $this->connection->executeStatement(
            "UPDATE api_token SET created_at = '2026-03-01T10:00:00+00:00' WHERE id = ?",
            [$token->id],
        );

        $aliasId = (int) $alias->id;

        // The per-alias keys can only be written once the alias has an id.
        $account->setSetting(Account::signatureAliasSetting($aliasId), '<p>Anna, privat</p>');
        $account->setSetting(Account::readReceiptAliasSetting($aliasId), 'always');
        $account->setSetting(Account::defaultBccAliasSetting($aliasId), []);

        $this->entityManager->flush();
        $this->entityManager->clear();

        return $aliasId;
    }

    private function emptyTheInstall(): void
    {
        $tables = array_filter(
            $this->connection->createSchemaManager()->listTableNames(),
            static fn (string $table): bool => 'doctrine_migration_versions' !== $table,
        );

        $this->connection->executeStatement(sprintf('TRUNCATE TABLE %s CASCADE', implode(', ', $tables)));
        $this->entityManager->clear();
    }

    private function becomeADifferentInstallation(): void
    {
        EncryptedStringType::setEncryptor(new Encryptor(self::OTHER_KEY));

        $this->emptyTheInstall();
    }
}
