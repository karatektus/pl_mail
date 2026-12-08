<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Policy\PolicySetting\PolicySettingRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Policy\PolicyEditor;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Admin → Team → Policies (#596), and what a switched-off feature does to
 * the person it is off for: the settings page and its routes answer 403 and
 * the tree leaves the page out.
 *
 * Skips itself without the seeded admin, as the admin tests next door do.
 */
final class PolicyAdminTest extends WebTestCase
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
        $this->client->loginUser($admin);

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
        $this->em->getConnection()->executeStatement('DELETE FROM policy_setting');
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testWhileTeamFeaturesAreOffThePoliciesPageIsNotThere(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('#admin-tree a[href="/admin?section=policies"]'));

        $this->client->request('GET', '/admin/policies');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheValueForEveryoneIsSavedAndExplained(): void
    {
        $this->teamOn();

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(1, $crawler->filter('#admin-tree a[href="/admin?section=policies"]'));

        $crawler = $this->client->request('GET', '/admin/policies?explain=' . $this->admin->id);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('[data-policy="ai"] input[name="_token"]')->attr('value');

        $crawler = $this->client->request('POST', '/admin/policies/ai/everyone', [
            '_token'  => $token,
            'value'   => PolicyKey::OFF,
            'explain' => $this->admin->id,
        ]);
        self::assertResponseIsSuccessful();

        self::assertSame(PolicyKey::OFF, $crawler->filter('[data-policy="ai"] [data-effective]')->attr('data-effective'));
        self::assertStringContainsString('for everyone', $crawler->filter('[data-policy="ai"]')->text());
    }

    public function testAnOverrideFromTheModalIsShownAsAChipAndCanBeCleared(): void
    {
        $this->teamOn();
        $group = new Group('Interns');
        $group->addMember($this->admin);
        $this->em->persist($group);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/admin/policies/rules/override');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form')->form();
        $form['policy_override[who]']   = 'g:' . $group->id;
        $form['policy_override[value]'] = PolicyKey::OFF;
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/admin/policies?explain=' . $this->admin->id);
        $row     = $crawler->filter('[data-policy="rules"]');
        self::assertStringContainsString('Interns', $row->text());
        self::assertSame(PolicyKey::OFF, $row->filter('[data-effective]')->attr('data-effective'));
        self::assertStringContainsString('from group Interns', $row->text());

        $clear = $row->filter(sprintf('form[action="/admin/policies/rules/clear/g:%d"]', $group->id));
        self::assertCount(1, $clear);

        $this->client->request('POST', (string) $clear->attr('action'), [
            '_token' => (string) $clear->filter('input[name="_token"]')->attr('value'),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame([], self::getContainer()->get(PolicySettingRepository::class)->findAllWithOwners());
    }

    public function testTheUserPageShowsWhatThePoliciesComeTo(): void
    {
        $this->teamOn();
        $alex = $this->user('alex');
        self::getContainer()->get(PolicyEditor::class)->set(PolicyKey::Signature, PolicyKey::OFF, null, $alex);

        $crawler = $this->client->request('GET', sprintf('/admin/users/%d/edit', $alex->id));
        self::assertResponseIsSuccessful();

        $details = $crawler->filter('[data-user-policies]');
        self::assertCount(1, $details);
        self::assertStringContainsString('set for this person', $details->text());
    }

    public function testASwitchedOffSettingsPageIsRefusedAndLeftOutOfTheTree(): void
    {
        $this->teamOn();
        $alex = $this->user('alex');
        self::getContainer()->get(PolicyEditor::class)->set(PolicyKey::Templates, PolicyKey::OFF, null, $alex);
        $this->client->loginUser($alex);

        $this->client->request('GET', '/settings/templates');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/settings/templates/new');
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', '/settings/profile');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/settings/templates"]'));
        self::assertGreaterThan(0, $crawler->filter('a[href="/settings/signature"]')->count());
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function teamOn(): void
    {
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    private function user(string $tag): User
    {
        $user = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Policy';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
