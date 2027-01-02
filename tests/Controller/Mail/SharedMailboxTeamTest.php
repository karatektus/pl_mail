<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\MailboxActivity;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a shared mailbox's members see of each other (#980). Step 1 (#1050):
 * who answered a conversation, and who started and last edited its draft —
 * for the members and the owner, only while the mailbox is shared. Step 2
 * (#1051): giving a conversation to somebody.
 */
final class SharedMailboxTeamTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private User $member;
    private AccountAccess $access;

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

        $this->member                = new User();
        $this->member->email         = 'member-' . uniqid('', true) . '@example.test';
        $this->member->nameFirst     = 'Chris';
        $this->member->nameLast      = 'Weber';
        $this->member->roles         = ['ROLE_USER'];
        $this->member->password      = 'x';
        $this->em->persist($this->member);

        $this->access            = AccountAccess::forUser($this->account, $this->member);
        $this->access->mailRight = MailRight::Read;
        $this->access->sendRight = SendRight::OnBehalf;
        $this->em->persist($this->access);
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

    public function testMembersSeeWhoAnswered(): void
    {
        $thread = $this->thread('Delivery address');
        $this->reply($thread, $this->member, onBehalf: true);
        // Rows read from the database, as a real request draws them.
        $this->em->clear();

        $this->client->loginUser($this->user);

        $list = $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertResponseIsSuccessful();
        $chip = $list->filter(sprintf('[data-row-answered-by="%d"]', $this->member->id));
        self::assertCount(1, $chip);
        self::assertStringContainsString('Answered by Chris', $chip->text());

        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        $line = $page->filter(sprintf('[data-answered-by="%d"]', $this->member->id));
        self::assertCount(1, $line);
        self::assertStringContainsString('Answered by Chris Weber, on behalf (Sender: ' . $this->member->email . ')', $line->text());
        self::assertStringContainsString('only members see this', $line->text());

        // The member sees themselves as "you", and a send as the mailbox says so.
        $this->em->clear();
        $this->client->loginUser($this->em->find(User::class, $this->member->id) ?? self::fail());
        $this->connection->executeStatement('UPDATE message SET sent_on_behalf = false WHERE sent_by_id = ?', [$this->member->id]);

        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertStringContainsString('Answered by you, as the mailbox', $page->filter('[data-answered-by]')->text());
    }

    public function testADraftSaysWhoStartedItAndWhoLastEditedIt(): void
    {
        $thread = $this->thread('Order 4411');
        $draft  = $this->reply($thread, $this->member, draft: true);

        $draft->startedBy = $this->user;
        $this->em->flush();
        $this->em->clear();

        $this->client->loginUser($this->member);

        $list = $this->client->request('GET', '/mail/account/' . $this->account->id);
        $chip = $list->filter(sprintf('[data-row-draft-by="%d"]', $this->user->id));
        self::assertCount(1, $chip);
        self::assertStringContainsString('Draft · ' . $this->user->nameFirst, $chip->text());

        $page    = $this->client->request('GET', '/mail/thread/' . $thread->id);
        $authors = $page->filter('[data-draft-authors]');
        self::assertCount(1, $authors);
        self::assertStringContainsString('Started by ' . $this->user->nameFirst, $authors->text());
        self::assertStringContainsString('last edited by you', $authors->text());
    }

    /** Somebody's own mailbox, or a share that ended, shows none of it. */
    public function testAMailboxThatIsNotSharedShowsNothing(): void
    {
        $thread = $this->thread('Delivery address');
        $this->reply($thread, $this->user);
        $this->reply($thread, $this->user, draft: true);

        $this->em->remove($this->access);
        $this->em->flush();

        $this->client->loginUser($this->user);

        $list = $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertCount(0, $list->filter('[data-row-team] > *'));

        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(0, $page->filter('[data-answered-by], [data-draft-authors]'));
    }

    /** A save keeps whoever started the draft and moves only the last editor. */
    public function testSavingADraftKeepsItsStarter(): void
    {
        $draft          = new Message();
        $draft->sentBy  = $this->user;
        $persister      = static::getContainer()->get(\App\Service\Mail\DraftPersister::class);
        $draft->subject = 'Started here';
        $persister->save($draft, $this->account);

        $draft->sentBy = $this->member;
        $persister->save($draft, $this->account);

        self::assertSame($this->user, $draft->startedBy);
        self::assertSame($this->member, $draft->sentBy);
    }

    /**
     * Step 2 (#1051): anybody who may send gives the conversation to the owner
     * or a member who may send; the menu, the warning and the row are
     * redrawn, and the mailbox's activity says who gave it to whom.
     */
    public function testASenderAssignsAConversation(): void
    {
        $thread = $this->thread('Refund for a duplicate charge');

        $this->client->loginUser($this->member);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        $menu = $page->filter('[data-thread-assignee]');
        self::assertCount(1, $menu);
        self::assertCount(1, $menu->filter(sprintf('[data-assign-to="%d"]', $this->user->id)), 'the owner');
        self::assertCount(1, $menu->filter(sprintf('[data-assign-to="%d"]', $this->member->id)), 'the member who may send');

        $token = (string) $menu->filter('input[name="_token"]')->attr('value');
        $state = $this->threadState();
        $this->client->request('POST', sprintf('/mail/thread/%d/assign', $thread->id), ['_token' => $token, 'assignee' => (string) $this->member->id], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        self::assertResponseIsSuccessful();
        self::assertSame([(string) $thread->id], $this->threadsChangedSince($state), 'the others\' apps are told (#1281)');
        $stream = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('target="thread_assignee_' . $thread->id . '"', $stream);
        self::assertStringContainsString('data-row-assignee="' . $this->member->id . '"', $stream);

        $this->em->clear();
        self::assertSame($this->member->id, $this->em->find(MessageThread::class, $thread->id)?->assignee?->id);

        $entry = $this->em->getRepository(MailboxActivity::class)->findOneBy(['account' => $this->account->id, 'action' => MailboxActivityAction::Assigned]);
        self::assertNotNull($entry);
        self::assertSame('Chris Weber', $entry->detail);

        $list = $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertCount(1, $list->filter(sprintf('[data-row-assignee="%d"]', $this->member->id)));

        // Nobody, logged as taken from the member.
        $state = $this->threadState();
        $this->client->request('POST', sprintf('/mail/thread/%d/assign', $thread->id), ['_token' => $token, 'assignee' => '']);
        self::assertResponseRedirects('/mail/thread/' . $thread->id);
        self::assertSame([(string) $thread->id], $this->threadsChangedSince($state));
        $this->em->clear();
        self::assertNull($this->em->find(MessageThread::class, $thread->id)?->assignee);
        self::assertNotNull($this->em->getRepository(MailboxActivity::class)->findOneBy(['account' => $this->account->id, 'action' => MailboxActivityAction::Unassigned]));
    }

    public function testOnlySendersAssignAndAreAssigned(): void
    {
        $thread = $this->thread('Partnership enquiry');

        $this->access->sendRight = SendRight::None;
        $this->em->flush();

        // The owner may not give it to a member who only reads…
        $this->client->loginUser($this->user);
        $page  = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(0, $page->filter(sprintf('[data-assign-to="%d"]', $this->member->id)));
        $token = (string) $page->filter('[data-thread-assignee] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/mail/thread/%d/assign', $thread->id), ['_token' => $token, 'assignee' => (string) $this->member->id]);
        self::assertResponseStatusCodeSame(422);

        // …who sees whom it is given to, without the menu, and may not change it.
        $this->client->request('POST', sprintf('/mail/thread/%d/assign', $thread->id), ['_token' => $token, 'assignee' => (string) $this->user->id]);
        self::assertResponseRedirects();

        $this->client->loginUser($this->member);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(0, $page->filter('[data-assign-to]'));
        self::assertCount(1, $page->filter(sprintf('[data-thread-assignee="%d"]', $this->user->id)));

        $this->client->request('POST', sprintf('/mail/thread/%d/assign', $thread->id), ['_token' => $token, 'assignee' => '']);
        self::assertResponseStatusCodeSame(403);
    }

    /** Somebody who lost access keeps the conversation, and it says so. */
    public function testAnAssigneeWithoutAccessIsFlagged(): void
    {
        $thread           = $this->thread('Order 4411');
        $thread->assignee = $this->member;
        $this->access->sendRight = SendRight::None;
        $this->em->flush();

        $this->client->loginUser($this->user);

        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(1, $page->filter('[data-assignee-lost]'));
        self::assertStringContainsString('Chris Weber', $page->filter('[data-assignee-lost]')->text());

        $list = $this->client->request('GET', '/mail/account/' . $this->account->id);
        self::assertCount(1, $list->filter('[data-row-assignee-lost]'));
    }

    public function testAMailboxThatIsNotSharedIsNotAssigned(): void
    {
        $thread = $this->thread('Order 4411');

        $this->client->loginUser($this->user);
        $page  = $this->client->request('GET', '/mail/thread/' . $thread->id);
        $token = (string) $page->filter('[data-thread-assignee] input[name="_token"]')->attr('value');

        $this->em->remove($this->access);
        $this->em->flush();

        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(0, $page->filter('[data-thread-assignee]'));

        $this->client->request('POST', sprintf('/mail/thread/%d/assign', $thread->id), ['_token' => $token, 'assignee' => (string) $this->user->id]);
        self::assertResponseStatusCodeSame(404);
    }

    /** A person removed gives their conversations back to nobody. */
    public function testRemovingAPersonUnassignsTheirConversations(): void
    {
        $thread           = $this->thread('Order 4411');
        $thread->assignee = $this->member;
        $this->em->flush();

        $admin           = new User();
        $admin->email    = 'admin-' . uniqid('', true) . '@example.test';
        $admin->nameFirst = 'Ada';
        $admin->nameLast  = 'Admin';
        $admin->roles    = ['ROLE_USER', 'ROLE_ADMIN'];
        $admin->password = 'x';
        $this->em->persist($admin);
        $this->em->flush();

        $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/users');
        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);
        $token = (string) static::getContainer()->get('security.csrf.token_manager')->getToken('admin-user-delete-' . $this->member->id);
        $stack->pop();
        $state = $this->threadState();

        $this->client->request('POST', sprintf('/admin/users/%d/delete', $this->member->id), ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertSame([(string) $thread->id], $this->threadsChangedSince($state), 'the others\' apps are told (#1281)');

        $this->em->clear();
        self::assertNull($this->em->find(MessageThread::class, $thread->id)?->assignee);
    }

    private function threadState(): string
    {
        return static::getContainer()->get(StateManager::class)->stateFor((int) $this->account->id, JmapObjectType::Thread);
    }

    /** @return list<string> */
    private function threadsChangedSince(string $state): array
    {
        return static::getContainer()->get(StateManager::class)->changesSince((int) $this->account->id, JmapObjectType::Thread, $state)->updated;
    }

    private function reply(MessageThread $thread, User $writer, bool $onBehalf = false, bool $draft = false): Message
    {
        $role  = $draft ? LabelRole::Drafts : LabelRole::Sent;
        $label = $this->seedLabel($draft ? 'Drafts' : 'Sent', $role);

        $message               = new Message();
        $message->account      = $this->account;
        $message->thread       = $thread;
        $message->subject      = 'Re: ' . $thread->subject;
        $message->fromAddress  = (string) $this->account->email;
        $message->bodyText     = 'Thanks for writing in.';
        $message->receivedAt   = new DateTimeImmutable('+1 minute');
        $message->sentAt       = $draft ? null : $message->receivedAt;
        $message->seenAt       = $message->receivedAt;
        $message->flags        = $draft ? [MessageFlag::DRAFT->value] : [];
        $message->sentBy       = $writer;
        $message->startedBy    = $writer;
        $message->sentOnBehalf = $onBehalf;
        $message->hasAttachments = false;
        $message->addLabel($label);

        $thread->addMessage($message);
        $thread->messageCount = $thread->messages->count();
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
