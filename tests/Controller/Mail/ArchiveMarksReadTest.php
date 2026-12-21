<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Archiving marks mail read for somebody who asked for that, and for nobody else.
 *
 * Through the routes rather than the service, because the claim is about every
 * way a person archives: one row, a selection, one email of a conversation and
 * a drop on Archive. The Undo is half of it. It has to make unread again what
 * the archive made read, and nothing that was read already.
 */
final class ArchiveMarksReadTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private Label $archive;
    private string $token;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
        $this->archive = $this->seedLabel('Archive', LabelRole::Archive);

        $this->client->loginUser($this->user);
        $this->token = (string) $this->client->request('GET', '/mail/inbox')->filter('meta[name="csrf-token"]')->attr('content');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function waysToArchive(): iterable
    {
        yield 'the row'            => ['row'];
        yield 'one email'          => ['email'];
        yield 'a selection'        => ['bulk'];
        yield 'a drop on Archive'  => ['drop'];
    }

    #[DataProvider('waysToArchive')]
    public function testArchivingLeavesUnreadMailUnreadByDefault(string $way): void
    {
        $thread = $this->inboxThread(unread: 1);

        $this->archive($way, $thread);

        self::assertFalse($this->inInbox($thread), 'presence companion: the archive did happen');
        self::assertSame(1, $this->fresh($thread)->unreadCount);
    }

    #[DataProvider('waysToArchive')]
    public function testArchivingMarksReadWhenAskedToAndUndoTakesItBack(string $way): void
    {
        $this->turnOn();
        $thread = $this->inboxThread(unread: 1);

        $this->archive($way, $thread);
        $undo = $this->undoUrl();

        self::assertFalse($this->inInbox($thread));
        self::assertSame(0, $this->fresh($thread)->unreadCount);
        self::assertNotNull($this->messageOf($thread)->seenAt);

        $this->post($undo, []);

        self::assertTrue($this->inInbox($thread), 'the Undo puts it back');
        self::assertSame(1, $this->fresh($thread)->unreadCount, 'and unread again');
        self::assertNull($this->messageOf($thread)->seenAt);
    }

    public function testUndoLeavesWhatWasReadBeforeTheArchiveRead(): void
    {
        $this->turnOn();
        $unread = $this->inboxThread(unread: 1);
        $read   = $this->inboxThread(unread: 0);

        $this->post('/status/bulk/archive', ['ids' => [$unread->id, $read->id]]);
        $this->post($this->undoUrl(), []);

        self::assertSame(1, $this->fresh($unread)->unreadCount);
        self::assertSame(0, $this->fresh($read)->unreadCount);
    }

    /** In a shared mailbox it is the choice of whoever archives, not the owner's. */
    public function testInASharedMailboxTheArchiversChoiceDecides(): void
    {
        $this->turnOn();
        $left   = $this->inboxThread(unread: 1);
        $read   = $this->inboxThread(unread: 1);
        $member = $this->member();
        $this->client->loginUser($member);
        $this->token = (string) $this->client->request('GET', '/mail/inbox')->filter('meta[name="csrf-token"]')->attr('content');

        $this->archive('row', $left);

        self::assertFalse($this->inInbox($left), 'presence companion: the member archived it');
        self::assertSame(1, $this->fresh($left)->unreadCount, 'the owner asked for it, the member did not');

        $member = $this->em->find(User::class, $member->id);
        self::assertNotNull($member);
        $member->archiveMarksRead = true;
        $owner = $this->em->find(User::class, $this->user->id);
        self::assertNotNull($owner);
        $owner->archiveMarksRead = false;
        $this->em->flush();

        $this->archive('row', $read);

        self::assertSame(0, $this->fresh($read)->unreadCount, 'the member asked for it');
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function turnOn(): void
    {
        $this->user->archiveMarksRead = true;
        $this->em->flush();
    }

    private function member(): User
    {
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);

        $user            = new User();
        $user->email     = 'member-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Member';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $row            = AccountAccess::forUser($this->em->find(Account::class, $this->account->id) ?? $this->account, $user);
        $row->mailRight = MailRight::Organize;
        $this->em->persist($row);
        $this->em->flush();

        return $user;
    }

    private function inboxThread(int $unread): MessageThread
    {
        $thread = $this->thread('Filed ' . uniqid(), unread: $unread);

        foreach ($thread->messages as $message) {
            $message->addLabel($this->inbox);
        }

        $this->em->flush();

        return $thread;
    }

    private function archive(string $way, MessageThread $thread): void
    {
        $email = (int) $this->messageOf($thread)->id;

        match ($way) {
            'row'   => $this->post(sprintf('/status/thread/%d/archive', $thread->id), []),
            'email' => $this->post(sprintf('/status/message/%d/archive', $email), []),
            'bulk'  => $this->post('/status/bulk/archive', ['ids' => [$thread->id]]),
            default => $this->post('/status/bulk/move', ['ids' => [$thread->id], 'labelId' => $this->archive->id, 'scope' => 'inbox']),
        };
    }

    private function undoUrl(): string
    {
        self::assertSame(1, preg_match('#/status/undo/[a-f0-9]{32}#', (string) $this->client->getResponse()->getContent(), $found), 'the answer offers an Undo');

        return $found[0];
    }

    private function inInbox(MessageThread $thread): bool
    {
        return $this->messageOf($thread)->labels->exists(static fn (int $key, Label $label): bool => LabelRole::Inbox === $label->role);
    }

    private function messageOf(MessageThread $thread): Message
    {
        $message = $this->fresh($thread)->messages->first();
        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    /** Read from the database, not from the object the request changed. */
    private function fresh(MessageThread $thread): MessageThread
    {
        $this->em->clear();

        $fresh = $this->em->find(MessageThread::class, $thread->id);
        self::assertNotNull($fresh);

        return $fresh;
    }

    /** @param array<string, mixed> $body */
    private function post(string $url, array $body): void
    {
        $this->client->request(
            'POST',
            $url,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token],
            content: json_encode((object) $body, JSON_THROW_ON_ERROR),
        );

        self::assertResponseIsSuccessful();
    }
}
