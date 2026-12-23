<?php

declare(strict_types=1);

namespace App\Tests\Service\Label;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Label\Label;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Service\Label\ThreadLabelSynchronizer;
use App\Service\Mail\MessageEraser;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A conversation sits in the list where its newest remaining mail puts it.
 *
 * Its sort key only ever moved forward, so deleting the newest reply left the
 * conversation above mail newer than anything still in it (#1141).
 */
final class ThreadLastActivityTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;
    private ThreadLabelSynchronizer $synchronizer;
    private Label $trash;

    protected function setUp(): void
    {
        self::bootKernel();

        $container          = self::getContainer();
        $this->em           = $container->get(EntityManagerInterface::class);
        $this->connection   = $container->get(Connection::class);
        $this->synchronizer = $container->get(ThreadLabelSynchronizer::class);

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

    public function testDeletingTheNewestReplyMovesTheConversationBack(): void
    {
        [$thread, $reply] = $this->conversation();

        $reply->addLabel($this->trash);
        $this->synchronizer->sync($thread);

        self::assertSame('2026-01-01', $thread->lastMessageAt?->format('Y-m-d'));
    }

    public function testRestoringTheReplyPutsItWhereItWas(): void
    {
        [$thread, $reply] = $this->conversation();

        $reply->addLabel($this->trash);
        $this->synchronizer->sync($thread);
        $reply->removeLabel($this->trash);
        $this->synchronizer->sync($thread);

        self::assertSame('2026-01-05', $thread->lastMessageAt?->format('Y-m-d'));
    }

    public function testAConversationDeletedAsAWholeKeepsItsPlace(): void
    {
        [$thread] = $this->conversation();

        foreach ($thread->messages as $message) {
            $message->addLabel($this->trash);
        }

        $this->synchronizer->sync($thread);

        self::assertSame('2026-01-05', $thread->lastMessageAt?->format('Y-m-d'));
    }

    public function testAnUnsentDraftDoesNotHoldTheConversationUp(): void
    {
        [$thread, $reply] = $this->conversation();
        $draft            = $this->add($thread, '2026-01-09');
        $draft->sentAt    = null;
        $draft->flags     = [MessageFlag::DRAFT->value];

        $reply->addLabel($this->trash);
        $this->synchronizer->sync($thread);

        self::assertSame('2026-01-01', $thread->lastMessageAt?->format('Y-m-d'));
    }

    public function testErasingTheNewestReplyMovesTheConversationBack(): void
    {
        [$thread, $reply] = $this->conversation();
        $this->em->flush();

        self::getContainer()->get(MessageEraser::class)->erase($reply);
        $this->em->flush();

        self::assertSame('2026-01-01', $thread->lastMessageAt?->format('Y-m-d'));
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
