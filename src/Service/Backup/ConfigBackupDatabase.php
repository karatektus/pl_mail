<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Domain\Ai\ConnectionHeaders;
use App\Domain\Ai\KeepAlive;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Ai\AiProvider;
use App\Domain\Enum\Ai\PromptSlot;
use App\Domain\Enum\Integration\Provider;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Enum\System\UpdateChannel;
use App\Entity\Embeddable\Appearance;
use App\Entity\Embeddable\MessageList;
use App\Entity\Ai\AiSettings;
use App\Entity\Integration\IntegrationProviderConfig;
use App\Entity\Integration\MailProviderConfig;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\Integration\TrustedHost;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\Template\MailTemplate;
use App\Entity\Monitoring\LogSettings;
use App\Entity\Oidc\OidcConfig;
use App\Entity\Push\FcmConfig;
use App\Entity\User\Group;
use App\Repository\Ai\AiSettings\AiSettingsRepository;
use App\Repository\Integration\IntegrationProviderConfig\IntegrationProviderConfigRepository;
use App\Repository\Integration\MailProviderConfig\MailProviderConfigRepository;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use App\Repository\Integration\TrustedHost\TrustedHostRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Repository\Mail\UnifiedInbox\UnifiedInboxRepository;
use App\Repository\Template\MailTemplate\MailTemplateRepository;
use App\Repository\Template\SignaturePreset\SignaturePresetRepository;
use App\Service\Template\SignaturePresets;
use App\Service\Mail\MailBodySanitizer;
use App\Repository\Monitoring\LogSettings\LogSettingsRepository;
use App\Repository\System\DefaultLook\DefaultLookRepository;
use App\Repository\System\SenderPictureSettings\SenderPictureSettingsRepository;
use App\Repository\System\SystemMailSettings\SystemMailSettingsRepository;
use App\Repository\System\WorkerSettings\WorkerSettingsRepository;
use App\Repository\Oidc\OidcConfig\OidcConfigRepository;
use App\Repository\Policy\PolicySetting\PolicySettingRepository;
use App\Repository\Push\FcmConfig\FcmConfigRepository;
use App\Repository\System\InstanceFeatures\InstanceFeaturesRepository;
use App\Repository\System\UpdateCheck\UpdateCheckRepository;
use App\Repository\User\Group\GroupRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Policy\PolicyEditor;
use App\Twig\SenderAvatarExtension;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Helper\CustomCss;
use App\Domain\Enum\Crypto\MailboxKeyStatus;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\MailboxKeyCopy;
use App\Repository\Crypto\MailboxKey\MailboxKeyRepository;
use App\Repository\Crypto\MailboxKeyCopy\MailboxKeyCopyRepository;
use App\Repository\Crypto\ReceivingKey\ReceivingKeyRepository;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The three tables that hold admin-configured settings, read out in the clear
 * and written back under whatever key is in force here.
 *
 * **Decrypted on the way out, and that is the entire point.** Every credential
 * in these tables is stored through EncryptedStringType, which means the bytes
 * in the column can only be read with the APP_ENCRYPTION_KEY that wrote them. A
 * backup carrying those bytes would be carrying noise to any install that is
 * not the one it came from — which is every install a backup is ever restored
 * onto. So the values leave here as plaintext, inside an envelope the admin's
 * password seals, and go back in through the ORM, which re-encrypts them with
 * the target's key on the way to the column. The envelope is the protection;
 * the column encryption is a different one, for a different threat, and
 * stacking them would have produced a file that is safe and useless.
 *
 * **Keyed by provider, not listed.** `mailProviders` and
 * `integrationProviders` are objects whose keys are the enum's backing values,
 * so a restore looks each one up rather than trusting array order, and a
 * provider the target build does not know is skipped by name instead of by
 * position. That is what lets a backup from a newer plMail — one with a
 * provider this build has never heard of — restore the rest of itself instead
 * of failing.
 *
 * **Absent means absent.** A provider with no row is not exported, and a
 * provider not in the document is not touched on import. An import is a restore
 * of what the backup holds, never a mirror: deleting rows the file happens not
 * to mention would make "restore my Firebase key" a way to lose every
 * integration.
 */
final readonly class ConfigBackupDatabase
{
    public const string FCM_CONFIG = 'fcmConfig';

    public const string MAIL_PROVIDERS = 'mailProviders';

    public const string INTEGRATION_PROVIDERS = 'integrationProviders';

    /**
     * The assistant configuration — Admin → AI.
     *
     * Added late, and the gap it closes was the largest in the feature. The
     * per-user half of the AI settings (AiPreferences) had been carried since
     * the day it shipped; the instance-level half it depends on had not. A
     * restore therefore brought back everyone's assistant preferences pointing
     * at a model host that no longer existed, with the reverse-proxy token —
     * typed once and held in plaintext nowhere else — gone for good, and every
     * prompt an administrator had rewritten silently back to the shipped text.
     */
    public const string AI_SETTINGS = 'aiSettings';

    /** The chosen log level — Admin → Logs. */
    public const string LOG_SETTINGS = 'logSettings';

    /**
     * The update channel — Admin → Updates. The channel only: what the last
     * check found is this installation's own record, and would be wrong about
     * any other.
     */
    public const string UPDATE_SETTINGS = 'updateSettings';

    /**
     * The sign-in provider — Admin → SSO. The provider only: which account is
     * linked to which subject is not here, because a subject means something
     * to one issuer and a restore that carried the links would be asserting
     * them on an install whose provider it has not seen. Each account links
     * again by address on its next sign-in.
     */
    public const string OIDC_CONFIG = 'oidcConfig';

    /**
     * The servers plMail may reach on a private network — Admin → Integrations
     * (#564). Keyed by host like the providers by name, so a restore adds the
     * hosts the file names and leaves any other this install allowed alone.
     */
    public const string TRUSTED_HOSTS = 'trustedHosts';

    /** How many mail jobs run at once — Admin → Performance (#610). */
    public const string WORKER_SETTINGS = 'workerSettings';

    /**
     * Whether sender pictures may be looked up on the internet, and whether
     * this server answers Libravatar requests — Admin → Sender pictures (#639,
     * #642). The switches only: the pictures themselves are a cache of public
     * data, found again by the first refresh.
     */
    public const string SENDER_PICTURE_SETTINGS = 'senderPictureSettings';
    public const string DEFAULT_LOOK = 'defaultLook';

    /**
     * The switches in the headings of Administration — team features and
     * developer tools (#595). Carried so that the groups below come back
     * meaning what they meant: restored onto an install with team features
     * off, they would be there and count for nothing.
     */
    public const string INSTANCE_FEATURES = 'instanceFeatures';

    /**
     * The sender of plMail's own mail — Admin → System mail (#97): the
     * mailbox by its owner's address and its own, and the address it sends
     * from, since ids mean nothing on another install. One row, but restored
     * after the users and their mailboxes, which it names; a mailbox this
     * install does not have leaves no sender.
     */
    public const string SYSTEM_MAIL = 'systemMail';

    /**
     * The groups — Admin → Team → Groups (#979). Keyed by name like the trusted
     * hosts by host, members by address, since ids mean nothing on another
     * install. Restored after the users, so somebody the same file brings back
     * can be put in their groups.
     */
    public const string GROUPS = 'groups';

    /**
     * The policies — Admin → Team → Policies (#596). One entry per stored
     * value, keyed `<policy>:everyone`, `<policy>:group:<name>` or
     * `<policy>:user:<address>`, since ids mean nothing on another install.
     * Restored after the groups and users the overrides belong to.
     */
    public const string POLICIES = 'policies';

    /**
     * The organisation templates — Admin → Team → Templates & signatures
     * (#1059). Keyed `everyone|<name>` or `group:<group name>|<name>`, since
     * ids mean nothing on another install; a second template of the same name
     * for the same audience gets ` #2` and so on in the key, never in the name.
     * Restored after the groups.
     */
    public const string ORGANISATION_TEMPLATES = 'organisationTemplates';

    /**
     * The signature presets — Admin → Team → Templates & signatures (#1060).
     * Keyed `everyone` or `group:<group name>`. Restored after the groups.
     */
    public const string SIGNATURE_PRESETS = 'signaturePresets';

    /**
     * Who besides its owner may reach a mailbox — Admin → Team → Mailboxes
     * (#597). One entry per access row, keyed
     * `<owner address>|<mailbox address>|user:<address>` or
     * `…|group:<name>`, since ids mean nothing on another install. Restored
     * after the users, their mailboxes and the groups the rows name.
     */
    public const string MAILBOX_ACCESS = 'mailboxAccess';

    /**
     * Each member's own settings for a mailbox shared with them (#1000): name,
     * colour, order, hidden, and which of their inboxes lists it — by its
     * place among their inboxes. Keyed as MAILBOX_ACCESS with `user:` always,
     * since only a person keeps settings; restored after the access rows.
     */
    public const string SHARED_MAILBOX_PREFERENCES = 'sharedMailboxPreferences';

    /**
     * Shared mailbox keys (#1032), keyed `<owner address>|<mailbox
     * address>|<fingerprint>`: the key, locked by a token nobody here can
     * read, and each holder's copy of that token by their address and the
     * fingerprint of the receiving key it is wrapped to. Restored after the
     * users, whose keyrings carry the receiving keys, and the access rows.
     */
    public const string MAILBOX_KEYS = 'mailboxKeys';

    /**
     * Organisation sign-ins — Admin → Team → Organisation sign-ins (#1083),
     * keyed by name, secrets included as every other credential here is.
     * Restored before the users, whose accounts name them.
     */
    public const string ORGANISATION_SIGN_INS = 'organisationSignIns';

    /**
     * Every key the section carries.
     *
     * Exists so {@see \App\Tests\Service\Backup\ConfigBackupCompletenessTest}
     * can compare this list against the tables an administrator actually
     * configures, rather than against itself.
     *
     * @var list<string>
     */
    public const array SECTION_KEYS = [
        self::FCM_CONFIG,
        self::MAIL_PROVIDERS,
        self::INTEGRATION_PROVIDERS,
        self::AI_SETTINGS,
        self::LOG_SETTINGS,
        self::UPDATE_SETTINGS,
        self::OIDC_CONFIG,
        self::TRUSTED_HOSTS,
        self::WORKER_SETTINGS,
        self::SENDER_PICTURE_SETTINGS,
        self::DEFAULT_LOOK,
        self::INSTANCE_FEATURES,
        self::SYSTEM_MAIL,
        self::GROUPS,
        self::POLICIES,
        self::ORGANISATION_TEMPLATES,
        self::SIGNATURE_PRESETS,
        self::MAILBOX_ACCESS,
        self::SHARED_MAILBOX_PREFERENCES,
        self::MAILBOX_KEYS,
        self::ORGANISATION_SIGN_INS,
    ];

    public function __construct(
        private FcmConfigRepository                 $fcmConfigs,
        private MailProviderConfigRepository        $mailProviders,
        private IntegrationProviderConfigRepository $integrationProviders,
        private AiSettingsRepository                $aiSettings,
        private LogSettingsRepository               $logSettings,
        private UpdateCheckRepository               $updateChecks,
        private OidcConfigRepository                $oidcConfigs,
        private TrustedHostRepository               $trustedHosts,
        private WorkerSettingsRepository            $workerSettings,
        private SenderPictureSettingsRepository     $senderPictureSettings,
        private DefaultLookRepository               $defaultLooks,
        private InstanceFeaturesRepository          $instanceFeatures,
        private SystemMailSettingsRepository        $systemMail,
        private GroupRepository                     $groups,
        private PolicySettingRepository             $policySettings,
        private PolicyEditor                        $policyEditor,
        private UserRepository                      $users,
        private EntityManagerInterface              $entityManager,
        private AccountRepository                   $accounts,
        private AccountAccessRepository             $mailboxAccess,
        private SharedMailboxPreferenceRepository   $sharedPreferences,
        private UnifiedInboxRepository              $unifiedInboxes,
        private MailboxKeyRepository                $mailboxKeys,
        private MailboxKeyCopyRepository            $mailboxKeyCopies,
        private ReceivingKeyRepository              $receivingKeys,
        private MailTemplateRepository              $mailTemplates,
        private MailBodySanitizer                   $sanitizer,
        private SignaturePresetRepository           $signaturePresets,
        private SignaturePresets                    $presetEditor,
        private OrganisationSignInRepository        $organisationSignIns,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(): array
    {
        return [
            self::FCM_CONFIG            => $this->exportFcmConfig(),
            self::MAIL_PROVIDERS        => $this->exportMailProviders(),
            self::INTEGRATION_PROVIDERS => $this->exportIntegrationProviders(),
            self::AI_SETTINGS           => $this->exportAiSettings(),
            self::LOG_SETTINGS          => $this->exportLogSettings(),
            self::UPDATE_SETTINGS       => $this->exportUpdateSettings(),
            self::OIDC_CONFIG           => $this->exportOidcConfig(),
            self::TRUSTED_HOSTS         => $this->exportTrustedHosts(),
            self::WORKER_SETTINGS       => $this->exportWorkerSettings(),
            self::SENDER_PICTURE_SETTINGS => $this->exportSenderPictureSettings(),
            self::DEFAULT_LOOK          => $this->exportDefaultLook(),
            self::INSTANCE_FEATURES     => $this->exportInstanceFeatures(),
            self::SYSTEM_MAIL           => $this->exportSystemMail(),
            self::GROUPS                => $this->exportGroups(),
            self::POLICIES              => $this->exportPolicies(),
            self::ORGANISATION_TEMPLATES => $this->exportOrganisationTemplates(),
            self::SIGNATURE_PRESETS     => $this->exportSignaturePresets(),
            self::MAILBOX_ACCESS        => $this->exportMailboxAccess(),
            self::SHARED_MAILBOX_PREFERENCES => $this->exportSharedMailboxPreferences(),
            self::MAILBOX_KEYS          => $this->exportMailboxKeys(),
            self::ORGANISATION_SIGN_INS => $this->exportOrganisationSignIns(),
        ];
    }

    /**
     * The same shape the export produces, read back from the live rows, so the
     * review can compare two arrays rather than an array against an entity
     * graph.
     *
     * One method for both directions rather than a comparer per table: "is this
     * row already what the backup says" is one question, and answering it three
     * times in three shapes is how a review comes to claim a change it will not
     * make.
     *
     * @return array<string, mixed>
     */
    public function current(): array
    {
        return $this->export();
    }

    /**
     * @param array<string, mixed> $fcm
     */
    public function restoreFcmConfig(array $fcm): void
    {
        $config = $this->fcmConfigs->current() ?? new FcmConfig();

        $config->restore(
            $this->string($fcm, 'serviceAccountJson'),
            $this->string($fcm, 'projectId'),
            $this->string($fcm, 'applicationId'),
            $this->string($fcm, 'apiKey'),
            $this->string($fcm, 'senderId'),
            $this->string($fcm, 'androidPackage'),
            true === ($fcm['isEnabled'] ?? false),
        );

        if (null === $config->id) {
            $this->entityManager->persist($config);
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreMailProvider(MailProvider $provider, array $values): void
    {
        $config = $this->mailProviders->findOneByProvider($provider);

        if (null === $config) {
            $config = new MailProviderConfig($provider);
            $this->entityManager->persist($config);
        }

        $config->clientId              = $this->string($values, 'clientId');
        $config->clientSecret          = $this->string($values, 'clientSecret');
        $config->pushVerificationToken = $this->string($values, 'pushVerificationToken');
        $config->settings              = $this->settings($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreIntegrationProvider(Provider $provider, array $values): void
    {
        $config = $this->integrationProviders->findOneByProvider($provider);

        if (null === $config) {
            $config = new IntegrationProviderConfig($provider);
            $this->entityManager->persist($config);
        }

        $config->isEnabled    = true === ($values['isEnabled'] ?? false);
        $config->baseUrl      = $this->string($values, 'baseUrl');
        $config->clientId     = $this->string($values, 'clientId');
        $config->clientSecret = $this->string($values, 'clientSecret');
        $config->settings     = $this->settings($values);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    /**
     * The assistant configuration, or null when nobody has set one up.
     *
     * Null rather than an empty shape, and it matters here more than elsewhere:
     * a row that does not exist and a row switched off are different states,
     * and AiSettings treats "off with nothing configured" as legitimately
     * silent. Exporting a hollow row would restore an install into the second
     * state while its operator believed the first.
     *
     * `apiToken` is read through the entity so the decrypting hook has run —
     * the same reason exportFcmConfig() reads serviceAccountJson that way, and
     * the same consequence: it is plaintext inside the sealed envelope, which
     * is what makes a restore onto a host with a different APP_ENCRYPTION_KEY
     * work at all.
     *
     * @return array<string, mixed>|null
     */
    private function exportAiSettings(): ?array
    {
        $settings = $this->aiSettings->current();

        if (null === $settings) {
            return null;
        }

        $prompts = [];

        // Only the slots somebody has actually rewritten. An untouched slot is
        // absent rather than null, so a restore leaves the shipped wording in
        // place instead of pinning today's default into the file forever — the
        // wording changes between releases, and a backup should not freeze it.
        foreach (PromptSlot::cases() as $slot) {
            $text = $settings->prompts->of($slot);

            if (null !== $text && '' !== $text) {
                $prompts[$slot->value] = $text;
            }
        }

        return [
            'isEnabled'             => $settings->isEnabled,
            'provider'              => $settings->provider->value,
            'baseUrl'               => $settings->baseUrl,
            'apiToken'              => $settings->apiToken,
            // By name, in plaintext, for the reason apiToken is: the envelope
            // is what is sealed, and a restore onto another encryption key has
            // to be able to read it.
            'headers'               => ConnectionHeaders::decode($settings->headers),
            'chatModel'             => $settings->chatModel,
            'chatKeepAlive'         => $settings->chatKeepAlive,
            'embeddingOwnConnection' => $settings->embeddingOwnConnection,
            'embeddingProvider'     => $settings->embeddingProvider->value,
            'embeddingBaseUrl'      => $settings->embeddingBaseUrl,
            'embeddingApiToken'     => $settings->embeddingApiToken,
            'embeddingHeaders'      => ConnectionHeaders::decode($settings->embeddingHeaders),
            'embeddingModel'        => $settings->embeddingModel,
            'embeddingKeepAlive'    => $settings->embeddingKeepAlive,
            'embeddingDimensions'   => $settings->embeddingDimensions,
            'searchEnabled'         => $settings->searchEnabled,
            'categorisationEnabled' => $settings->categorisationEnabled,
            'holdUntilClassified'   => $settings->holdUntilClassified,
            'holdMaxSeconds'        => $settings->holdMaxSeconds,
            'categoriseBacklogDays' => $settings->categoriseBacklogDays,
            'writingHelpEnabled'    => $settings->writingHelpEnabled,
            'summaryEnabled'        => $settings->summaryEnabled,
            'contactHelpEnabled'    => $settings->contactHelpEnabled,
            'translationEnabled'    => $settings->translationEnabled,
            'prompts'               => $prompts,
        ];
    }

    /**
     * The chosen log level, or null when the install is following the
     * environment.
     *
     * Null is exported as null and never as the resolved env value. Writing the
     * effective level would turn an install that follows APP_DB_LOG_LEVEL into
     * one that has been pinned — quietly, and on the next restore rather than
     * on the one that made the mistake.
     *
     * @return array<string, mixed>|null
     */
    private function exportLogSettings(): ?array
    {
        $settings = $this->logSettings->current();

        if (null === $settings) {
            return null;
        }

        return ['minimumLevel' => $settings->minimumLevel];
    }

    /**
     * Extra headers out of a backup, as the column holds them.
     *
     * Through ConnectionHeaders both ways, because this is the one writer that
     * is not the form: a file can carry a name or a value the form would have
     * refused, and decode() drops exactly those. Absent, or not a list of
     * pairs, means none — every backup taken before this existed.
     */
    private static function headers(mixed $value): ?string
    {
        if (false === is_array($value)) {
            return null;
        }

        return ConnectionHeaders::encode(ConnectionHeaders::decode((string) json_encode($value)));
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreAiSettings(array $values): void
    {
        $settings = $this->aiSettings->current() ?? new AiSettings();

        $settings->isEnabled             = true === ($values['isEnabled'] ?? false);
        // Absent from every backup taken before there was a choice, and absent
        // means Ollama: it is what those installations were talking to. An
        // unknown value means the same rather than a failed restore — a file
        // from a later release naming a dialect this one has not heard of.
        $settings->provider              = AiProvider::tryFrom((string) ($values['provider'] ?? '')) ?? AiProvider::Ollama;
        $settings->baseUrl               = $this->string($values, 'baseUrl');
        $settings->apiToken              = $this->string($values, 'apiToken');
        $settings->headers               = self::headers($values['headers'] ?? null);
        $settings->chatModel             = $this->string($values, 'chatModel');
        // Absent from every backup taken before search could have a host of
        // its own, and absent has to mean "it does not": the switch off, and
        // the four fields behind it empty.
        $settings->embeddingOwnConnection = true === ($values['embeddingOwnConnection'] ?? false);
        $settings->embeddingProvider     = AiProvider::tryFrom((string) ($values['embeddingProvider'] ?? '')) ?? AiProvider::Ollama;
        $settings->embeddingBaseUrl      = $this->string($values, 'embeddingBaseUrl');
        $settings->embeddingApiToken     = $this->string($values, 'embeddingApiToken');
        $settings->embeddingHeaders      = self::headers($values['embeddingHeaders'] ?? null);
        $settings->embeddingModel        = $this->string($values, 'embeddingModel');
        // Through KeepAlive::normalised() rather than string() alone, because
        // this is the one writer that is not the form. A file can carry
        // whitespace where the form's constraint would have refused it, and a
        // column holding "  " shows an administrator a value they cannot save
        // again. Absent from an older backup means null, which is the
        // host's-own-default state and the right answer for a file written
        // before this setting existed.
        $settings->chatKeepAlive         = KeepAlive::normalised($this->string($values, 'chatKeepAlive'));
        $settings->embeddingKeepAlive    = KeepAlive::normalised($this->string($values, 'embeddingKeepAlive'));
        $settings->embeddingDimensions   = is_int($values['embeddingDimensions'] ?? null) ? $values['embeddingDimensions'] : null;
        $settings->searchEnabled         = true === ($values['searchEnabled'] ?? false);
        $settings->categorisationEnabled = true === ($values['categorisationEnabled'] ?? false);
        // Absent from every backup taken before these existed, and absent has
        // to mean the default rather than "off" — a restore must not be the
        // thing that quietly switches a behaviour off.
        $settings->holdUntilClassified   = false !== ($values['holdUntilClassified'] ?? true);
        $settings->holdMaxSeconds        = is_int($values['holdMaxSeconds'] ?? null) ? $values['holdMaxSeconds'] : AiSettings::DEFAULT_HOLD_MAX_SECONDS;
        // The same rule, and it has teeth here: an older backup restored as 0
        // would switch the age limit off, and the first catch-up after the
        // restore would set off down the whole history. Out-of-range values
        // are left for AiSettings::bulkSortCutoff() to clamp.
        $settings->categoriseBacklogDays = is_int($values['categoriseBacklogDays'] ?? null) ? $values['categoriseBacklogDays'] : AiSettings::DEFAULT_CATEGORISE_BACKLOG_DAYS;
        $settings->writingHelpEnabled    = true === ($values['writingHelpEnabled'] ?? false);
        $settings->summaryEnabled        = true === ($values['summaryEnabled'] ?? false);
        $settings->contactHelpEnabled    = true === ($values['contactHelpEnabled'] ?? false);
        $settings->translationEnabled    = true === ($values['translationEnabled'] ?? false);

        $prompts = $values['prompts'] ?? [];

        // Every slot is written, including the ones the file does not mention,
        // and that is deliberate: put() with null clears an override. A restore
        // has to be able to say "this install had no custom summary prompt",
        // which a loop over only the present keys could never express.
        foreach (PromptSlot::cases() as $slot) {
            $text = is_array($prompts) ? ($prompts[$slot->value] ?? null) : null;

            $settings->prompts->put($slot, is_string($text) && '' !== $text ? $text : null);
        }

        if (null === $settings->id) {
            $this->entityManager->persist($settings);
        }
    }

    /**
     * The chosen update channel, or null when the installation follows its
     * build. Null is exported as null for the reason exportLogSettings()
     * gives: writing the channel the build implies would pin an installation
     * that was following it.
     *
     * @return array<string, mixed>|null
     */
    private function exportUpdateSettings(): ?array
    {
        $check = $this->updateChecks->current();

        if (null === $check) {
            return null;
        }

        return ['channel' => $check->channel?->value];
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreUpdateSettings(array $values): void
    {
        $check = $this->updateChecks->currentOrNew();

        // A value this build does not know is "follow the build" rather than an
        // error: a backup from a newer plMail may name a channel this one lacks.
        $check->channel = UpdateChannel::tryFrom((string) $this->string($values, 'channel'));

        if (null === $check->id) {
            $this->entityManager->persist($check);
        }
    }

    /**
     * Null is exported as null for the reason exportLogSettings() gives: an
     * install that follows the default keeps following it after a restore.
     *
     * @return array<string, mixed>|null
     */
    private function exportWorkerSettings(): ?array
    {
        $settings = $this->workerSettings->current();

        if (null === $settings) {
            return null;
        }

        return ['mailConcurrency' => $settings->mailConcurrency];
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreWorkerSettings(array $values): void
    {
        $settings = $this->workerSettings->currentOrNew();
        $chosen   = $values['mailConcurrency'] ?? null;

        // Clamped like the form clamps it: a file is the one writer that is
        // not the form, and a number this build does not allow is the nearest
        // one it does.
        $settings->mailConcurrency = true === is_int($chosen) ? WorkerSettingsRepository::clamp($chosen) : null;

        if (null === $settings->id) {
            $this->entityManager->persist($settings);
        }
    }

    /**
     * Without the picture, which is a file in the storage volume, as a
     * person's own background is.
     *
     * @return array<string, mixed>|null
     */
    private function exportDefaultLook(): ?array
    {
        $look = $this->defaultLooks->current();

        return null === $look ? null : [
            'appearance'  => $look->appearance,
            'messageList' => $look->messageList,
            'customCss'   => $look->customCss,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreDefaultLook(array $values): void
    {
        $look = $this->defaultLooks->currentOrNew();
        $css  = $this->string($values, 'customCss');

        // Through applyArray() and back, so that a value it would refuse is
        // refused by the restore and not by the next account to be made.
        $look->appearance  = true === is_array($values['appearance'] ?? null)
            ? new Appearance()->applyArray($values['appearance'])->toArray()
            : null;
        $look->messageList = true === is_array($values['messageList'] ?? null)
            ? new MessageList()->applyArray($values['messageList'])->toArray()
            : null;
        $look->customCss   = null === CustomCss::problem($css) ? $css : null;
        // The picture here now belongs to the look this one replaces.
        $look->backgroundFile = null;

        if (null === $look->id) {
            $this->entityManager->persist($look);
        }
    }

    /** @return array<string, mixed>|null */
    private function exportSenderPictureSettings(): ?array
    {
        $settings = $this->senderPictureSettings->current();

        return null === $settings ? null : [
            'lookupsEnabled'    => $settings->lookupsEnabled,
            'libravatarEnabled' => $settings->libravatarEnabled,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreSenderPictureSettings(array $values): void
    {
        $settings = $this->senderPictureSettings->currentOrNew();

        // Only a stored true is on: a restore must never be what starts this
        // server making requests to strangers, unless the backup says it did.
        $settings->lookupsEnabled    = true === ($values['lookupsEnabled'] ?? false);
        $settings->libravatarEnabled = true === ($values['libravatarEnabled'] ?? false);

        if (null === $settings->id) {
            $this->entityManager->persist($settings);
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreLogSettings(array $values): void
    {
        $settings = $this->logSettings->currentOrNew();

        $settings->minimumLevel = $this->string($values, 'minimumLevel');

        if (null === $settings->id) {
            $this->entityManager->persist($settings);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function exportOidcConfig(): ?array
    {
        $config = $this->oidcConfigs->current();

        if (null === $config) {
            return null;
        }

        return [
            'issuer'               => $config->issuer,
            'clientId'             => $config->clientId,
            'clientSecret'         => $config->clientSecret,
            'buttonLabel'          => $config->buttonLabel,
            'scopes'               => $config->scopes,
            'autoCreate'           => $config->autoCreate,
            'requireVerifiedEmail' => $config->requireVerifiedEmail,
            'groupsClaim'          => $config->groupsClaim,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreOidcConfig(array $values): void
    {
        $config = $this->oidcConfigs->current() ?? new OidcConfig();

        // While "Single sign-on only" is in force here, the provider is left
        // exactly as it is. Restoring over it switched the flag off (below)
        // and could swap or clear the provider, so an administrator's session
        // alone, through a backup file, reopened the password form that only
        // `app:sso:allow-password-login` is meant to reopen
        // (docs/internals/security-model.md). Run that command first to
        // restore a different provider.
        if (true === $config->passwordLoginDisabled) {
            return;
        }

        $config->issuer       = $this->string($values, 'issuer');
        $config->clientId     = $this->string($values, 'clientId');
        $config->clientSecret = $this->string($values, 'clientSecret');
        $config->buttonLabel  = $this->string($values, 'buttonLabel');
        $config->scopes       = $this->string($values, 'scopes');
        $config->autoCreate   = true === ($values['autoCreate'] ?? false);
        // Off only when the backup says so in as many words: a document that
        // lost the key must not come back with the check switched off.
        $config->requireVerifiedEmail = false !== ($values['requireVerifiedEmail'] ?? true);
        $config->groupsClaim          = $this->string($values, 'groupsClaim');
        // "Single sign-on only" is deliberately not in the backup, and is switched
        // off here. The account links it depends on (who has signed in through
        // the provider) are not restored, so bringing it back would shut a
        // freshly restored install out of its own password form. An
        // administrator ticks it again once they have signed in through the
        // provider.
        $config->passwordLoginDisabled = false;

        if (null === $config->id) {
            $this->entityManager->persist($config);
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreInstanceFeatures(array $values): void
    {
        $features = $this->instanceFeatures->currentOrNew();

        $features->teamFeatures   = true === ($values['teamFeatures'] ?? false);
        $features->developerTools = true === ($values['developerTools'] ?? false);

        if (null === $features->id) {
            $this->entityManager->persist($features);
        }
    }

    /**
     * One group, matched by name whatever its case.
     *
     * Members are added, never taken away — the rule the rest of a restore
     * keeps: a restore brings back what the file holds and leaves alone what
     * it does not mention. Somebody named in the file whom this install does
     * not have (and the same file did not bring back) is skipped.
     *
     * @param array<string, mixed> $values
     */
    public function restoreGroup(string $name, array $values): void
    {
        $group = $this->groups->findOneByNameIgnoringCase($name);

        if (null === $group) {
            $group = new Group($name);
            $this->entityManager->persist($group);
        }

        $group->ssoValue = $this->string($values, 'ssoValue');

        $members = $values['members'] ?? [];

        foreach (is_array($members) ? $members : [] as $email) {
            if (false === is_string($email) || '' === $email) {
                continue;
            }

            $matches = $this->users->findUndeletedByEmailIgnoringCase($email);

            if (1 === count($matches)) {
                $group->addMember($matches[0]);
            }
        }
    }

    /**
     * One policy value, for the owner its key names. An owner this install does
     * not have — a group or person neither here nor brought back by the same
     * file — is skipped, as a group member is; so is a value this build does
     * not accept for the policy.
     *
     * @param array<string, mixed> $values
     */
    public function restorePolicy(string $entry, array $values): void
    {
        $parsed = self::parsePolicyEntry($entry);
        $value  = $values['value'] ?? null;

        if (null === $parsed || false === is_string($value)) {
            return;
        }

        [$key, $kind, $name] = $parsed;

        $group = null;
        $user  = null;

        if ('group' === $kind) {
            $group = $this->groups->findOneByNameIgnoringCase($name);

            if (null === $group) {
                return;
            }
        }

        if ('user' === $kind) {
            $matches = $this->users->findUndeletedByEmailIgnoringCase($name);

            if (1 !== count($matches)) {
                return;
            }

            $user = $matches[0];
        }

        try {
            $this->policyEditor->set($key, $value, $group, $user);
        } catch (InvalidArgumentException) {
            return;
        }
    }

    /**
     * One organisation template (#1059): the one of that name for the same
     * audience is overwritten, or a new one made. A group this install does
     * not have leaves it out. The body is sanitised again, as every stored
     * body is on its way in.
     *
     * @param array<string, mixed> $values
     */
    public function restoreOrganisationTemplate(string $entry, array $values): void
    {
        $audience = self::parseOrganisationTemplateEntry($entry);
        $name     = mb_substr(trim((string) $this->string($values, 'name')), 0, 255);

        if (null === $audience || '' === $name) {
            return;
        }

        $group = null;

        if (null !== $audience[1]) {
            $group = $this->groups->findOneByNameIgnoringCase($audience[1]);

            if (null === $group) {
                return;
            }
        }

        $template = null;

        foreach ($this->mailTemplates->findOrganisation() as $candidate) {
            if ($candidate->group === $group && $candidate->everyone === (null === $group) && $candidate->name === $name) {
                $template = $candidate;

                break;
            }
        }

        if (null === $template) {
            $template = new MailTemplate();
            $this->entityManager->persist($template);
        }

        $subject = mb_substr(trim((string) $this->string($values, 'subject')), 0, 255);

        $template->usr      = null;
        $template->group    = $group;
        $template->everyone = null === $group;
        $template->name     = $name;
        $template->subject  = '' === $subject ? null : $subject;
        $template->body     = $this->sanitizer->sanitizeFragment((string) $this->string($values, 'body'));
    }

    /**
     * One signature preset (#1060). A group this install does not have leaves
     * it out; the body is sanitised again on its way in.
     *
     * @param array<string, mixed> $values
     */
    public function restoreSignaturePreset(string $entry, array $values): void
    {
        $group = null;

        if ('everyone' !== $entry) {
            if (false === str_starts_with($entry, 'group:')) {
                return;
            }

            $group = $this->groups->findOneByNameIgnoringCase(substr($entry, 6));

            if (null === $group) {
                return;
            }
        }

        $this->presetEditor->save($group, $this->sanitizer->sanitizeFragment((string) $this->string($values, 'body')));
    }

    /**
     * The audience of an organisation template entry: `everyone|…` →
     * ['everyone', null], `group:<name>|…` → ['group', name], else null.
     *
     * @return array{0: 'everyone'|'group', 1: string|null}|null
     */
    public static function parseOrganisationTemplateEntry(string $entry): ?array
    {
        $bar = strpos($entry, '|');

        if (false === $bar || $bar === strlen($entry) - 1) {
            return null;
        }

        $audience = substr($entry, 0, $bar);

        if ('everyone' === $audience) {
            return ['everyone', null];
        }

        if (true === str_starts_with($audience, 'group:') && '' !== trim(substr($audience, 6))) {
            return ['group', substr($audience, 6)];
        }

        return null;
    }

    /**
     * One access row. A mailbox, person or group this install does not have is
     * skipped, as a policy for one is; so is a right this build does not know.
     *
     * @param array<string, mixed> $values
     */
    public function restoreMailboxAccess(string $entry, array $values): void
    {
        $parsed = self::parseMailboxAccessEntry($entry);
        $mail   = MailRight::tryFrom((string) ($values['mail'] ?? ''));
        $send   = SendRight::tryFrom((string) ($values['send'] ?? ''));

        if (null === $parsed || null === $mail || null === $send) {
            return;
        }

        [$ownerEmail, $mailboxEmail, $kind, $name] = $parsed;

        $owners = $this->users->findOwnersByEmailIgnoringCase($ownerEmail);

        if (1 !== count($owners)) {
            return;
        }

        $account = $this->accounts->findOneBy(['usr' => $owners[0], 'email' => $mailboxEmail]);

        if (null === $account) {
            return;
        }

        if ('group' === $kind) {
            $group = $this->groups->findOneByNameIgnoringCase($name);

            if (null === $group) {
                return;
            }

            $row = $this->mailboxAccess->findOneForGroup($account, $group) ?? AccountAccess::forGroup($account, $group);
        } else {
            $members = $this->users->findUndeletedByEmailIgnoringCase($name);

            if (1 !== count($members) || $members[0] === $owners[0]) {
                return;
            }

            $row = $this->mailboxAccess->findOneForUser($account, $members[0]) ?? AccountAccess::forUser($account, $members[0]);
        }

        $addresses = $values['allowedAddresses'] ?? [];

        $row->mailRight        = $mail;
        $row->sendRight        = $send;
        $row->manage           = true === ($values['manage'] ?? false);
        $row->alwaysVisible    = true === ($values['alwaysVisible'] ?? false);
        $row->allowedAddresses = is_array($addresses) ? array_values(array_filter($addresses, 'is_string')) : [];

        // Shared, so its labels are its own (#1014). Its labels came back with
        // their owner already, and its folders' bindings come with the next
        // sync, which then files them under the mailbox's labels.
        $account->ownsLabels = true;

        $this->entityManager->persist($row);
    }

    /**
     * One member's settings for a mailbox shared with them (#1000). Skipped,
     * as an access row is, for a mailbox or person this install does not have;
     * an inbox place they no longer have puts it in none.
     *
     * @param array<string, mixed> $values
     */
    public function restoreSharedMailboxPreference(string $entry, array $values): void
    {
        $parsed = self::parseMailboxAccessEntry($entry);

        if (null === $parsed || 'user' !== $parsed[2]) {
            return;
        }

        [$ownerEmail, $mailboxEmail, , $memberEmail] = $parsed;

        $owners  = $this->users->findOwnersByEmailIgnoringCase($ownerEmail);
        $members = $this->users->findUndeletedByEmailIgnoringCase($memberEmail);

        if (1 !== count($owners) || 1 !== count($members) || $members[0] === $owners[0]) {
            return;
        }

        $account = $this->accounts->findOneBy(['usr' => $owners[0], 'email' => $mailboxEmail]);

        if (null === $account) {
            return;
        }

        $row = $this->sharedPreferences->findOneBy(['account' => $account, 'usr' => $members[0]]) ?? new SharedMailboxPreference($account, $members[0]);

        $nickname    = $values['nickname'] ?? null;
        $colorIndex  = $values['colorIndex'] ?? null;
        $customColor = $values['customColor'] ?? null;
        $place       = $values['inbox'] ?? null;
        $inboxes     = $this->unifiedInboxes->findForUserOrdered($members[0]);

        $row->hidden      = true === ($values['hidden'] ?? false);
        $row->nickname    = is_string($nickname) && '' !== trim($nickname) ? mb_substr(trim($nickname), 0, Account::NICKNAME_MAX_LENGTH) : null;
        $row->colorIndex  = is_int($colorIndex) && 0 <= $colorIndex && $colorIndex < SenderAvatarExtension::ACCOUNT_COLOURS ? $colorIndex : null;
        $row->customColor = is_string($customColor) && 1 === preg_match(Account::CUSTOM_COLOR_PATTERN, $customColor) ? strtolower($customColor) : null;
        $row->sortOrder   = is_int($values['sortOrder'] ?? null) ? $values['sortOrder'] : 0;
        $row->inbox       = is_int($place) && isset($inboxes[$place]) ? $inboxes[$place] : null;
        // Its labels in the merged list (#1347); a backup from before says on.
        $row->showLabels  = false !== ($values['showLabels'] ?? true);

        // Sending (#1004). The signature comes back as the account signatures
        // in the same backup do; both were sanitised when they were saved.
        $senderName      = $values['senderName'] ?? null;
        $signature       = $values['signature'] ?? null;
        $row->senderName = is_string($senderName) && '' !== trim($senderName) ? mb_substr(trim($senderName), 0, 100) : null;
        $row->signature  = is_string($signature) && '' !== trim($signature) ? $signature : null;

        $this->entityManager->persist($row);
    }

    /**
     * One shared mailbox key with the copies of its token. A mailbox this
     * install does not have is skipped; so is a copy for a person, or a
     * receiving key, it does not have — an admin hands that one over again.
     *
     * @param array<string, mixed> $values
     */
    public function restoreMailboxKey(string $entry, array $values): void
    {
        $parts = explode('|', $entry);

        if (3 !== count($parts)) {
            return;
        }

        [$ownerEmail, $mailboxEmail, $fingerprint] = $parts;

        $owners     = $this->users->findOwnersByEmailIgnoringCase($ownerEmail);
        $origin     = MailboxKeyOrigin::tryFrom((string) ($values['origin'] ?? ''));
        $status     = MailboxKeyStatus::tryFrom((string) ($values['status'] ?? ''));
        $publicKey  = $values['publicKey'] ?? null;
        $privateKey = $values['privateKey'] ?? null;

        if (1 !== count($owners) || null === $origin || null === $status || false === is_string($publicKey) || false === is_string($privateKey)) {
            return;
        }

        $account = $this->accounts->findOneBy(['usr' => $owners[0], 'email' => $mailboxEmail]);

        if (null === $account) {
            return;
        }

        $key = $this->mailboxKeys->findOneBy(['account' => $account, 'fingerprint' => strtolower($fingerprint)]);

        if (null === $key) {
            $expiresAt   = $values['expiresAt'] ?? null;
            $revocation  = $values['revocationCertificate'] ?? null;
            $createdBy   = is_string($values['createdBy'] ?? null) ? $this->users->findUndeletedByEmailIgnoringCase($values['createdBy']) : [];

            $key = new MailboxKey(
                $account,
                $fingerprint,
                $publicKey,
                $privateKey,
                $origin,
                is_string($expiresAt) ? (DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $expiresAt) ?: null) : null,
                is_string($revocation) ? $revocation : null,
                1 === count($createdBy) ? $createdBy[0] : null,
            );
            $this->entityManager->persist($key);
        }

        $key->restoreStatus($status);

        foreach (is_array($values['copies'] ?? null) ? $values['copies'] : [] as $copy) {
            $holder    = is_array($copy) && is_string($copy['holder'] ?? null) ? $this->users->findUndeletedByEmailIgnoringCase($copy['holder']) : [];
            $receiving = 1 === count($holder) && is_string($copy['receivingKey'] ?? null)
                ? $this->receivingKeys->findOneForUserByFingerprint($holder[0], $copy['receivingKey'])
                : null;

            if (null === $receiving || false === is_string($copy['wrapped'] ?? null)) {
                continue;
            }

            $existing = null === $key->id ? null : $this->mailboxKeyCopies->findOneFor($key, $holder[0]);

            null === $existing
                ? $this->entityManager->persist(new MailboxKeyCopy($key, $receiving, $copy['wrapped'], null))
                : $existing->rewrap($receiving, $copy['wrapped'], null);
        }
    }

    /**
     * The owner's address, the mailbox's address, member kind and member name
     * an access entry key carries, or null for one this build cannot read.
     *
     * @return array{string, string, 'user'|'group', string}|null
     */
    public static function parseMailboxAccessEntry(string $entry): ?array
    {
        $parts = explode('|', $entry, 3);

        if (3 !== count($parts) || '' === trim($parts[0]) || '' === trim($parts[1])) {
            return null;
        }

        $member = explode(':', $parts[2], 2);
        $name   = trim($member[1] ?? '');

        if ('' === $name) {
            return null;
        }

        return match ($member[0]) {
            'user'  => [trim($parts[0]), trim($parts[1]), 'user', $name],
            'group' => [trim($parts[0]), trim($parts[1]), 'group', $name],
            default => null,
        };
    }

    /**
     * The policy, owner kind and owner name an entry key carries, or null for
     * one this build cannot read.
     *
     * @return array{PolicyKey, 'everyone'|'group'|'user', string}|null
     */
    public static function parsePolicyEntry(string $entry): ?array
    {
        $parts = explode(':', $entry, 3);
        $key   = PolicyKey::tryFrom($parts[0]);

        if (null === $key) {
            return null;
        }

        if ('everyone' === ($parts[1] ?? null) && 2 === count($parts)) {
            return [$key, 'everyone', ''];
        }

        $name = trim($parts[2] ?? '');

        if ('' === $name || false === $key->isOverridable()) {
            return null;
        }

        return match ($parts[1] ?? null) {
            'group' => [$key, 'group', $name],
            'user'  => [$key, 'user', $name],
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $values
     */
    public function restoreTrustedHost(string $host, array $values): void
    {
        $trusted = $this->trustedHosts->findOneByHost($host);

        if (null === $trusted) {
            $trusted = new TrustedHost($host);
            $this->entityManager->persist($trusted);
        }

        $trusted->allowHttp = true === ($values['allowHttp'] ?? false);
    }

    /**
     * @return array<string, bool>|null
     */
    /** @return array{owner: string, mailbox: string, address: string}|null */
    private function exportSystemMail(): ?array
    {
        $settings = $this->systemMail->current();
        $account  = $settings?->account;

        if (null === $account || null === $settings->address || null === $account->usr?->email || null === $account->email) {
            return null;
        }

        return [
            'owner'   => $account->usr->email,
            'mailbox' => $account->email,
            'address' => $settings->address,
        ];
    }

    /**
     * After the users and their mailboxes (ConfigBackupImporter). A mailbox
     * that is not here, or a file with no sender, leaves none: an install
     * that sent from a mailbox it no longer has must not keep a stale one.
     *
     * @param array<string, mixed> $values
     */
    public function restoreSystemMail(array $values): void
    {
        $settings = $this->systemMail->currentOrNew();
        $owners   = $this->users->findOwnersByEmailIgnoringCase((string) ($values['owner'] ?? ''));
        $account  = 1 === count($owners)
            ? $this->accounts->findOneBy(['usr' => $owners[0], 'email' => (string) ($values['mailbox'] ?? '')])
            : null;
        $address  = $values['address'] ?? null;

        $settings->account = $account;
        $settings->address = null !== $account && is_string($address) ? strtolower($address) : null;

        if (null === $settings->id) {
            $this->entityManager->persist($settings);
        }
    }

    private function exportInstanceFeatures(): ?array
    {
        $features = $this->instanceFeatures->current();

        if (null === $features) {
            return null;
        }

        return [
            'teamFeatures'   => $features->teamFeatures,
            'developerTools' => $features->developerTools,
        ];
    }

    /**
     * Sorted members, so that the same group read twice compares equal on the
     * review page.
     *
     * @return array<string, array<string, mixed>>
     */
    private function exportOrganisationSignIns(): array
    {
        $rows = [];

        foreach ($this->organisationSignIns->findAllOrdered() as $signIn) {
            $rows[$signIn->name] = [
                'provider'    => $signIn->provider->value,
                'tenant'      => $signIn->tenant,
                'clientId'    => $signIn->clientId,
                'secret'      => $signIn->secret,
                'collections' => $signIn->collections,
            ];
        }

        return $rows;
    }

    /**
     * One organisation sign-in (#1083). Flushed at once, because the accounts
     * restored after it find it by a query. A provider this build does not
     * know, or a sign-in under the name for another provider, is skipped.
     *
     * @param array<string, mixed> $values
     */
    public function restoreOrganisationSignIn(string $name, array $values): void
    {
        $provider = MailProvider::tryFrom((string) ($values['provider'] ?? ''));
        $secret   = $this->string($values, 'secret');

        if (null === $provider || null === $secret) {
            return;
        }

        $signIn = $this->organisationSignIns->findOneByName($name);

        if (null === $signIn) {
            $signIn = new OrganisationSignIn($provider, $name);
            $this->entityManager->persist($signIn);
        } elseif ($provider !== $signIn->provider) {
            return;
        }

        $signIn->tenant      = $this->string($values, 'tenant');
        $signIn->clientId    = (string) $this->string($values, 'clientId');
        $signIn->secret      = $secret;
        $signIn->collections = true === ($values['collections'] ?? false);

        $this->entityManager->flush();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportGroups(): array
    {
        $rows = [];

        foreach ($this->groups->findAllOrdered() as $group) {
            $emails = array_map(static fn ($user): string => (string) $user->email, $group->users());
            sort($emails);

            $rows[$group->name] = [
                'ssoValue' => $group->ssoValue,
                'members'  => $emails,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportMailboxAccess(): array
    {
        $rows = [];

        foreach ($this->mailboxAccess->findAllWithOwners() as $row) {
            $member = null !== $row->grp ? 'group:' . $row->grp->name : 'user:' . $row->usr?->email;

            $rows[$row->account->usr?->email . '|' . $row->account->email . '|' . $member] = [
                'mail'             => $row->mailRight->value,
                'send'             => $row->sendRight->value,
                'manage'           => $row->manage,
                'alwaysVisible'    => $row->alwaysVisible,
                'allowedAddresses' => $row->allowedAddresses,
            ];
        }

        ksort($rows);

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportMailboxKeys(): array
    {
        $keys   = $this->mailboxKeys->findAllWithAccounts();
        $copies = [];
        $rows   = [];

        foreach ($this->mailboxKeyCopies->findForKeys($keys) as $copy) {
            $copies[(int) $copy->mailboxKey->id][] = [
                'holder'       => $copy->usr->email,
                'receivingKey' => $copy->receivingKey->fingerprint,
                'wrapped'      => $copy->wrapped,
            ];
        }

        foreach ($keys as $key) {
            $rows[$key->account->usr?->email . '|' . $key->account->email . '|' . $key->fingerprint] = [
                'publicKey'             => $key->publicKey,
                'privateKey'            => $key->privateKey,
                'origin'                => $key->origin->value,
                'status'                => $key->status->value,
                'expiresAt'             => $key->expiresAt?->format(DateTimeInterface::ATOM),
                'revocationCertificate' => $key->revocationCertificate,
                'createdBy'             => $key->createdBy?->email,
                'copies'                => $copies[(int) $key->id] ?? [],
            ];
        }

        ksort($rows);

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportSharedMailboxPreferences(): array
    {
        $rows   = [];
        $places = [];

        foreach ($this->sharedPreferences->findAllWithOwners() as $row) {
            $member = $row->usr;
            $key    = (int) $member->id;

            $places[$key] ??= array_map(static fn ($inbox): int => (int) $inbox->id, $this->unifiedInboxes->findForUserOrdered($member));
            $place          = null === $row->inbox ? false : array_search((int) $row->inbox->id, $places[$key], true);

            $rows[$row->account->usr?->email . '|' . $row->account->email . '|user:' . $member->email] = [
                'hidden'      => $row->hidden,
                'nickname'    => $row->nickname,
                'colorIndex'  => $row->colorIndex,
                'customColor' => $row->customColor,
                'sortOrder'   => $row->sortOrder,
                'inbox'       => false === $place ? null : $place,
                'showLabels'  => $row->showLabels,
                'senderName'  => $row->senderName,
                'signature'   => $row->signature,
            ];
        }

        ksort($rows);

        return $rows;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function exportSignaturePresets(): array
    {
        $rows = [];

        foreach ($this->signaturePresets->findAllWithGroups() as $preset) {
            $rows[null === $preset->group ? 'everyone' : 'group:' . $preset->group->name] ??= ['body' => $preset->body];
        }

        ksort($rows);

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportOrganisationTemplates(): array
    {
        $rows = [];

        foreach ($this->mailTemplates->findOrganisation() as $template) {
            $base = (null === $template->group ? 'everyone' : 'group:' . $template->group->name) . '|' . $template->name;
            $key  = $base;

            for ($n = 2; true === isset($rows[$key]); ++$n) {
                $key = $base . ' #' . $n;
            }

            $rows[$key] = ['name' => $template->name, 'subject' => $template->subject ?? '', 'body' => $template->body];
        }

        ksort($rows);

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportPolicies(): array
    {
        $rows = [];

        foreach ($this->policySettings->findAllWithOwners() as $setting) {
            $owner = match (true) {
                null !== $setting->group => 'group:' . $setting->group->name,
                null !== $setting->usr   => 'user:' . $setting->usr->email,
                default                  => 'everyone',
            };

            $rows[$setting->key->value . ':' . $owner] = ['value' => $setting->value];
        }

        ksort($rows);

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportTrustedHosts(): array
    {
        $rows = [];

        foreach ($this->trustedHosts->findAllOrdered() as $trusted) {
            $rows[$trusted->host] = ['allowHttp' => $trusted->allowHttp];
        }

        return $rows;
    }

    private function exportFcmConfig(): ?array
    {
        $config = $this->fcmConfigs->current();

        if (null === $config) {
            return null;
        }

        return [
            'isEnabled' => $config->isEnabled,
            // Read through the entity, so the property hook that decrypts it
            // has run. This is the value that would otherwise be dead weight in
            // the file — see the class docblock.
            'serviceAccountJson' => $config->serviceAccountJson,
            'projectId'          => $config->projectId,
            // clientEmail is derived from the key on restore and is exported
            // only so a human reading a decrypted document can tell two
            // backups apart without parsing a 2 kB blob.
            'clientEmail'    => $config->clientEmail,
            'applicationId'  => $config->applicationId,
            'apiKey'         => $config->apiKey,
            'senderId'       => $config->senderId,
            'androidPackage' => $config->androidPackage,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportMailProviders(): array
    {
        $exported = [];

        foreach ($this->mailProviders->findAllIndexedByProvider() as $key => $config) {
            $exported[$key] = [
                'clientId'              => $config->clientId,
                'clientSecret'          => $config->clientSecret,
                'pushVerificationToken' => $config->pushVerificationToken,
                'settings'              => $config->settings,
            ];
        }

        return $exported;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function exportIntegrationProviders(): array
    {
        $exported = [];

        foreach ($this->integrationProviders->findAllIndexedByProvider() as $key => $config) {
            $exported[$key] = [
                'isEnabled'    => $config->isEnabled,
                'baseUrl'      => $config->baseUrl,
                'clientId'     => $config->clientId,
                'clientSecret' => $config->clientSecret,
                'settings'     => $config->settings,
            ];
        }

        return $exported;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function string(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function settings(array $values): array
    {
        $settings = $values['settings'] ?? null;

        return is_array($settings) ? $settings : [];
    }
}
