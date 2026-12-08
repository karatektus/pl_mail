<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\User\User\UserRepository;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shared mailboxes, step 1 (#597): a person given access sees the mailbox in
 * its own sidebar section and can read it; nobody else can; it stays out of
 * their unified inbox; turning team features off takes it away; writing stays
 * the owner's until the rights reach the write routes.
 *
 * The owner is the fixture's user, with a managed account and one thread.
 */
final class SharedMailboxTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->account->managed = true;
        $this->em->flush();

        $this->teamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAMemberReadsTheMailboxAndAStrangerCannot(): void
    {
        $thread = $this->thread('Shared order question');
        $member = $this->person('member');
        $this->share($member);

        $this->client->loginUser($member);

        $list = $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Shared order question', $list->text());

        $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/mail/message/' . $thread->messages->first()->id);
        self::assertResponseIsSuccessful();

        $this->client->loginUser($this->person('stranger'));

        $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertResponseStatusCodeSame(403);
    }

    /** Its own inbox in its own section, and never mixed into the member's unified one. */
    public function testItHasASidebarSectionAndStaysOutOfTheUnifiedInbox(): void
    {
        $this->thread('Shared order question');
        $member = $this->person('member');
        $this->share($member);

        $this->client->loginUser($member);
        $page = $this->client->request('GET', '/mail/inbox');

        self::assertResponseIsSuccessful();
        // The desktop rail's copy; the phone drawer has its own.
        self::assertCount(1, $page->filter(sprintf('#shared-account-list a[href="/mail/account/%d"]', $this->account->id)));
        self::assertStringNotContainsString('Shared order question', $page->filter('#inbox-list-frame')->text());

        $this->client->loginUser($this->person('stranger'));
        $page = $this->client->request('GET', '/mail/inbox');
        self::assertCount(0, $page->filter('[data-shared-mailboxes]'));
    }

    public function testAGroupRowGivesItsMembersAccess(): void
    {
        $thread = $this->thread('Shared order question');
        $member = $this->person('grouped');

        $group = new Group('Support');
        $group->addMember($member);
        $this->em->persist($group);
        $this->em->persist(AccountAccess::forGroup($this->account, $group));
        $this->em->flush();

        $this->client->loginUser($member);
        $this->client->request('GET', '/mail/thread/' . $thread->id);

        self::assertResponseIsSuccessful();
    }

    /** Off pauses every share, and a paused share is gone, not hidden. */
    public function testTeamFeaturesOffTakesTheAccessAway(): void
    {
        $thread = $this->thread('Shared order question');
        $member = $this->person('member');
        $this->share($member);
        $this->teamFeatures(false);

        $this->client->loginUser($member);

        $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertResponseStatusCodeSame(403);

        $page = $this->client->request('GET', '/mail/inbox');
        self::assertCount(0, $page->filter('[data-shared-mailboxes]'));
    }

    /** Writing is the owner's until the next step brings rights to the write routes. */
    public function testAMemberCannotMarkItRead(): void
    {
        $thread = $this->thread('Shared order question', unread: 1);
        $member = $this->person('member');
        $this->share($member, MailRight::Organize, SendRight::As);

        $this->client->loginUser($member);
        $this->client->request('POST', sprintf('/status/thread/%d/read', $thread->id), [], [], [
            'HTTP_X-CSRF-Token' => $this->csrf('ajax'),
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheAdministratorSharesChangesAndRemovesAccess(): void
    {
        $admin = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $member = $this->person('member');
        $this->client->loginUser($admin);

        $page = $this->client->request('GET', '/admin/mailboxes');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter(sprintf('[data-admin-mailbox="%d"]', $this->account->id)));

        $token = $this->csrf('admin-mailbox-access-' . $this->account->id);

        $this->client->request('POST', sprintf('/admin/mailboxes/%d/access/add', $this->account->id), [
            '_token' => $token,
            'member' => 'user:' . $member->id,
        ]);
        self::assertResponseIsSuccessful();

        $row = $this->rows()->findOneForUser($this->account, $member);
        self::assertInstanceOf(AccountAccess::class, $row);
        self::assertSame(MailRight::Read, $row->mailRight);
        self::assertSame(SendRight::None, $row->sendRight);

        $this->client->request('POST', sprintf('/admin/mailboxes/access/%d', $row->id), [
            '_token'         => $token,
            'mail'           => 'organize',
            'send'           => 'on_behalf',
            'always_visible' => '1',
        ]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $row = $this->rows()->find($row->id);
        self::assertInstanceOf(AccountAccess::class, $row);
        self::assertSame(MailRight::Organize, $row->mailRight);
        self::assertSame(SendRight::OnBehalf, $row->sendRight);
        self::assertTrue($row->alwaysVisible);
        self::assertFalse($row->manage);

        // The owner has every right already; no row is made for them.
        $this->client->request('POST', sprintf('/admin/mailboxes/%d/access/add', $this->account->id), [
            '_token' => $token,
            'member' => 'user:' . $this->user->id,
        ]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->rows()->findOneBy(['account' => $this->account->id, 'usr' => $this->user->id]));

        $this->client->request('POST', sprintf('/admin/mailboxes/access/%d/remove', $row->id), ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->rows()->find($row->id));
    }

    /** A mailbox a person added themselves is theirs, and nobody else's to hand out. */
    public function testAnOwnMailboxCannotBeShared(): void
    {
        $admin = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->account->managed = false;
        $this->em->flush();

        $this->client->loginUser($admin);
        $this->client->request('GET', sprintf('/admin/mailboxes/%d/access', $this->account->id));

        self::assertResponseStatusCodeSame(404);
    }

    private function share(User $member, MailRight $mail = MailRight::Read, SendRight $send = SendRight::None): void
    {
        $row            = AccountAccess::forUser($this->account, $member);
        $row->mailRight = $mail;
        $row->sendRight = $send;

        $this->em->persist($row);
        $this->em->flush();
    }

    private function person(string $tag): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Shared';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function teamFeatures(bool $on): void
    {
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures($on);
    }

    private function rows(): AccountAccessRepository
    {
        return static::getContainer()->get(AccountAccessRepository::class);
    }

    /** A token in the session the browser carries, as ManagedMailboxTest does it. */
    private function csrf(string $id): string
    {
        $this->client->request('GET', '/settings/accounts');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $this->client->getRequest()->getSession()->save();
            $stack->pop();
        }
    }
}
