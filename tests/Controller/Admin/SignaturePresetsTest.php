<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Template\SignaturePreset\SignaturePresetRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupImporter;
use App\Service\Backup\ConfigBackupUsers;
use App\Service\Mail\SignatureProvider;
use App\Service\Policy\PolicyEditor;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use App\Service\Template\SignaturePresets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Signature presets (#1060, step 2 of #981): written on Admin → Team →
 * Templates & signatures, filled from each person's profile, used where the
 * person set nothing — and always, when "Edit signature" is off for them.
 */
final class SignaturePresetsTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
        $this->em->getConnection()->executeStatement('DELETE FROM policy_setting');
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
        $this->em->getConnection()->executeStatement('DELETE FROM signature_preset');
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testAnAdministratorSetsOneAndSeesItFilledIn(): void
    {
        $admin = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $alex = $this->person('Alex', 'Support lead', '+49 40 123');
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/templates/signature/everyone');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-preset-editor="everyone"]'));

        $this->client->request('POST', '/admin/templates/signature/everyone', [
            '_token'    => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'signature' => '<p>{name} · {title}<br>{phone} · {email}</p><script>x</script>',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseIsSuccessful();

        $preset = static::getContainer()->get(SignaturePresetRepository::class)->findForAudience(null);
        self::assertNotNull($preset);
        self::assertStringNotContainsString('<script', $preset->body);

        $crawler = $this->client->request('GET', '/admin/templates?person=' . $alex->id);
        $preview = $crawler->filter('[data-preset-audience="everyone"] [data-preset-preview]')->text();
        self::assertStringContainsString('Alex Weber · Support lead', $preview);
        self::assertStringContainsString('+49 40 123', $preview);
        self::assertSame('everyone', $crawler->filter('[data-preset-applies]')->attr('data-preset-applies'));

        $this->client->request('POST', '/admin/templates/signature/everyone', [
            '_token' => $this->editorToken(),
            'remove' => '1',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseIsSuccessful();
        self::assertNull(static::getContainer()->get(SignaturePresetRepository::class)->findForAudience(null));
    }

    public function testItSignsWhereThePersonSetNothing(): void
    {
        $alex    = $this->person('Alex', 'Support <lead>', null);
        $account = $this->account($alex);
        $this->presets()->save(null, '<p>{name}, {title}, {email}</p>');

        self::assertSame('<p>Alex Weber, Support &lt;lead&gt;, ' . $account->email . '</p>', $this->signatures()->htmlFor($account, null));

        // Their own wins while they may edit it.
        $account->setSetting(Account::SETTING_SIGNATURE, '<p>Mine</p>');
        self::assertSame('<p>Mine</p>', $this->signatures()->htmlFor($account, null));

        // An address that deliberately signs with nothing keeps nothing.
        $alias = new EmailAlias($account, 'quiet@example.test', EmailAliasSource::Manual);
        $account->aliases->add($alias);
        $this->em->persist($alias);
        $this->em->flush();
        $account->setSetting(Account::signatureAliasSetting((int) $alias->id), '');
        self::assertNull($this->signatures()->htmlFor($account, 'quiet@example.test'));
    }

    public function testEditSignatureOffMakesItFixed(): void
    {
        $alex    = $this->person('Alex', null, null);
        $account = $this->account($alex);
        $account->setSetting(Account::SETTING_SIGNATURE, '<p>Mine</p>');
        $this->em->flush();
        $this->presets()->save(null, '<p>{name}</p>');
        static::getContainer()->get(PolicyEditor::class)->set(PolicyKey::Signature, PolicyKey::OFF, null, $alex);
        static::getContainer()->get(PolicyResolver::class)->reset();

        self::assertTrue($this->presets()->isFixed($alex));
        self::assertSame('<p>Alex Weber</p>', $this->signatures()->htmlFor($account, null));

        $this->client->loginUser($alex);
        $crawler = $this->client->request('GET', '/compose/new', server: ['HTTP_TURBO_FRAME' => 'compose_dock']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Signature set by your admin', $crawler->filter('[data-signature-fixed]')->text());
    }

    public function testAGroupsPresetBeatsTheOneForEveryone(): void
    {
        $sales   = $this->group('Sales');
        $support = $this->group('Support');
        $alex    = $this->person('Alex', null, null, [$support, $sales]);
        $sam     = $this->person('Sam', null, null);

        $this->presets()->save(null, '<p>Everyone</p>');
        $this->presets()->save($support, '<p>Support</p>');
        $this->presets()->save($sales, '<p>Sales</p>');

        self::assertSame('<p>Sales</p>', $this->presets()->htmlFor($alex, null), 'the first of their groups by name');
        self::assertSame('<p>Everyone</p>', $this->presets()->htmlFor($sam, null));

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->presets()->reset();
        self::assertNull($this->presets()->htmlFor($sam, null), 'paused with team features');
    }

    public function testTheBackupCarriesPresetsAndProfiles(): void
    {
        $support = $this->group('Support');
        $alex    = $this->person('Alex', 'Lead', '+49 1');
        $this->presets()->save(null, '<p>{name}</p>');
        $this->presets()->save($support, '<p>Support {name}</p>');

        $database = static::getContainer()->get(ConfigBackupDatabase::class);
        $exported = $database->export();

        self::assertSame([
            'everyone'      => ['body' => '<p>{name}</p>'],
            'group:Support' => ['body' => '<p>Support {name}</p>'],
        ], $exported[ConfigBackupDatabase::SIGNATURE_PRESETS]);

        $profile = static::getContainer()->get(ConfigBackupUsers::class)->exportUser($alex);
        self::assertSame(['Lead', '+49 1'], [$profile['jobTitle'], $profile['phone']]);

        $this->em->getConnection()->executeStatement('DELETE FROM signature_preset');
        $this->presets()->reset();

        static::getContainer()->get(ConfigBackupImporter::class)->apply([
            'database' => [
                ConfigBackupDatabase::SIGNATURE_PRESETS => [
                    'everyone'      => ['body' => '<p>Back {name}</p><script>x</script>'],
                    'group:Support' => ['body' => '<p>Support again</p>'],
                    'group:Nobody'  => ['body' => '<p>Lost</p>'],
                ],
            ],
        ]);
        $this->em->clear();

        $restored = [];

        foreach (static::getContainer()->get(SignaturePresetRepository::class)->findAllWithGroups() as $preset) {
            $restored[null === $preset->group ? 'everyone' : $preset->group->name] = $preset->body;
        }

        ksort($restored);
        self::assertSame(['Support' => '<p>Support again</p>', 'everyone' => '<p>Back {name}</p>'], $restored);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function editorToken(): string
    {
        $crawler = $this->client->request('GET', '/admin/templates/signature/everyone');

        return (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
    }

    private function presets(): SignaturePresets
    {
        return static::getContainer()->get(SignaturePresets::class);
    }

    private function signatures(): SignatureProvider
    {
        return static::getContainer()->get(SignatureProvider::class);
    }

    private function group(string $name): Group
    {
        $group = new Group($name);
        $this->em->persist($group);
        $this->em->flush();

        return $group;
    }

    /** @param list<Group> $groups */
    private function person(string $first, ?string $title, ?string $phone, array $groups = []): User
    {
        $user            = new User();
        $user->email     = strtolower($first) . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = $first;
        $user->nameLast  = 'Weber';
        $user->jobTitle  = $title;
        $user->phone     = $phone;
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        foreach ($groups as $group) {
            $group->addMember($user);
        }

        $this->em->flush();

        return $user;
    }

    private function account(User $user): Account
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'Work';
        $account->email          = 'work-' . uniqid('', true) . '@example.test';
        $account->username       = (string) $account->email;
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}
