<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\Account;
use App\Entity\Template\MailTemplate;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Template\MailTemplate\MailTemplateRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Policy\PolicyEditor;
use App\Service\System\InstanceSwitches;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Organisation templates (#1059, step 1 of #981): written on Admin → Team →
 * Templates & signatures for a group or for everyone, offered in the compose
 * window's picker to the people they are for, and to nobody else.
 *
 * Skips itself without the seeded admin, as the admin tests next door do.
 */
final class OrganisationTemplatesTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container = static::getContainer();
        $this->em  = $container->get(EntityManagerInterface::class);

        $admin = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->admin = $admin;

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
        $this->em->getConnection()->executeStatement('DELETE FROM policy_setting');
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
        $this->em->getConnection()->executeStatement('DELETE FROM mail_template WHERE usr_id IS NULL');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testWhileTeamFeaturesAreOffThePageIsNotThere(): void
    {
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('#admin-tree a[href="/admin?section=templates"]'));

        $this->client->request('GET', '/admin/templates');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnAdministratorWritesOneForAGroup(): void
    {
        $this->teamOn();
        $support = $this->group('Support');
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(1, $crawler->filter('#admin-tree a[href="/admin?section=templates"]'));

        $crawler = $this->client->request('GET', '/admin/templates');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-audience="everyone"]'));
        self::assertCount(1, $crawler->filter(sprintf('[data-audience="group:%d"]', $support->id)));

        $crawler = $this->client->request('GET', '/admin/templates/new?for=group:' . $support->id);
        self::assertResponseIsSuccessful();
        self::assertSame('group:' . $support->id, $crawler->filter('#template-location option[selected]')->attr('value'));
        self::assertCount(0, $crawler->filter('#template-duplicate-form'), 'nothing to duplicate into');

        $this->client->request('POST', '/admin/templates/save', [
            '_token'   => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'id'       => '',
            'name'     => 'Shipping delay apology',
            'subject'  => 'About your order',
            'body'     => '<p>Sorry, {{recipient.first_name}}.</p><script>alert(1)</script>',
            'location' => 'group:' . $support->id,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Shipping delay apology', (string) $this->client->getResponse()->getContent());

        $saved = $this->organisationTemplates();
        self::assertCount(1, $saved);
        self::assertNull($saved[0]->usr);
        self::assertSame($support->id, $saved[0]->group?->id);
        self::assertFalse($saved[0]->everyone);
        self::assertStringNotContainsString('<script', $saved[0]->body);

        // Moved to everyone in the editor.
        $crawler = $this->client->request('GET', sprintf('/admin/templates/%d/edit', $saved[0]->id));
        $this->client->request('POST', '/admin/templates/save', [
            '_token'   => (string) $crawler->filter('input[name="_token"]')->attr('value'),
            'id'       => (string) $saved[0]->id,
            'name'     => 'Shipping delay apology',
            'subject'  => '',
            'body'     => '<p>Sorry.</p>',
            'location' => 'everyone',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $moved = $this->organisationTemplates();
        self::assertTrue($moved[0]->everyone);
        self::assertNull($moved[0]->group);
    }

    public function testAPersonsOwnTemplateIsNotReachableFromTheAdminPage(): void
    {
        $this->teamOn();
        $alex = $this->user('alex');
        $own  = $this->template('Mine', $alex);
        $this->client->loginUser($this->admin);

        $this->client->request('GET', sprintf('/admin/templates/%d/edit', $own->id));
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyAdministratorsWriteThem(): void
    {
        $this->teamOn();
        $this->client->loginUser($this->user('alex'));

        $this->client->request('GET', '/admin/templates');
        self::assertResponseStatusCodeSame(403);
    }

    public function testThePickerOffersThemToThePeopleTheyAreFor(): void
    {
        $this->teamOn();
        $support = $this->group('Support');
        $sales   = $this->group('Sales');
        $alex    = $this->user('alex', $support);

        $this->template('Opening hours', null, everyone: true);
        $apology = $this->template('Shipping delay apology', null, $support);
        $quote   = $this->template('Quote follow-up', null, $sales);
        $this->template('My own note', $alex);

        $this->client->loginUser($alex);
        $crawler = $this->client->request('GET', '/compose/templates/panel');
        self::assertResponseIsSuccessful();

        self::assertStringContainsString('Opening hours', $crawler->filter('[data-organisation-templates="everyone"]')->text());
        self::assertStringContainsString('For Support', $crawler->filter(sprintf('[data-organisation-templates="group:%d"]', $support->id))->text());
        self::assertStringContainsString('Shipping delay apology', $crawler->filter(sprintf('[data-organisation-templates="group:%d"]', $support->id))->text());
        self::assertStringNotContainsString('Quote follow-up', $crawler->text());
        self::assertStringContainsString('My own note', $crawler->text());

        $account = $this->account($alex);
        $this->client->request('GET', sprintf('/compose/templates/%d/render?account=%d', $apology->id, $account->id));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/compose/templates/%d/render?account=%d', $quote->id, $account->id));
        self::assertResponseStatusCodeSame(403);

        // Nor are they a person's to change.
        $this->client->request('GET', sprintf('/settings/templates/%d/edit', $apology->id));
        self::assertResponseStatusCodeSame(403);
    }

    public function testTeamFeaturesOffTakesThemAway(): void
    {
        $this->teamOn();
        $alex     = $this->user('alex');
        $everyone = $this->template('Opening hours', null, everyone: true);
        $account  = $this->account($alex);
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);

        $this->client->loginUser($alex);
        $crawler = $this->client->request('GET', '/compose/templates/panel');
        self::assertCount(0, $crawler->filter('[data-organisation-templates]'));

        $this->client->request('GET', sprintf('/compose/templates/%d/render?account=%d', $everyone->id, $account->id));
        self::assertResponseStatusCodeSame(403);
    }

    /** "Own templates" off leaves the ones written for the person. */
    public function testOwnTemplatesOffStillOffersTheOrganisationsOnes(): void
    {
        $this->teamOn();
        $alex     = $this->user('alex');
        $own      = $this->template('My own note', $alex);
        $everyone = $this->template('Opening hours', null, everyone: true);
        $account  = $this->account($alex);
        self::getContainer()->get(PolicyEditor::class)->set(PolicyKey::Templates, PolicyKey::OFF, null, $alex);

        $this->client->loginUser($alex);
        $crawler = $this->client->request('GET', '/compose/templates/panel');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Opening hours', $crawler->text());
        self::assertStringNotContainsString('My own note', $crawler->text());
        self::assertCount(0, $crawler->filter('[data-action~="click->compose--template-picker#saveDraft"]'));

        $this->client->request('GET', sprintf('/compose/templates/%d/render?account=%d', $everyone->id, $account->id));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', sprintf('/compose/templates/%d/render?account=%d', $own->id, $account->id));
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', '/compose/new', server: ['HTTP_TURBO_FRAME' => 'compose_dock']);
        self::assertCount(1, $crawler->filter('[data-compose-action="template"]'));

        // With nothing written for them either, no picker at all.
        $this->em->getConnection()->executeStatement('DELETE FROM mail_template WHERE id = ?', [$everyone->id]);

        $crawler = $this->client->request('GET', '/compose/new', server: ['HTTP_TURBO_FRAME' => 'compose_dock']);
        self::assertCount(0, $crawler->filter('[data-compose-action="template"]'));
        $this->client->request('GET', '/compose/templates/panel');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheDatabaseKeepsExactlyOneOwner(): void
    {
        $alex = $this->user('alex');

        $this->expectException(DriverException::class);
        $this->em->getConnection()->executeStatement(
            "INSERT INTO mail_template (usr_id, everyone, name, body, created_at, updated_at) VALUES (?, true, 'Both', '', now(), now())",
            [$alex->id],
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function teamOn(): void
    {
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    /** @return list<MailTemplate> */
    private function organisationTemplates(): array
    {
        return self::getContainer()->get(MailTemplateRepository::class)->findOrganisation();
    }

    private function group(string $name): Group
    {
        $group = new Group($name);
        $this->em->persist($group);
        $this->em->flush();

        return $group;
    }

    private function user(string $tag, ?Group $group = null): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Template';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $group?->addMember($user);
        $this->em->flush();

        return $user;
    }

    private function template(string $name, ?User $owner, ?Group $group = null, bool $everyone = false): MailTemplate
    {
        $template           = new MailTemplate();
        $template->usr      = $owner;
        $template->group    = $group;
        $template->everyone = $everyone;
        $template->name     = $name;
        $template->body     = '<p>' . $name . '</p>';
        $this->em->persist($template);
        $this->em->flush();

        return $template;
    }

    private function account(User $user): Account
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'Work';
        $account->email          = $user->email;
        $account->username       = (string) $user->email;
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
