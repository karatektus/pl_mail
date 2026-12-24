<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\User\Group\GroupRepository;
use App\Repository\User\User\UserRepository;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Admin → Team → Groups, and the groups on a person's edit form (#979).
 *
 * Skips itself without the seeded admin, as the admin tests next door do.
 */
final class GroupAdminTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // One kernel for the whole test, so the transaction below is the one
        // every request runs in.
        $this->client->disableReboot();

        $container = static::getContainer();
        $this->em  = $container->get(EntityManagerInterface::class);

        $admin = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->client->loginUser($admin);

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Off means the feature is not there: not in the tree, and no route of it
     * answers — a bookmarked form must not be a way around the switch.
     */
    public function testWhileTeamFeaturesAreOffTheGroupsPageIsNotThere(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('#admin-tree a[href="/admin?section=groups"]'));

        $this->client->request('GET', '/admin/groups');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/admin/groups/create');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAGroupIsCreatedWithItsMembersAndListed(): void
    {
        $this->teamOn();
        $alex = $this->user('alex');
        $bea  = $this->user('bea');

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(1, $crawler->filter('#admin-tree a[href="/admin?section=groups"]'));

        $this->submitGroupForm('/admin/groups/create', [
            'name'    => 'Support',
            'members' => [(string) $alex->id, (string) $bea->id],
        ]);

        $group = $this->groupNamed('Support');
        self::assertSame([$alex->id, $bea->id], $this->idsOf($group));

        $list = $this->client->request('GET', '/admin/groups');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('2 members', $list->filter('[data-group="Support"]')->text());
    }

    public function testANameIsRefusedWhenAGroupHasItInAnyCase(): void
    {
        $this->teamOn();
        $this->em->persist(new Group('Support'));
        $this->em->flush();

        $crawler = $this->submitGroupForm('/admin/groups/create', ['name' => 'support'], 422);

        self::assertStringContainsString('There is already a group with this name', $crawler->text());
        self::assertCount(1, self::getContainer()->get(GroupRepository::class)->findAllOrdered());
    }

    /**
     * Ticks sent for a group that follows single sign-on are not applied: the
     * provider decides its members, and a tick would be undone at the next
     * sign-in.
     */
    public function testAGroupThatFollowsSignOnKeepsItsMembersWhateverTheFormSends(): void
    {
        $this->teamOn();
        $alex  = $this->user('alex');
        $bea   = $this->user('bea');
        $group = new Group('Sales');
        $group->ssoValue = 'sales';
        $group->addMember($alex);
        $this->em->persist($group);
        $this->em->flush();

        $crawler = $this->client->request('GET', sprintf('/admin/groups/%d/edit', $group->id));
        $members = $crawler->filter('select[name="group_form[members][]"]');
        self::assertNotNull($members->attr('disabled'));
        self::assertSame('ui--chips', $members->attr('data-controller'));

        $this->submitGroupForm(sprintf('/admin/groups/%d/edit', $group->id), [
            'name'     => 'Sales',
            'ssoValue' => 'sales',
            'members'  => [(string) $bea->id],
        ]);

        self::assertSame([$alex->id], $this->idsOf($this->groupNamed('Sales')));
    }

    public function testDeletingAGroupLeavesItsMembers(): void
    {
        $this->teamOn();
        $alex  = $this->user('alex');
        $group = new Group('Support');
        $group->addMember($alex);
        $this->em->persist($group);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/admin/groups');
        $token   = (string) $crawler->filter('[data-group="Support"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/admin/groups/%d/delete', $group->id), ['_token' => $token]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame([], self::getContainer()->get(GroupRepository::class)->findAllOrdered());
        self::assertNotNull($this->em->find(User::class, $alex->id));
    }

    /**
     * The person's own form offers the hand-picked groups and names the ones
     * single sign-on gives them, and only while team features are on.
     */
    public function testTheUserFormOffersHandPickedGroupsAndNamesTheSignOnOnes(): void
    {
        $alex    = $this->user('alex');
        $support = new Group('Support');
        $synced  = new Group('Synced');
        $synced->ssoValue = 'synced';
        $synced->addMember($alex);
        $this->em->persist($support);
        $this->em->persist($synced);
        $this->em->flush();

        $url     = sprintf('/admin/users/%d/edit', $alex->id);
        $crawler = $this->client->request('GET', $url);
        self::assertCount(0, $crawler->filter('select[name="user_form[groups][]"]'), 'not offered while team features are off');

        $this->teamOn();
        $crawler = $this->client->request('GET', $url);
        self::assertSame(['Support'], $crawler->filter('select[name="user_form[groups][]"] option')->each(
            static fn ($option): string => $option->text(),
        ), 'the hand-picked group only');
        self::assertStringContainsString('Through single sign-on: Synced', $crawler->text());

        $form = $crawler->filter('form[name="user_form"]')->form();
        $field = $form['user_form[groups]'];
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $field);
        $field->select([(string) $support->id]);
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame(['Support', 'Synced'], array_map(
            static fn (Group $group): string => $group->name,
            self::getContainer()->get(GroupRepository::class)->findForUser($this->em->find(User::class, $alex->id)),
        ));
    }

    public function testRemovingSomebodyTakesThemOutOfTheirGroups(): void
    {
        $this->teamOn();
        $alex  = $this->user('alex');
        $group = new Group('Support');
        $group->addMember($alex);
        $this->em->persist($group);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/admin/users?search=' . urlencode($alex->email));
        $token   = (string) $crawler->filter(sprintf('form[action="/admin/users/%d/delete"] input[name="_token"]', $alex->id))->attr('value');

        $this->client->request('POST', sprintf('/admin/users/%d/delete', $alex->id), ['_token' => $token]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame([], $this->idsOf($this->groupNamed('Support')));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function teamOn(): void
    {
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function submitGroupForm(string $url, array $values, int $status = 200): \Symfony\Component\DomCrawler\Crawler
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="group_form"]')->form();
        $data = $form->getPhpValues();

        foreach ($values as $field => $value) {
            $data['group_form'][$field] = $value;
        }

        if (false === array_key_exists('members', $values)) {
            unset($data['group_form']['members']);
        }

        $result = $this->client->request('POST', $url, $data);
        self::assertResponseStatusCodeSame($status);
        $this->em->clear();

        return $result;
    }

    private function groupNamed(string $name): Group
    {
        $group = self::getContainer()->get(GroupRepository::class)->findOneByNameIgnoringCase($name);
        self::assertInstanceOf(Group::class, $group);

        return $group;
    }

    /**
     * @return list<int|null>
     */
    private function idsOf(Group $group): array
    {
        $ids = array_map(static fn (User $user): ?int => $user->id, $group->users());
        sort($ids);

        return $ids;
    }

    private function user(string $tag): User
    {
        $user = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Groups';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
