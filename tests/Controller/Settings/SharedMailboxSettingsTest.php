<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\User\User;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Service\Mail\UnifiedInboxes;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shared mailboxes, step 2b (#1000): each member keeps a mailbox shared with
 * them their own way — a name, a colour, a place in the sidebar, hidden or
 * not, and in one of their own inboxes or not — and none of it reaches the
 * owner or anybody else.
 *
 * The owner is the fixture's user, with one managed account shared out.
 */
final class SharedMailboxSettingsTest extends WebTestCase
{
    use SeedsMarkerFixtures;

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

        $this->account->managed  = true;
        $this->account->nickname = 'Helpdesk';
        $this->em->flush();

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheCardIsOnlyThereForSomebodyWithAShare(): void
    {
        $member = $this->member();

        $this->client->loginUser($member);
        $page = $this->client->request('GET', '/settings/accounts');
        self::assertCount(1, $page->filter('#card-shared-mailboxes [data-shared-mailbox="' . $this->account->id . '"]'));

        $this->client->loginUser($this->person('stranger'));
        $page = $this->client->request('GET', '/settings/accounts');
        self::assertCount(0, $page->filter('#card-shared-mailboxes'));
    }

    /** The member's name and colour are theirs: the owner's sidebar keeps its own. */
    public function testANameAndColourAreTheMembersAlone(): void
    {
        $member = $this->member();
        $this->client->loginUser($member);

        $this->post('edit', ['nickname' => 'Our helpdesk', 'colour' => '3']);
        self::assertResponseIsSuccessful();

        $page = $this->client->request('GET', '/mail/inbox');
        $row  = $page->filter(sprintf('#shared-account-list a[href="/mail/account/%d"]', $this->account->id));
        self::assertStringContainsString('Our helpdesk', $row->text());
        self::assertStringContainsString('bg-[#6d28d9]', (string) $row->filter('[data-account-dot]')->attr('class'));

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/mail/inbox');
        self::assertStringContainsString('Helpdesk', $page->filter(sprintf('#account-list a[href="/mail/account/%d"]', $this->account->id))->text());
        self::assertStringNotContainsString('Our helpdesk', $page->filter('#sidebar')->text());
    }

    /** Sender name and signature (#1004): for those who may send, and only for them. */
    public function testASenderKeepsTheirOwnSenderNameAndSignature(): void
    {
        $sender = $this->member(send: SendRight::OnBehalf);
        $this->client->loginUser($sender);

        $modal = $this->client->request('GET', sprintf('/account/shared/%d/edit', $this->account->id));
        self::assertCount(1, $modal->filter('input[name="senderName"]'));
        self::assertCount(1, $modal->filter('[data-shared-signature]'));

        $this->post('edit', ['nickname' => '', 'colour' => '', 'senderName' => ' Alex at Support ', 'signature' => '<p>Alex<script>x</script></p>']);
        self::assertResponseIsSuccessful();

        $row = $this->preference($sender);
        self::assertNotNull($row);
        self::assertSame('Alex at Support', $row->senderName);
        self::assertStringContainsString('Alex', (string) $row->signature);
        self::assertStringNotContainsString('script', (string) $row->signature);

        $this->post('edit', ['nickname' => '', 'colour' => '', 'senderName' => str_repeat('x', 101)]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testAReaderIsNotOfferedASenderNameOrSignature(): void
    {
        $reader = $this->member();
        $this->client->loginUser($reader);

        $modal = $this->client->request('GET', sprintf('/account/shared/%d/edit', $this->account->id));
        self::assertCount(0, $modal->filter('input[name="senderName"]'));

        $this->post('edit', ['nickname' => 'Desk', 'colour' => '', 'senderName' => 'Not used']);
        self::assertNull($this->preference($reader)?->senderName);
    }

    public function testAColourOfTheirOwnIsCheckedAndBlankGoesBackToTheOwners(): void
    {
        $member = $this->member();
        $this->client->loginUser($member);

        $this->post('edit', ['nickname' => '', 'colour' => 'custom', 'custom' => 'red']);
        self::assertResponseStatusCodeSame(400);

        $this->post('edit', ['nickname' => 'Desk', 'colour' => 'custom', 'custom' => '#12ABef']);
        self::assertSame('#12abef', $this->preference($member)?->customColor);

        // Back to the owner's name and colour: nothing left to keep.
        $this->post('edit', ['nickname' => '', 'colour' => '']);
        self::assertNull($this->preference($member));
    }

    /** Hidden is out of the sidebar, search and the inbox; shown again, back. */
    public function testHidingTakesItOutOfSidebarSearchAndInbox(): void
    {
        $this->thread('Quarterly Zebrafish report', unread: 1);
        $member = $this->member();
        $this->client->loginUser($member);

        $this->post('inbox', ['inbox' => (string) $this->firstInboxOf($member)->id]);
        $this->post('hidden', ['hidden' => '1']);
        self::assertResponseIsSuccessful();
        self::assertNull($this->preference($member)?->inbox, 'hiding takes it out of the inbox as well');

        $page = $this->client->request('GET', '/mail/inbox');
        self::assertCount(0, $page->filter('#shared-account-list'));
        self::assertStringNotContainsString('Quarterly Zebrafish report', $page->filter('#inbox-list-frame')->text());

        $this->client->request('GET', '/mail/search?q=Zebrafish');
        self::assertStringNotContainsString('Quarterly Zebrafish report', (string) $this->client->getResponse()->getContent());

        $this->post('hidden', ['hidden' => '0']);
        $page = $this->client->request('GET', '/mail/inbox');
        self::assertCount(1, $page->filter(sprintf('#shared-account-list a[href="/mail/account/%d"]', $this->account->id)));
    }

    /** An administrator's "always visible" wins over the member's choice. */
    public function testAnAlwaysVisibleMailboxCannotBeHidden(): void
    {
        $member = $this->member(alwaysVisible: true);
        $this->client->loginUser($member);

        $page = $this->client->request('GET', '/settings/accounts');
        self::assertCount(1, $page->filter('[data-shared-always-visible]'));

        $this->post('hidden', ['hidden' => '1']);
        self::assertResponseStatusCodeSame(400);
    }

    /**
     * In one of the member's inboxes, its mail is listed and counted there with
     * their own; taken out, or the share taken away, it is gone again.
     */
    public function testInAnInboxItIsListedAndCountedWithTheMembersOwn(): void
    {
        $this->thread('Order 4411 never arrived', unread: 1);
        $member = $this->member();
        $this->client->loginUser($member);

        $page = $this->client->request('GET', '/mail/inbox');
        self::assertStringNotContainsString('Order 4411 never arrived', $page->filter('#inbox-list-frame')->text());

        $this->post('inbox', ['inbox' => (string) $this->firstInboxOf($member)->id]);
        self::assertResponseIsSuccessful();

        $page = $this->client->request('GET', '/mail/inbox');
        self::assertStringContainsString('Order 4411 never arrived', $page->filter('#inbox-list-frame')->text());

        $this->client->request('GET', '/mail/sidebar/counts');
        $counts = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(1, $counts['inbox:' . $this->firstInboxOf($member)->id] ?? null);

        // The share goes; the member's row stays and lists nothing.
        $this->connection->executeStatement('DELETE FROM account_access WHERE account_id = ?', [$this->account->id]);
        $this->em->clear();

        $page = $this->client->request('GET', '/mail/inbox');
        self::assertStringNotContainsString('Order 4411 never arrived', $page->filter('#inbox-list-frame')->text());
    }

    public function testAnInboxThatIsNotTheMembersIsRefused(): void
    {
        $member = $this->member();
        $other  = $this->person('other');
        $this->client->loginUser($member);

        $this->post('inbox', ['inbox' => (string) $this->firstInboxOf($other)->id]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheOrderIsTheMembers(): void
    {
        $member  = $this->member();
        $second  = $this->seedAccount();
        $second->managed  = true;
        $second->nickname = 'Billing';
        $this->em->persist(AccountAccess::forUser($second, $member));
        $this->em->flush();

        $this->client->loginUser($member);
        $this->post('move', ['direction' => 'down']);

        $page  = $this->client->request('GET', '/mail/inbox');
        $names = $page->filter('#shared-account-list a[data-nav-tier="row"]')->each(static fn ($a): string => trim($a->text()));
        self::assertSame(['Billing', 'Helpdesk'], $names);
    }

    public function testNothingOfTheirsToKeepOnAMailboxNotSharedWithThem(): void
    {
        $this->client->loginUser($this->person('stranger'));
        $this->client->request('GET', '/account/shared/' . $this->account->id . '/edit');
        self::assertResponseStatusCodeSame(404);

        // The owner's own mailbox is not shared with them either.
        $this->client->loginUser($this->user);
        $this->client->request('GET', '/account/shared/' . $this->account->id . '/edit');
        self::assertResponseStatusCodeSame(404);
    }

    /** @param array<string, string> $fields */
    private function post(string $route, array $fields): void
    {
        $token = $this->csrf('shared-mailbox' . $this->account->id);

        $this->client->request('POST', sprintf('/account/shared/%d/%s', $this->account->id, $route), ['_token' => $token, ...$fields]);
    }

    private function member(bool $alwaysVisible = false, SendRight $send = SendRight::None): User
    {
        $member              = $this->person('member');
        $row                 = AccountAccess::forUser($this->account, $member);
        $row->mailRight      = MailRight::Organize;
        $row->sendRight      = $send;
        $row->alwaysVisible  = $alwaysVisible;

        $this->em->persist($row);
        $this->em->flush();

        return $member;
    }

    private function preference(User $member): ?SharedMailboxPreference
    {
        $this->em->clear();

        return static::getContainer()->get(SharedMailboxPreferenceRepository::class)->findOneBy(['account' => $this->account->id, 'usr' => $member->id]);
    }

    private function firstInboxOf(User $user): UnifiedInbox
    {
        return static::getContainer()->get(UnifiedInboxes::class)->first($user);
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

    /** A token in the session the browser carries, as SharedMailboxTest does it. */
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
