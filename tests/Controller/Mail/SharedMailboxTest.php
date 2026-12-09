<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Label\Label;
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
 * their unified inbox; turning team features off takes it away. Step 2a
 * (#993): writing follows the rights, the pane draws only what they allow,
 * the sidebar row counts its unread, and search reaches it.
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

        $group = new Group(uniqid('Support ', true));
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

    /** Read alone changes nothing: not the read state, not where the mail is (#993). */
    public function testAReadOnlyMemberChangesNothing(): void
    {
        $thread = $this->thread('Shared order question', unread: 1);
        $member = $this->person('member');
        $this->share($member);

        $this->client->loginUser($member);

        foreach (['read' => ['read' => true], 'archive' => [], 'star' => [], 'trash' => []] as $action => $body) {
            $this->act($thread->id, $action, $body);
            self::assertResponseStatusCodeSame(403, $action);
        }

        $this->bulk('archive', [$thread->id]);
        self::assertResponseStatusCodeSame(403);
    }

    /** Organize: archive, star, read — the owner's own folders, not the member's. */
    public function testAnOrganizingMemberOrganizes(): void
    {
        $thread  = $this->thread('Shared order question', unread: 1);
        $archive = $this->seedLabel('Archive', LabelRole::Archive);
        $member  = $this->person('member');
        $this->share($member, MailRight::Organize);

        $this->client->loginUser($member);

        $this->act($thread->id, 'read', ['read' => true]);
        self::assertResponseIsSuccessful();

        $this->act($thread->id, 'star');
        self::assertResponseIsSuccessful();

        $this->bulk('archive', [$thread->id]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $labels = $this->connection->fetchFirstColumn(
            'SELECT label_id FROM thread_label WHERE message_thread_id = ?',
            [$thread->id],
        );

        self::assertContains($archive->id, array_map(intval(...), $labels));
        self::assertNotNull($this->connection->fetchOne('SELECT starred_at FROM message_thread WHERE id = ?', [$thread->id]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT unread_count FROM message_thread WHERE id = ?', [$thread->id]));
    }

    /** The Undo on that archive puts it back, the owner's labels and all. */
    public function testAnOrganizingMemberUndoes(): void
    {
        $thread = $this->thread('Shared order question');
        // On the message as well, as ingest puts it: a thread's labels are its
        // messages', and Undo restores the messages'.
        $thread->messages->first()->addLabel($this->inbox);
        $this->seedLabel('Archive', LabelRole::Archive);
        $member = $this->person('member');
        $this->share($member, MailRight::Organize);

        $this->client->loginUser($member);
        $this->act($thread->id, 'archive');
        self::assertResponseIsSuccessful();

        self::assertSame(1, preg_match('~/status/undo/([a-f0-9]{32})~', (string) $this->client->getResponse()->getContent(), $match));

        $token = $this->csrf('ajax');
        $this->client->request('POST', '/status/undo/' . $match[1], [], [], ['HTTP_X-CSRF-Token' => $token]);
        self::assertResponseIsSuccessful();

        $labels = array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT label_id FROM thread_label WHERE message_thread_id = ?',
            [$thread->id],
        ));
        self::assertContains($this->inbox->id, $labels);
    }

    /** Sending allows read and unread — a reply marks it answered anyway — and nothing more. */
    public function testASendingMemberMarksReadButDoesNotOrganize(): void
    {
        $thread = $this->thread('Shared order question', unread: 1);
        $member = $this->person('member');
        $this->share($member, MailRight::Read, SendRight::OnBehalf);

        $this->client->loginUser($member);

        $this->act($thread->id, 'read', ['read' => true]);
        self::assertResponseIsSuccessful();

        $this->act($thread->id, 'archive');
        self::assertResponseStatusCodeSame(403);
    }

    /** A member's own label has no place on somebody else's mail until labels are the mailbox's. */
    public function testLabelsStayTheOwners(): void
    {
        $thread = $this->thread('Shared order question');
        $member = $this->person('member');
        $this->share($member, MailRight::Organize);

        $label            = new Label();
        $label->usr       = $member;
        $label->name      = 'Mine';
        $label->isVisible = true;
        $this->em->persist($label);
        $this->em->flush();

        $this->client->loginUser($member);

        $this->act($thread->id, 'label', ['labelId' => $label->id, 'attach' => true]);
        self::assertResponseStatusCodeSame(403);

        $this->bulk('label', [$thread->id], ['labelId' => $label->id]);
        self::assertResponseStatusCodeSame(403);
    }

    /** The pane draws what the rights allow, says why, and does not mark read for a reader. */
    public function testTheReadingPaneFollowsTheRights(): void
    {
        $thread = $this->thread('Shared order question', unread: 1);
        $reader = $this->person('reader');
        $this->share($reader);

        $this->client->loginUser($reader);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-action*="mail--message-actions#archive"]'));
        self::assertCount(0, $page->filter('[data-action*="mail--message-actions#markUnread"]'));
        // Replying needs the Draft right; forwarding only reading (#1008).
        self::assertCount(0, $page->filter('[data-reply-zone] [data-shortcut="reply"], [data-reply-zone] [data-shortcut="reply-all"]'));
        self::assertCount(1, $page->filter('[data-reply-zone] [data-shortcut="forward"]'));
        self::assertCount(1, $page->filter('[data-shared-rights]'));
        self::assertSame('-1', $page->filter('[data-mail--thread-read-delay-value]')->attr('data-mail--thread-read-delay-value'));

        $organizer = $this->person('organizer');
        $this->share($organizer, MailRight::Organize);

        $this->client->loginUser($organizer);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);

        self::assertGreaterThan(0, $page->filter('[data-action*="mail--message-actions#archive"]')->count());
        self::assertGreaterThan(0, $page->filter('[data-action*="mail--message-actions#markUnread"]')->count());
    }

    /** The shared row carries its own unread, on the page and in the live counts. */
    public function testTheSharedRowCountsItsUnread(): void
    {
        $this->thread('Shared order question', unread: 1);
        $this->thread('Shared and read');
        $member = $this->person('member');
        $this->share($member);

        $this->client->loginUser($member);
        $page = $this->client->request('GET', '/mail/inbox');

        $key = 'shared:' . $this->account->id;
        self::assertSame('1', trim($page->filter(sprintf('#shared-account-list [data-count-key="%s"]', $key))->text()));

        $this->client->request('GET', '/mail/sidebar/counts');
        $counts = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(1, $counts[$key] ?? null);
    }

    public function testSearchFindsSharedMail(): void
    {
        $this->thread('Quarterly Zebrafish report');
        $member = $this->person('member');
        $this->share($member);

        $this->client->loginUser($member);
        $this->client->request('GET', '/mail/search?q=Zebrafish');
        self::assertStringContainsString('Quarterly Zebrafish report', (string) $this->client->getResponse()->getContent());

        $this->client->loginUser($this->person('stranger'));
        $this->client->request('GET', '/mail/search?q=Zebrafish');
        self::assertStringNotContainsString('Quarterly Zebrafish report', (string) $this->client->getResponse()->getContent());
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

    /** The activity log (#1010): archiving, binning and deleting for good, under the member who did each. */
    public function testMailActionsInASharedMailboxAreLogged(): void
    {
        $thread = $this->thread('Shared order question');
        $this->seedLabel('Archive', LabelRole::Archive);
        $this->seedLabel('Trash', LabelRole::Trash);
        $member = $this->person('member');
        $member->deleteNowButtons = true;
        $this->share($member, MailRight::Organize);

        $this->client->loginUser($member);

        foreach (['archive', 'trash', 'purge'] as $action) {
            $this->act($thread->id, $action);
            self::assertResponseIsSuccessful($action);
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT action, actor_id, actor_name, subject FROM mailbox_activity WHERE account_id = ? ORDER BY id',
            [$this->account->id],
        );

        self::assertSame(['archived', 'trashed', 'deleted'], array_column($rows, 'action'));
        self::assertSame([$member->id, $member->id, $member->id], array_map(intval(...), array_column($rows, 'actor_id')));
        self::assertSame('Member Shared', $rows[0]['actor_name']);
        self::assertSame('Shared order question', $rows[0]['subject']);
    }

    /** A mailbox nobody shares keeps no log. */
    public function testAMailboxNobodySharesLogsNothing(): void
    {
        $thread = $this->thread('Shared order question');
        $this->seedLabel('Archive', LabelRole::Archive);

        $this->client->loginUser($this->user);
        $this->act($thread->id, 'archive');
        self::assertResponseIsSuccessful();

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM mailbox_activity WHERE account_id = ?', [$this->account->id]));
    }

    /** @param array<string, mixed> $body */
    private function act(int $threadId, string $action, array $body = []): void
    {
        $token = $this->csrf('ajax');

        $this->client->request('POST', sprintf('/status/thread/%d/%s', $threadId, $action), [], [], [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_X-CSRF-Token' => $token,
        ], (string) json_encode($body));
    }

    /**
     * @param list<int>            $ids
     * @param array<string, mixed> $extra
     */
    private function bulk(string $action, array $ids, array $extra = []): void
    {
        $token = $this->csrf('ajax');

        $this->client->request('POST', '/status/bulk/' . $action, [], [], [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_X-CSRF-Token' => $token,
        ], (string) json_encode(['ids' => $ids, 'type' => 'thread', ...$extra]));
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
