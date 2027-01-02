<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\ReactionBackfillTask;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\EmailReaction;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use App\Twig\ReactionExtension;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reactions stored before plMail knew them (#1151): a mail with the reaction's
 * part as an "attachment" chip, and a conversation that says it has one.
 *
 * The case is the one found on a real install — Gmail's own three-part
 * reaction, stored by the parser of the time, its part on disk — and the
 * second half is what the install showed after the task had run: the reaction
 * hidden as a message but no chip, because the chips were remembered from a
 * drawing made before it.
 */
final class ReactionBackfillTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;
    private ReactionBackfillTask $task;
    private AttachmentStorageHelper $storage;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->task       = $container->get(ReactionBackfillTask::class);
        $this->storage    = $container->get(AttachmentStorageHelper::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAStoredReactionBecomesAChipOnItsMessage(): void
    {
        [$target, $reaction, $path] = $this->seedConversation('{' . "\r\n" . '  "emoji": "❤️",' . "\r\n" . '  "version": 1' . "\r\n" . '}' . "\r\n");

        self::assertSame(1, $this->task->countCandidates(null));
        self::assertSame(Command::SUCCESS, $this->runTask());

        $row = $this->connection->fetchAssociative('SELECT reaction, has_attachments FROM message WHERE id = ?', [$reaction]);
        self::assertSame('❤️', $row['reaction']);
        self::assertFalse((bool) $row['has_attachments']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM message_part WHERE message_id = ?', [$reaction]));
        self::assertFileDoesNotExist($this->storage->getAbsolutePath($path));
        self::assertSame(
            0,
            (int) $this->connection->fetchOne('SELECT attachment_count FROM message_thread WHERE id = (SELECT thread_id FROM message WHERE id = ?)', [$reaction]),
            'the list row must stop saying "Has attachment"',
        );

        self::assertSame(0, $this->task->countCandidates(null), 'a second run finds nothing');

        $this->em->clear();
        $chips = $this->extension()->reactionsOf($this->em->find(Message::class, $target));
        self::assertSame('❤️', $chips[0]->emoji ?? null);
    }

    /**
     * The chips are remembered within a request, and the server keeps the
     * extension between requests: a reset between them is what lets the next
     * request see a reaction the previous one did not.
     */
    public function testTheChipsAreReadAgainAfterAReset(): void
    {
        [$target] = $this->seedConversation(EmailReaction::json('👍'));

        $extension = $this->extension();
        self::assertSame([], $extension->reactionsOf($this->em->find(Message::class, $target)));

        $this->runTask();
        $this->em->clear();

        $extension->reset();
        $chips = $extension->reactionsOf($this->em->find(Message::class, $target));

        self::assertSame('👍', $chips[0]->emoji ?? null);
    }

    /**
     * What the first version left behind: the reaction marked and its part
     * gone, but the conversation still counting the part. Counted as work, so
     * Admin → Backfills does not say there is nothing to do.
     */
    public function testAConversationLeftSayingItHasAnAttachmentIsRecounted(): void
    {
        [, $reaction] = $this->seedConversation(EmailReaction::json('👍'));
        $this->runTask();

        // The database recomputes a count written over its messages (#1309),
        // so the stale value the first version left is written with that
        // trigger off, as it stood in a database of that time. Rolled back
        // with the test.
        $this->connection->executeStatement('ALTER TABLE message_thread DISABLE TRIGGER message_thread_derived_written');
        $this->connection->executeStatement('UPDATE message_thread SET attachment_count = 1 WHERE id = (SELECT thread_id FROM message WHERE id = ?)', [$reaction]);
        $this->connection->executeStatement('ALTER TABLE message_thread ENABLE TRIGGER message_thread_derived_written');
        $this->em->clear();

        self::assertSame(1, $this->task->countCandidates(null));
        self::assertSame(Command::SUCCESS, $this->runTask());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT attachment_count FROM message_thread WHERE id = (SELECT thread_id FROM message WHERE id = ?)', [$reaction]));
        self::assertSame(0, $this->task->countCandidates(null));
    }

    /** A part that is not a reaction stays the file it was. */
    public function testAnInvalidPartIsLeftAlone(): void
    {
        [, $reaction] = $this->seedConversation('{"emoji":"yes","version":1}');

        $this->runTask();

        self::assertNull($this->connection->fetchOne('SELECT reaction FROM message WHERE id = ?', [$reaction]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM message_part WHERE message_id = ?', [$reaction]));
    }

    /** @return array{int, int, string} target id, reaction id, stored path */
    private function seedConversation(string $json): array
    {
        $thread = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = 'Plans';
        $thread->normalizedSubject = 'plans';
        $thread->lastMessageAt     = new DateTimeImmutable();
        $thread->threadingMethod   = ThreadingMethod::References;
        $thread->attachmentCount   = 1;
        $this->em->persist($thread);

        $target = new Message();
        $target->account        = $this->account;
        $target->subject        = 'Plans';
        $target->messageId      = 'target-' . uniqid() . '@example.test';
        $target->fromAddress    = 'me@example.test';
        $target->receivedAt     = new DateTimeImmutable('-1 hour');
        $target->hasAttachments = false;
        $thread->addMessage($target);
        $this->em->persist($target);

        $reaction = new Message();
        $reaction->account        = $this->account;
        $reaction->subject        = 'Re: Plans';
        $reaction->messageId      = 'reaction-' . uniqid() . '@mail.gmail.com';
        $reaction->inReplyTo      = [$target->messageId];
        $reaction->fromAddress    = 'elena@example.test';
        $reaction->fromName       = 'Elena';
        $reaction->bodyText       = 'Elena reacted via Gmail';
        $reaction->receivedAt     = new DateTimeImmutable();
        $reaction->hasAttachments = true;
        $thread->addMessage($reaction);
        $this->em->persist($reaction);
        $this->em->flush();

        $path = $this->storage->store((int) $this->account->id, 0, (int) $reaction->id, 'attachment', $json);

        $part = new MessagePart();
        $part->message     = $reaction;
        $part->contentType = EmailReaction::MIME_TYPE;
        $part->filename    = 'attachment';
        $part->disposition = 'attachment';
        $part->isInline    = false;
        $part->size        = strlen($json);
        $part->storagePath = $path;
        $reaction->messageParts->add($part);
        $this->em->persist($part);
        $this->em->flush();

        return [(int) $target->id, (int) $reaction->id, $path];
    }

    private function extension(): ReactionExtension
    {
        return self::getContainer()->get(ReactionExtension::class);
    }

    private function runTask(): int
    {
        return $this->task->run(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
    }
}
