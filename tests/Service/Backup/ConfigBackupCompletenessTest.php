<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Calendar\BookingPage\BookingPageRepository;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Repository\Calendar\CalendarShareLink\CalendarShareLinkRepository;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Repository\User\ApiToken\ApiTokenRepository;
use App\Repository\Crypto\AddressKey\AddressKeyRepository;
use App\Repository\Crypto\ContactCertificate\ContactCertificateRepository;
use App\Repository\Crypto\ContactKey\ContactKeyRepository;
use App\Repository\Crypto\SmimeCertificate\SmimeCertificateRepository;
use App\Repository\Crypto\UserKeyCopy\UserKeyCopyRepository;
use App\Repository\Crypto\UserKey\UserKeyRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupUsers;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Embedded;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * The backup has to fail when it stops being complete, and it could not.
 *
 * A backup's characteristic defect is omission: not a wrong value written, but
 * a right value never written at all. Every guard this feature had pointed the
 * other way. The env test builds its expectation by calling the very constant
 * it is testing, so adding a variable and forgetting the inventory leaves it
 * green. The users test is fourteen assertArrayNotHasKey calls, which fail if
 * somebody ADDS a field and never if one goes missing. The document-version
 * assertion compares a constant against its own echo.
 *
 * So five user settings, two account settings and an entire admin-configured
 * table shipped over four months without one test going red, and a person
 * restoring an install got their signatures, their insight choices and their
 * whole AI configuration silently dropped — silently because a section that
 * does not exist produces no row on the review page to warn about.
 *
 * The tests here are the direction that was missing. None compares the
 * backup against itself: each compares it against the application, and fails
 * closed. Adding a setting or an admin-configured table is then a red suite
 * until somebody has decided whether it travels — a cheap decision, and the
 * only expensive part was never noticing it had to be made.
 *
 * They deliberately do not assert WHAT the decision should be. An exclusion is
 * as good an answer as an inclusion, as long as it is written down beside the
 * reason, which is why the excluded lists are maps of key to reason rather than
 * bare lists.
 */
final class ConfigBackupCompletenessTest extends TestCase
{
    /**
     * Every `User::SETTING_*` is carried, or excluded on the record.
     */
    public function testEveryUserSettingIsEitherCarriedOrExcludedWithAReason(): void
    {
        $this->assertEveryConstantIsAccountedFor(
            User::class,
            ConfigBackupUsers::USER_SETTINGS,
            ConfigBackupUsers::EXCLUDED_USER_SETTINGS,
            'ConfigBackupUsers::USER_SETTINGS',
        );
    }

    /**
     * Every `Account::SETTING_*`, likewise. This is the list that lost
     * `compose.signature` — on the instance the bug was found on, the only
     * account setting in use was the one the backup did not carry, so every
     * export it produced held an empty settings bag for every account.
     */
    public function testEveryAccountSettingIsEitherCarriedOrExcludedWithAReason(): void
    {
        $this->assertEveryConstantIsAccountedFor(
            Account::class,
            ConfigBackupUsers::ACCOUNT_SETTINGS,
            ConfigBackupUsers::EXCLUDED_ACCOUNT_SETTINGS,
            'ConfigBackupUsers::ACCOUNT_SETTINGS',
        );
    }

    /**
     * Every embeddable on the user travels, under its own property name.
     *
     * The third direction, added after `categorySorting` was found missing.
     * The two tests above watch the settings bag; an embeddable is the OTHER
     * place a person's preferences live, and nothing watched it. Appearance and
     * AiPreferences were carried because somebody remembered; CategorySorting
     * shipped three columns over two releases without being, and a restore put
     * everybody's inbox back the way it started.
     *
     * Discovered by reflection and not named, unlike the admin tables below,
     * because here there is no judgement to make: an `#[ORM\Embedded]` on User
     * is by construction something that person configured. Should one ever
     * appear that must stay behind, this is the test to give an excluded map,
     * with reasons, the way the two above have one.
     *
     * The exporter is built over stubs: exportUser() reads the embeddables off
     * the entity itself, and every repository it also consults answers "none"
     * for a user that was never persisted — which is the right answer.
     */
    public function testEveryUserEmbeddableIsCarried(): void
    {
        $exported = $this->exporter()->exportUser(new User());

        $embedded = array_filter(
            new ReflectionClass(User::class)->getProperties(),
            static fn (ReflectionProperty $property): bool => [] !== $property->getAttributes(Embedded::class),
        );

        self::assertNotEmpty($embedded, 'User declares no embeddables — has the mapping changed?');

        foreach ($embedded as $property) {
            self::assertIsArray(
                $exported[$property->getName()] ?? null,
                sprintf(
                    'User::$%s is an embeddable a person configures, and a config backup does not carry '
                    . 'it. Give it toArray()/applyArray() and a line each in ConfigBackupUsers::exportUser() '
                    . 'and ConfigBackupUserRestorer::createUser(), or a restore silently puts everybody '
                    . 'back on its defaults — which is how the category sorting was lost.',
                    $property->getName(),
                ),
            );
        }
    }

    /**
     * Everything a browser needs to derive the key a keyring hangs off
     * travels: the password's KDF salt and count, the root (phase 6e), and
     * the encryption passphrase's salt and count.
     *
     * Discovered by column name rather than listed, because the defect this
     * guards against is a fourth column of the same kind added next to these
     * and never carried — and its cost is not a missing preference but a
     * keyring, restored blob for blob, that no browser can open again. Each
     * column gets a value no other has, and the value has to be somewhere in
     * the exported document.
     */
    public function testEveryColumnAKeyringIsDerivedFromIsCarried(): void
    {
        $user = new User();
        $user->useClientDerivedPassword('a-hash', 'a2RmLXNhbHQta2RmLXNhbHQ=', 600001);
        $user->usePassphraseRoot('cGhyYXNlLXNhbHQtcGhyYXNl', 700001);

        $exported = json_encode($this->exporter()->exportUser($user), JSON_THROW_ON_ERROR);
        $columns  = 0;

        foreach (new ReflectionClass(User::class)->getProperties() as $property) {
            $column = $property->getAttributes(Column::class)[0] ?? null;
            $name   = $column?->getArguments()['name'] ?? null;

            if (false === is_string($name) || 1 !== preg_match('/^(kdf|passphrase|keyring)_/', $name)) {
                continue;
            }

            ++$columns;
            $value = $property->getValue($user);
            $value = $value instanceof \BackedEnum ? $value->value : $value;

            self::assertStringContainsString(
                json_encode($value, JSON_THROW_ON_ERROR),
                $exported,
                sprintf(
                    'User::$%s (%s) is part of how a keyring is opened, and a config backup does not carry it. '
                    . 'Export it in ConfigBackupUsers::exportUser() and restore it in ConfigBackupUserRestorer, '
                    . 'or a restored keyring is one nobody can open.',
                    $property->getName(),
                    $name,
                ),
            );
        }

        self::assertSame(5, $columns, 'the keyring columns on User changed — is the name pattern still right?');
    }

    /**
     * Every admin-configured singleton is in the database section.
     *
     * The section carried three keys and the install had five things an
     * administrator configures. `AiSettings` — the model host, both model
     * names, the reverse-proxy token, the feature flags and every rewritten
     * prompt — was simply not in it, and neither was the chosen log level.
     *
     * Named explicitly rather than discovered by scanning `src/Entity`, because
     * "is this a thing an administrator configures" is a judgement a reflection
     * pass cannot make: `ProcessHeartbeat` is a singleton too and belongs
     * nowhere near a backup. The judgement is cheap; making it is the point.
     * When a sixth admin form appears, add its table here and the test says
     * whether the backup learned about it.
     *
     * @return iterable<string, array{string}>
     */
    public static function adminConfiguredTables(): iterable
    {
        yield 'Firebase push credentials (Admin → Push)' => [ConfigBackupDatabase::FCM_CONFIG];
        yield 'mail provider registrations (Admin → Integrations)' => [ConfigBackupDatabase::MAIL_PROVIDERS];
        yield 'integration provider registrations (Admin → Integrations)' => [ConfigBackupDatabase::INTEGRATION_PROVIDERS];
        yield 'the assistant configuration (Admin → AI)' => [ConfigBackupDatabase::AI_SETTINGS];
        yield 'the chosen log level (Admin → Logs)' => [ConfigBackupDatabase::LOG_SETTINGS];
        yield 'the update channel (Admin → Updates)' => [ConfigBackupDatabase::UPDATE_SETTINGS];
        yield 'the sign-in provider (Admin → SSO)' => [ConfigBackupDatabase::OIDC_CONFIG];
        yield 'the servers on a private network (Admin → Integrations)' => [ConfigBackupDatabase::TRUSTED_HOSTS];
        yield 'how many mail jobs run at once (Admin → Performance)' => [ConfigBackupDatabase::WORKER_SETTINGS];
        yield 'whether sender pictures are looked up (Admin → Sender pictures)' => [ConfigBackupDatabase::SENDER_PICTURE_SETTINGS];
        yield 'the look new accounts start with (Admin → Default look)' => [ConfigBackupDatabase::DEFAULT_LOOK];
        yield 'the team and developer tools switches (Admin tree headings)' => [ConfigBackupDatabase::INSTANCE_FEATURES];
        yield 'the system mail sender (Admin → System mail)' => [ConfigBackupDatabase::SYSTEM_MAIL];
        yield 'the groups and their members (Admin → Team → Groups)' => [ConfigBackupDatabase::GROUPS];
        yield 'the policies and their overrides (Admin → Team → Policies)' => [ConfigBackupDatabase::POLICIES];
        yield 'the organisation templates (Admin → Team → Templates & signatures)' => [ConfigBackupDatabase::ORGANISATION_TEMPLATES];
        yield 'the signature presets (Admin → Team → Templates & signatures)' => [ConfigBackupDatabase::SIGNATURE_PRESETS];
        yield 'who may reach a shared mailbox (Admin → Team → Mailboxes)' => [ConfigBackupDatabase::MAILBOX_ACCESS];
        yield "each member's own settings for a shared mailbox (Settings → Accounts)" => [ConfigBackupDatabase::SHARED_MAILBOX_PREFERENCES];
        yield "a shared mailbox's key and who holds it (Admin → Team → Mailboxes)" => [ConfigBackupDatabase::MAILBOX_KEYS];
        yield 'the organisation sign-ins (Admin → Team → Organisation sign-ins)' => [ConfigBackupDatabase::ORGANISATION_SIGN_INS];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adminConfiguredTables')]
    public function testTheDatabaseSectionCarriesEveryAdminConfiguredTable(string $key): void
    {
        self::assertContains(
            $key,
            ConfigBackupDatabase::SECTION_KEYS,
            sprintf(
                'The database section does not carry "%s". An administrator configured it through a '
                . 'form, and a restore would silently bring the install up without it — silently, '
                . 'because a section that does not exist produces no row on the review page.',
                $key,
            ),
        );
    }

    /**
     * The exporter over stubs: exportUser() reads the user off the entity, and
     * every repository it also consults answers "none" for a user that was
     * never persisted — which is the right answer.
     */
    private function exporter(): ConfigBackupUsers
    {
        return new ConfigBackupUsers(
            self::createStub(UserRepository::class),
            self::createStub(AccountRepository::class),
            self::createStub(ApiTokenRepository::class),
            self::createStub(IntegrationRepository::class),
            self::createStub(LabelRepository::class),
            self::createStub(MailRuleRepository::class),
            self::createStub(CalendarRepository::class),
            self::createStub(CalendarShareLinkRepository::class),
            self::createStub(BookingPageRepository::class),
            self::createStub(InboxCategoryRepository::class),
            self::createStub(UserKeyRepository::class),
            self::createStub(UserKeyCopyRepository::class),
            self::createStub(AddressKeyRepository::class),
            self::createStub(ContactKeyRepository::class),
            self::createStub(SmimeCertificateRepository::class),
            self::createStub(ContactCertificateRepository::class),
            self::createStub(\App\Repository\Crypto\KeyPublication\KeyPublicationRepository::class),
            self::createStub(\App\Repository\Mail\UnifiedInbox\UnifiedInboxRepository::class),
            self::createStub(\App\Repository\Mail\UnifiedInboxAccount\UnifiedInboxAccountRepository::class),
            self::createStub(\App\Repository\Crypto\ReceivingKey\ReceivingKeyRepository::class),
        );
    }

    /**
     * @param list<string>          $carried
     * @param array<string, string> $excluded
     */
    private function assertEveryConstantIsAccountedFor(
        string $entity,
        array $carried,
        array $excluded,
        string $listName,
    ): void {
        $constants = array_filter(
            new ReflectionClass($entity)->getConstants(),
            static fn (string $name): bool => str_starts_with($name, 'SETTING_'),
            ARRAY_FILTER_USE_KEY,
        );

        self::assertNotEmpty($constants, $entity . ' declares no SETTING_ constants — has the naming changed?');

        foreach ($constants as $name => $key) {
            self::assertTrue(
                in_array($key, $carried, true) || array_key_exists((string) $key, $excluded),
                sprintf(
                    '%s::%s ("%s") is neither carried by a config backup nor excluded on the record. '
                    . 'Add it to %s so it survives a restore, or to the matching EXCLUDED_ list with '
                    . 'the reason it should not. Either is a fine answer; leaving it undecided is how '
                    . 'signatures were lost.',
                    $entity,
                    $name,
                    $key,
                    $listName,
                ),
            );
        }

        foreach (array_keys($excluded) as $key) {
            self::assertContains(
                $key,
                $constants,
                sprintf('"%s" is excluded but is no longer a %s setting — drop the stale entry.', $key, $entity),
            );
            self::assertNotContains(
                $key,
                $carried,
                sprintf('"%s" is in both the carried and the excluded list, which cannot both be true.', $key),
            );
        }

        foreach ($excluded as $key => $reason) {
            self::assertNotSame('', trim($reason), sprintf('"%s" is excluded with no reason given.', $key));
        }
    }
}
