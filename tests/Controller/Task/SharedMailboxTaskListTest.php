<?php

declare(strict_types=1);

namespace App\Tests\Controller\Task;

use App\Domain\DTO\Task\TaskDraft;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Task\Task;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Repository\Task\TaskRepository;
use App\Service\System\InstanceSwitches;
use App\Service\Task\TaskWriter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Task lists of shared mailboxes (#1023): Read opens the list locked, Organize
 * adds, edits and ticks its tasks, which stay the mailbox owner's; the list is
 * apart from the member's own, and out of their My Day and All; team features
 * off takes it away.
 */
final class SharedMailboxTaskListTest extends WebTestCase
{
    private const string TITLE = 'Call the courier';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $owner;
    private Account $mailbox;
    private TaskList $list;
    private Task $task;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->owner = $this->person('owner');

        $this->mailbox                 = new Account();
        $this->mailbox->usr            = $this->owner;
        $this->mailbox->name           = 'Support';
        $this->mailbox->email          = uniqid('support-', true) . '@example.test';
        $this->mailbox->username       = uniqid('support-', true);
        $this->mailbox->imapHost       = 'imap.example.test';
        $this->mailbox->imapPort       = 993;
        $this->mailbox->imapEncryption = 'ssl';
        $this->mailbox->authType       = 'password';
        $this->mailbox->mailEnabled    = true;
        $this->mailbox->managed        = true;
        $this->em->persist($this->mailbox);

        $this->list          = new TaskList();
        $this->list->usr     = $this->owner;
        $this->list->account = $this->mailbox;
        $this->list->name    = 'Courier';
        $this->em->persist($this->list);
        $this->em->flush();

        $this->task = $container->get(TaskWriter::class)->create($this->owner, $this->list, new TaskDraft(self::TITLE));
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

    public function testAReadMemberOpensTheListLockedAndChangesNothing(): void
    {
        $member = $this->person('reader');
        $this->share($member, MailRight::Read);
        $this->client->loginUser($member);

        $all = $this->client->request('GET', '/tasks?view=lists');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $all->filter(sprintf('[data-tasks-shared-list="%d"] [data-tasks-shared-locked]', $this->list->id)));

        $list = $this->client->request('GET', '/tasks?view=lists&list=' . $this->list->id);
        self::assertStringContainsString(self::TITLE, $list->text());
        self::assertCount(1, $list->filter('[data-tasks-read-only]'));
        self::assertCount(0, $list->filter('form[action="/tasks/quick-add"]'));

        // Opens to read, and nothing to save.
        $editor = $this->client->request('GET', sprintf('/tasks/%d/edit', $this->task->id));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $editor->filter('footer button[type="submit"][form="task-editor"]:not([formaction])'));

        $this->client->request('POST', sprintf('/tasks/%d/toggle', $this->task->id), ['_token' => $this->token('tasks_toggle')]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/tasks/save', ['_token' => $this->token('tasks_editor'), 'taskId' => $this->task->id, 'title' => 'Renamed']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', sprintf('/tasks/%d/delete', $this->task->id), ['_token' => $this->token('tasks_editor')]);
        self::assertResponseStatusCodeSame(403);

        // A quick add aimed at it lands on their own list instead.
        $this->client->request('POST', '/tasks/quick-add', ['_token' => $this->token('tasks_quick_add'), 'title' => 'Aimed at the mailbox', 'listId' => $this->list->id]);
        self::assertNull($this->tasks()->findOneBy(['taskList' => $this->list->id, 'title' => 'Aimed at the mailbox']));
    }

    public function testAnOrganizeMemberWritesTasksThatStayTheOwners(): void
    {
        $member = $this->person('organizer');
        $this->share($member, MailRight::Organize);
        $this->client->loginUser($member);

        $list = $this->client->request('GET', '/tasks?view=lists&list=' . $this->list->id);
        self::assertCount(1, $list->filter(sprintf('form[action="/tasks/quick-add"] input[name="listId"][value="%d"]', $this->list->id)));

        $this->client->submit($list->filter('form[action="/tasks/quick-add"]')->form(['title' => 'Book the van']));

        $added = $this->tasks()->findOneBy(['taskList' => $this->list->id, 'title' => 'Book the van']);
        self::assertNotNull($added);
        self::assertSame($this->owner->id, $added->usr->id, 'the mailbox owner\'s, like every task on it');

        $this->client->request('POST', sprintf('/tasks/%d/toggle', $this->task->id), ['_token' => $this->token('tasks_toggle')]);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertFalse($this->tasks()->find($this->task->id)?->status->isOpen());

        // Its editor keeps it on its list: none of the member's own is offered.
        $editor = $this->client->request('GET', sprintf('/tasks/%d/edit', $added->id));
        self::assertCount(0, $editor->filter('select[name="listId"] option')->reduce(
            fn ($option): bool => (int) $option->attr('value') !== $this->list->id,
        ));

        // And My Day and All stay theirs alone.
        $all = $this->client->request('GET', '/tasks?view=lists');
        self::assertStringNotContainsString('Book the van', $all->filter('[data-tasks-page]')->text() . '');
    }

    public function testAStrangerAndTeamFeaturesOffSeeNothing(): void
    {
        $this->client->loginUser($this->person('stranger'));

        $page = $this->client->request('GET', '/tasks?view=lists&list=' . $this->list->id);
        self::assertStringNotContainsString(self::TITLE, $page->text());
        self::assertCount(0, $page->filter('[data-tasks-shared-lists]'));

        $this->client->request('GET', sprintf('/tasks/%d/edit', $this->task->id));
        self::assertResponseStatusCodeSame(403);

        $member = $this->person('paused');
        $this->share($member, MailRight::Organize);
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->client->loginUser($member);

        $page = $this->client->request('GET', '/tasks?view=lists&list=' . $this->list->id);
        self::assertStringNotContainsString(self::TITLE, $page->text());

        $this->client->request('POST', sprintf('/tasks/%d/toggle', $this->task->id), ['_token' => $this->token('tasks_toggle')]);
        self::assertResponseStatusCodeSame(403);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function tasks(): TaskRepository
    {
        return static::getContainer()->get(TaskRepository::class);
    }

    private function share(User $member, MailRight $mail): void
    {
        // Re-read: each request through the browser clears the entity manager.
        $mailbox = $this->em->find(Account::class, $this->mailbox->id);
        $member  = $this->em->find(User::class, $member->id);
        self::assertNotNull($mailbox);
        self::assertNotNull($member);

        $row            = AccountAccess::forUser($mailbox, $member);
        $row->mailRight = $mail;
        $row->sendRight = SendRight::None;

        $this->em->persist($row);
        $this->em->flush();
    }

    private function person(string $tag): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Tasks';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** A token in the session the browser carries, as TaskControllerTest does it. */
    private function token(string $id): string
    {
        $this->client->request('GET', '/tasks');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $stack->pop();
        }
    }
}
