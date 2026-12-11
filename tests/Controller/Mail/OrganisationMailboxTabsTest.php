<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Mail\MailboxHolders;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An organisation mailbox's own inbox tabs (#1096): its holder's settings,
 * which everybody who opens the mailbox sees, which its Manage members change
 * (Settings → Accounts → Shared with you → Inbox tabs), and between which its
 * Organize members move conversations.
 */
final class OrganisationMailboxTabsTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private User $holder;
    private InboxCategory $invoices;
    private InboxCategory $personal;
    private MessageThread $thread;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
        $this->thread  = $this->thread('Invoice 0042');

        // The person's own tab, their own order and a built-in switched off,
        // before the mailbox becomes an organisation's: all of it goes along.
        $personal       = new InboxCategory();
        $personal->usr  = $this->user;
        $personal->name = 'Invoices';
        $this->em->persist($personal);
        $this->em->flush();
        $this->thread->userCategory = $personal;
        $this->user->categorySorting->switchOff([MessageCategory::Social]);
        $this->user->categorySorting->arrange(['c' . $personal->id, 'updates']);
        $this->em->flush();
        $this->personal = $personal;

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
        $container->get(MailboxHolders::class)->convert($this->account);
        $this->em->flush();

        $holder = $this->account->usr;
        self::assertInstanceOf(User::class, $holder);
        $this->holder = $holder;

        $invoices = $this->em->getRepository(InboxCategory::class)->findOneBy(['usr' => $holder, 'name' => 'Invoices']);
        self::assertInstanceOf(InboxCategory::class, $invoices);
        $this->invoices = $invoices;
    }

    public function testTheMailboxTakesItsTabsAlongWhenItBecomesAnOrganisations(): void
    {
        $this->em->clear();

        self::assertSame($this->invoices->id, $this->em->find(MessageThread::class, $this->thread->id)?->userCategory?->id);
        self::assertNotSame($this->personal->id, $this->invoices->id);

        $holder = $this->em->find(User::class, $this->holder->id);
        self::assertTrue($holder?->categorySorting->isSwitchedOff(MessageCategory::Social));
        self::assertSame(['c' . $this->invoices->id, 'updates'], $holder->categorySorting->tabOrder);

        // The person keeps their tab, without the mailbox's mail.
        self::assertNotNull($this->em->find(InboxCategory::class, $this->personal->id));
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testEverybodyWhoOpensItSeesTheMailboxesTabsWhateverTheirOwnSwitchesSay(): void
    {
        // Tabs off on their own account pages, the default.
        $this->client->loginUser($this->member(MailRight::Read, false));

        $page = $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter(sprintf('[data-category-tab="c%d"]', $this->invoices->id)));

        $list = $this->client->request('GET', sprintf('/mail/account/%d?tab=c%d', $this->account->id, $this->invoices->id));
        self::assertStringContainsString('Invoice 0042', $list->filter('#inbox-list-frame')->text());

        // The mailbox switches its tabs off: nobody gets a strip.
        $this->connection->executeStatement('UPDATE "user" SET category_tabs = false WHERE id = ?', [$this->holder->id]);
        $this->em->clear();
        $page = $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertCount(0, $page->filter('[data-category-tab]'));
    }

    public function testManageMembersChangeTheMailboxesTabsAndNobodyElseDoes(): void
    {
        $organizer = $this->member(MailRight::Organize, false);
        $this->client->loginUser($organizer);
        self::assertSame(403, $this->statusOf('/mailbox/' . $this->account->id . '/tabs'));

        $manager = $this->member(MailRight::Read, true);
        $this->client->loginUser($manager);

        $shared = $this->client->request('GET', '/settings/accounts');
        self::assertCount(1, $shared->filter('[data-shared-tabs-editor]'));

        $modal = $this->client->request('GET', '/mailbox/' . $this->account->id . '/tabs');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $modal->filter(sprintf('[data-mailbox-tabs-editor] [data-tab-key="c%d"]', $this->invoices->id)));
        $token = (string) $modal->filter('[data-mailbox-tabs-editor] input[name="_token"]')->last()->attr('value');

        // A tab of the mailbox's, not of the manager's.
        $this->client->request('POST', '/settings/categories?mailbox=' . $this->account->id, ['_token' => $token, 'name' => 'Contracts']);
        self::assertResponseRedirects('/mailbox/' . $this->account->id . '/tabs');
        self::assertNotNull($this->em->getRepository(InboxCategory::class)->findOneBy(['usr' => $this->holder->id, 'name' => 'Contracts']));
        self::assertNull($this->em->getRepository(InboxCategory::class)->findOneBy(['usr' => $manager->id, 'name' => 'Contracts']));

        // A built-in switched off for the mailbox, not for the manager.
        $this->client->request('POST', '/settings/categories/switch?mailbox=' . $this->account->id, ['_token' => $token, 'key' => 'promotions', 'on' => '0']);
        $this->em->clear();
        self::assertTrue($this->em->find(User::class, $this->holder->id)?->categorySorting->isSwitchedOff(MessageCategory::Promotions));
        self::assertFalse($this->em->find(User::class, $manager->id)?->categorySorting->isSwitchedOff(MessageCategory::Promotions));

        // The manager's own tab is not reached through the mailbox.
        $own       = new InboxCategory();
        $own->usr  = $this->em->find(User::class, $manager->id);
        $own->name = 'Mine';
        $this->em->persist($own);
        $this->em->flush();
        $this->client->request('POST', sprintf('/settings/categories/%d/rename?mailbox=%d', $own->id, $this->account->id), ['_token' => $token, 'name' => 'Hijacked']);
        self::assertResponseStatusCodeSame(403);

        // Nor a person's mailbox, nor by somebody without Manage.
        $this->client->loginUser($organizer);
        $this->client->request('POST', '/settings/categories?mailbox=' . $this->account->id, ['_token' => $token, 'name' => 'Sneaky']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOrganizeMembersMoveItsConversationsBetweenItsTabs(): void
    {
        $reader = $this->member(MailRight::Read, false);
        $this->client->loginUser($reader);
        self::assertSame(403, $this->file('updates'));

        $organizer = $this->member(MailRight::Organize, false);
        $this->client->loginUser($organizer);
        self::assertSame(200, $this->file('updates'));
        $this->em->clear();
        $thread = $this->em->find(MessageThread::class, $this->thread->id);
        self::assertSame(MessageCategory::Updates, $thread?->category);
        self::assertNull($thread->userCategory);

        // Their own tab's name means the mailbox's tab of that name.
        $mine       = new InboxCategory();
        $mine->usr  = $this->em->find(User::class, $organizer->id);
        $mine->name = 'invoices';
        $this->em->persist($mine);
        $this->em->flush();

        self::assertSame(200, $this->file('c' . $mine->id));
        $this->em->clear();
        self::assertSame($this->invoices->id, $this->em->find(MessageThread::class, $this->thread->id)?->userCategory?->id);

        // And one the mailbox has no tab for is refused.
        $other       = new InboxCategory();
        $other->usr  = $this->em->find(User::class, $organizer->id);
        $other->name = 'Holidays';
        $this->em->persist($other);
        $this->em->flush();
        self::assertSame(403, $this->file('c' . $other->id));
    }

    private function file(string $key): int
    {
        $token = (string) $this->client->request('GET', '/mail/inbox')->filter('meta[name="csrf-token"]')->attr('content');

        $this->client->request('POST', '/status/bulk/category', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], (string) json_encode([
            'ids'      => [$this->thread->id],
            'category' => $key,
        ]));

        return $this->client->getResponse()->getStatusCode();
    }

    private function statusOf(string $url): int
    {
        $this->client->request('GET', $url);

        return $this->client->getResponse()->getStatusCode();
    }

    private function member(MailRight $mail, bool $manage): User
    {
        $user            = new User();
        $user->email     = 'member-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Member';
        $user->nameLast  = 'Test';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $row            = AccountAccess::forUser($this->em->find(Account::class, $this->account->id) ?? $this->account, $user);
        $row->mailRight = $mail;
        $row->manage    = $manage;
        $this->em->persist($row);
        $this->em->flush();

        return $user;
    }
}
