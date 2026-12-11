<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Task\Task;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\User\User\UserRepository;
use App\Security\UserChecker;
use App\Security\UserProvider;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\MailboxHolders;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Organisation mailboxes (#1092): a mailbox nobody owns. Its holder never
 * signs in and is never a person anywhere; everybody, the person it came
 * from included, reaches it through an access row; those with Manage edit
 * that list, and nobody edits the list of a person's own mailbox but an
 * administrator.
 *
 * The fixture's user owns a managed account with one thread, a calendar and
 * a task list of the account's.
 */
final class MailboxesNobodyOwnsTest extends WebTestCase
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

        $this->account->managed = true;
        $this->em->flush();

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testMakingItTheOrganisationsMovesEverythingToAHolderAndKeepsThePersonOnIt(): void
    {
        $thread = $this->thread('Order question');
        [$calendar, $event, $list, $task] = $this->collections();
        $admin  = $this->person('admin', true);

        $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/mailboxes');
        self::assertResponseIsSuccessful();

        $this->client->request('POST', sprintf('/admin/mailboxes/%d/convert', $this->account->id), [
            '_token' => $this->csrf('admin-organisation-mailbox-' . $this->account->id),
        ]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $account = $this->em->find(Account::class, $this->account->id);
        self::assertInstanceOf(Account::class, $account);
        self::assertTrue($account->isOrganisation);
        self::assertNotSame($this->user->id, $account->usr?->id);
        self::assertTrue($account->managed);
        self::assertTrue($account->ownsLabels);

        $holder = $account->usr;
        self::assertInstanceOf(User::class, $holder);

        foreach ([[Calendar::class, $calendar], [CalendarEvent::class, $event], [TaskList::class, $list], [Task::class, $task]] as [$class, $id]) {
            $row = $this->em->find($class, $id);
            self::assertSame($holder->id, $row?->usr?->id, $class . ' goes with the mailbox');
        }

        $row = $this->rows()->findOneBy(['account' => $account->id, 'usr' => $this->user->id]);
        self::assertInstanceOf(AccountAccess::class, $row);
        self::assertSame(MailRight::Organize, $row->mailRight);
        self::assertSame(SendRight::As, $row->sendRight);
        self::assertTrue($row->manage);

        // The person still reads it, now through the row.
        $person = $this->em->find(User::class, $this->user->id);
        self::assertInstanceOf(User::class, $person);
        $this->client->loginUser($person);
        $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertResponseIsSuccessful();

        // And it is listed as nobody's.
        $this->client->loginUser($this->em->find(User::class, $admin->id) ?? $admin);
        $page = $this->client->request('GET', '/admin/mailboxes');
        self::assertCount(1, $page->filter(sprintf('[data-admin-mailbox="%d"] [data-admin-mailbox-organisation]', $account->id)));
    }

    public function testTheHolderNeverSignsInAndIsNeverAPerson(): void
    {
        $users  = static::getContainer()->get(UserRepository::class);
        $before = $users->countUndeleted();

        $holder = $this->organisation();

        self::assertTrue($holder->mailboxHolder);
        self::assertSame($before, $users->countUndeleted());
        self::assertNotContains($holder, $users->findActiveOrderedByName());
        self::assertSame([], $users->findUndeletedByEmailIgnoringCase((string) $holder->email));

        $checker = static::getContainer()->get(UserChecker::class);

        try {
            $checker->checkPostAuth($holder);
            self::fail('A holder passed the sign-in check.');
        } catch (AccountStatusException) {
        }

        try {
            static::getContainer()->get(UserProvider::class)->refreshUser($holder);
            self::fail('A holder kept a session.');
        } catch (AuthenticationException) {
        }

        // Nobody to give a conversation to, either.
        self::assertFalse(static::getContainer()->get(MailboxAccess::class)->mayBeAssigned($holder, $this->account));
    }

    public function testWhoeverManagesItEditsItsAccessList(): void
    {
        $this->organisation();

        $manager = $this->person('manager');
        $reader  = $this->person('reader');
        $new     = $this->person('new');
        $this->share($manager, manage: true);
        $this->share($reader);

        $this->client->loginUser($manager);
        $page = $this->client->request('GET', '/settings/accounts');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter(sprintf('[data-shared-mailbox="%d"] [data-shared-access-editor]', $this->account->id)));

        $editor = $this->client->request('GET', sprintf('/mailbox/%d/access', $this->account->id));
        self::assertResponseIsSuccessful();
        // No key section: that stays with administrators.
        self::assertCount(0, $editor->filter('[data-controller~="admin--mailbox-key"]'));
        self::assertCount(1, $editor->filter(sprintf('form[action="/mailbox/%d/access/add"]', $this->account->id)));

        $this->client->request('POST', sprintf('/mailbox/%d/access/add', $this->account->id), [
            '_token' => $this->csrf('admin-mailbox-access-' . $this->account->id),
            'member' => 'user:' . $new->id,
        ]);
        self::assertResponseIsSuccessful();
        self::assertInstanceOf(AccountAccess::class, $this->rows()->findOneForUser($this->account, $new));

        // Without Manage, nothing.
        $this->client->loginUser($reader);
        $this->client->request('GET', sprintf('/mailbox/%d/access', $this->account->id));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', sprintf('/mailbox/%d/access/add', $this->account->id), [
            '_token' => $this->csrf('admin-mailbox-access-' . $this->account->id),
            'member' => 'user:' . $reader->id,
        ]);
        self::assertResponseStatusCodeSame(404);
    }

    /** Manage on a person's mailbox passes nothing on: only an administrator edits its list. */
    public function testManageOnAPersonsMailboxDoesNotOpenItsAccessList(): void
    {
        $manager = $this->person('manager');
        $this->share($manager, manage: true);

        $this->client->loginUser($manager);
        $this->client->request('GET', sprintf('/mailbox/%d/access', $this->account->id));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', sprintf('/admin/mailboxes/%d/access', $this->account->id));
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAdministratorAddsChangesAndRemovesOne(): void
    {
        $admin = $this->person('admin', true);
        $this->client->loginUser($admin);

        $form = $this->client->request('GET', '/admin/mailboxes/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $form->filter('[data-organisation-note]'));

        $this->organisation();
        $member = $this->person('member');
        $this->share($member);

        $this->client->request('GET', sprintf('/admin/mailboxes/%d/edit', $this->account->id));
        self::assertResponseIsSuccessful();

        $this->client->request('POST', sprintf('/admin/mailboxes/%d/remove', $this->account->id), [
            '_token' => $this->csrf('admin-organisation-mailbox-' . $this->account->id),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->rows()->findBy(['account' => $this->account->id]));

        // A person's mailbox is not removed from here. (The removal cleared
        // what this test held.)
        $this->user     = $this->em->find(User::class, $this->user->id) ?? $this->user;
        $other          = $this->seedAccount();
        $other->managed = true;
        $this->em->flush();

        $this->client->request('POST', sprintf('/admin/mailboxes/%d/remove', $other->id), [
            '_token' => $this->csrf('admin-organisation-mailbox-' . $other->id),
        ]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMemberCannotReachTheAdministratorsForms(): void
    {
        $this->organisation();
        $manager = $this->person('manager');
        $this->share($manager, manage: true);

        $this->client->loginUser($manager);

        foreach (['/admin/mailboxes/new', sprintf('/admin/mailboxes/%d/edit', $this->account->id)] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    /** The fixture's account made the organisation's; the holder is returned. */
    private function organisation(): User
    {
        $holder = static::getContainer()->get(MailboxHolders::class)->convert($this->account);

        // Out of the picture for these tests: the person it came from.
        $row = $this->rows()->findOneForUser($this->account, $this->user);

        if (null !== $row) {
            $this->em->remove($row);
            $this->em->flush();
        }

        return $holder;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private function collections(): array
    {
        $now = new \DateTimeImmutable();

        $calendar          = new Calendar();
        $calendar->usr     = $this->user;
        $calendar->account = $this->account;
        $calendar->name    = 'Orders';
        $this->em->persist($calendar);

        $event           = new CalendarEvent();
        $event->calendar = $calendar;
        $event->usr      = $this->user;
        $event->uid      = uniqid('event-', true);
        $event->title    = 'Delivery';
        $event->startsAt = $now;
        $event->endsAt   = $now->modify('+1 hour');
        $this->em->persist($event);

        $list          = new TaskList();
        $list->usr     = $this->user;
        $list->account = $this->account;
        $list->name    = 'Orders';
        $this->em->persist($list);

        $task           = new Task();
        $task->taskList = $list;
        $task->usr      = $this->user;
        $task->uid      = uniqid('task-', true);
        $task->title    = 'Ship it';
        $this->em->persist($task);

        $this->em->flush();

        return [(int) $calendar->id, (int) $event->id, (int) $list->id, (int) $task->id];
    }

    private function share(User $member, MailRight $mail = MailRight::Read, bool $manage = false): void
    {
        $row            = AccountAccess::forUser($this->account, $member);
        $row->mailRight = $mail;
        $row->manage    = $manage;

        $this->em->persist($row);
        $this->em->flush();
    }

    private function person(string $tag, bool $admin = false): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Organisation';
        $user->roles     = true === $admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function rows(): AccountAccessRepository
    {
        return static::getContainer()->get(AccountAccessRepository::class);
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
