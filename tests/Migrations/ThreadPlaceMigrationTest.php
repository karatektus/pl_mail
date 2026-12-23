<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Label\Label;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261226090000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * That the upgrade puts back a conversation a deleted reply left too high
 * (#1141), and moves no other.
 */
final class ThreadPlaceMigrationTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;
    private Label $trash;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
        $this->trash   = $this->seedLabel('Trash', LabelRole::Trash);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAConversationWhoseNewestReplyIsInTheBinIsPutBack(): void
    {
        [$thread, $reply] = $this->conversation();
        $this->bin($thread, $reply);

        self::assertSame('2026-01-01', $this->placeAfterMigrating($thread));
    }

    public function testADraftDoesNotCountAsTheNewestMail(): void
    {
        [$thread, $reply] = $this->conversation();
        $draft            = $this->add($thread, '2026-01-03');
        $draft->sentAt    = null;
        $draft->flags     = [MessageFlag::DRAFT->value];
        $this->bin($thread, $reply);

        self::assertSame('2026-01-01', $this->placeAfterMigrating($thread));
    }

    public function testAConversationThatIsWhollyInTheBinStays(): void
    {
        [$thread, $reply] = $this->conversation();
        $this->bin($thread, $thread->messages->first(), $reply);

        self::assertSame('2026-01-05', $this->placeAfterMigrating($thread));
    }

    public function testAConversationWithNothingDeletedStays(): void
    {
        [$thread] = $this->conversation();

        self::assertSame('2026-01-05', $this->placeAfterMigrating($thread));
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function bin(MessageThread $thread, Message ...$messages): void
    {
        foreach ($messages as $message) {
            $message->addLabel($this->trash);
        }

        $thread->addLabel($this->trash);
        $this->em->flush();
    }

    /** Applies the migration's own update, prepared as Doctrine Migrations runs it. */
    private function placeAfterMigrating(MessageThread $thread): string
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261226090000.php';

        $migration = new Version20261226090000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            // The test database already has the index.
            if (true === str_contains($query->getStatement(), 'UPDATE message_thread')) {
                $this->connection->prepare($query->getStatement())->executeStatement();
            }
        }

        return substr((string) $this->connection->fetchOne(
            'SELECT last_message_at FROM message_thread WHERE id = :id',
            ['id' => $thread->id],
        ), 0, 10);
    }

    // ── fixture ───────────────────────────────────────────────────────────

    /** @return array{0: MessageThread, 1: Message} a mail of 1 January and a reply of the 5th */
    private function conversation(): array
    {
        $thread = $this->thread('Angebot', lastMessageAt: '2026-01-01');
        $thread->messages->first()->addLabel($this->inbox);

        $reply                 = $this->add($thread, '2026-01-05');
        $thread->lastMessageAt = new DateTimeImmutable('2026-01-05');
        $this->em->flush();

        return [$thread, $reply];
    }

    private function add(MessageThread $thread, string $at): Message
    {
        $message                 = new Message();
        $message->account        = $this->account;
        $message->subject        = 'Re: Angebot';
        $message->fromAddress    = 'sender@example.test';
        $message->receivedAt     = new DateTimeImmutable($at);
        $message->sentAt         = $message->receivedAt;
        $message->flags          = [];
        $message->hasAttachments = false;
        $message->addLabel($this->inbox);

        $thread->addMessage($message);
        $this->em->persist($message);

        return $message;
    }
}
