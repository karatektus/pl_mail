<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Doctrine\LabelLinks;

use App\Domain\Enum\Mail\LabelRole;
use App\Infrastructure\Doctrine\LabelLinks\LabelLinksMiddleware;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A label that another process gave a message or a conversation, after this
 * one loaded it, can be added here as well without failing the flush (#1097).
 *
 * On prod a Gmail re-read added a label that another writer had just stored.
 * Doctrine inserted the row a second time, and message_label's primary key
 * failed the whole batch. Here the other process is a plain insert on the same
 * connection, made after the entity's collection is loaded. That leaves the
 * same stale list behind without needing a second worker.
 *
 * Against the real database and the real container, because what is under
 * test is the statement Doctrine generates meeting a real primary key. Both
 * tests fail with a unique violation when the middleware is removed.
 */
final class LabelLinksMiddlewareTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        // Never committed, so the suite leaves nothing behind.
        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAMessageLabelStoredBehindTheEntityManagersBackCanBeAddedAgain(): void
    {
        $work    = $this->seedLabel('Work');
        $message = $this->thread('Raced')->messages->first();
        self::assertNotFalse($message);
        self::assertFalse($message->hasLabel($work), 'the list this process holds does not have it yet');

        $this->connection->insert('message_label', ['message_id' => $message->id, 'label_id' => $work->id]);

        $message->addLabel($work);
        $this->em->flush();

        self::assertTrue($this->em->isOpen());
        self::assertSame(1, $this->rows('message_label', 'message_id', (int) $message->id, (int) $work->id));
    }

    public function testAThreadLabelStoredBehindTheEntityManagersBackCanBeAddedAgain(): void
    {
        $work   = $this->seedLabel('Work');
        $thread = $this->thread('Raced');
        self::assertFalse($thread->hasLabel($work), 'the list this process holds does not have it yet');

        $this->connection->insert('thread_label', ['message_thread_id' => $thread->id, 'label_id' => $work->id]);

        $thread->addLabel($work);
        $this->em->flush();

        self::assertTrue($this->em->isOpen());
        self::assertSame(1, $this->rows('thread_label', 'message_thread_id', (int) $thread->id, (int) $work->id));
    }

    /**
     * An exact match and nothing else. A duplicate in any other table is
     * still an error somebody should see.
     */
    public function testOtherStatementsAreLeftAlone(): void
    {
        foreach ([
            'INSERT INTO booking_page_calendar (booking_page_id, calendar_id) VALUES (?, ?)',
            'INSERT INTO message_label (message_id, label_id) VALUES (?, ?) ON CONFLICT DO NOTHING',
            'DELETE FROM message_label WHERE message_id = ? AND label_id = ?',
            'insert into message_label (message_id, label_id) values (?, ?)',
        ] as $sql) {
            self::assertSame($sql, LabelLinksMiddleware::rewrite($sql));
        }
    }

    private function rows(string $table, string $ownerColumn, int $ownerId, int $labelId): int
    {
        return (int) $this->connection->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s = ? AND label_id = ?', $table, $ownerColumn),
            [$ownerId, $labelId],
        );
    }
}
