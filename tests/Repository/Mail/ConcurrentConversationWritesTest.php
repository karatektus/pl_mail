<?php

declare(strict_types=1);

namespace App\Tests\Repository\Mail;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\MailCount\MailCountRepository;
use App\Service\Label\LabelResolver;
use App\Service\Label\ThreadLabelSynchronizer;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PgSql\Connection as PgConnection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Two transactions changing one conversation at the same time end with what
 * the conversation holds, not with whichever of them wrote last (#1309).
 *
 * Each case is a real interleaving: writer A opens a transaction and changes
 * the conversation, writer B sends its change on a second connection without
 * waiting for the answer, A commits, and B finishes. Before the fix B did not
 * wait for A in any of them — its writes touched other rows than A's — and
 * each ended wrong: a duplicate key on thread_count_state or a count off from
 * a recount, a conversation binned with a live reply in it, an unread count
 * from a stale read, a label missing from a conversation whose email wears
 * it. So every case asserts both halves: B waits for A, and the result is the
 * one the emails say.
 *
 * B runs on ext-pgsql's asynchronous queries, the one way to have a second
 * writer blocked while this process goes on to commit the first. The data is
 * committed, unlike the rest of the suite's, since the second connection has
 * to see it; tearDown deletes the account and the user it belongs to.
 */
final class ConcurrentConversationWritesTest extends KernelTestCase
{
    /**
     * How long B may take to reach the lock it waits on. A ceiling, not a
     * sleep: the check returns as soon as PostgreSQL reports B waiting, so a
     * slow machine only makes it take longer, never fail.
     */
    private const float WAIT_SECONDS = 10.0;

    private EntityManagerInterface $em;
    private Connection $connection;
    private Connection $writerA;
    private ?PgConnection $writerB = null;

    private User $user;
    private Account $account;
    private Label $inbox;
    private Label $trash;
    private Label $receipts;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->user            = new User();
        $this->user->email     = 'concurrent-' . uniqid('', true) . '@example.test';
        $this->user->nameFirst = 'Two';
        $this->user->nameLast  = 'Writers';
        $this->user->roles     = ['ROLE_USER'];
        $this->user->password  = 'x';
        $this->em->persist($this->user);

        $this->account              = new Account();
        $this->account->usr         = $this->user;
        $this->account->email       = 'me@example.test';
        $this->account->username    = uniqid('concurrent-', true);
        $this->account->imapHost    = 'imap.example.test';
        $this->account->authType    = AuthType::Password->value;
        $this->account->mailEnabled = true;
        $this->em->persist($this->account);
        $this->em->flush();

        $labels         = $container->get(LabelResolver::class);
        $this->inbox    = $labels->systemLabel(LabelRole::Inbox, $this->account);
        $this->trash    = $labels->systemLabel(LabelRole::Trash, $this->account);
        $this->receipts = new Label();
        $this->receipts->usr  = $this->user;
        $this->receipts->name = 'Receipts';
        $this->em->persist($this->receipts);
        $this->em->flush();

        $this->writerA = DriverManager::getConnection($this->connection->getParams());
        $this->writerB = $this->connectWriterB();
    }

    protected function tearDown(): void
    {
        if (null !== $this->writerB) {
            pg_close($this->writerB);
        }

        if (true === $this->writerA->isTransactionActive()) {
            $this->writerA->rollBack();
        }

        $this->writerA->close();

        $this->connection->executeStatement('DELETE FROM account WHERE id = ?', [$this->account->id]);
        $this->connection->executeStatement('DELETE FROM "user" WHERE id = ?', [$this->user->id]);

        parent::tearDown();
    }

    /**
     * #1309's own case: a label going on while the conversation's star (a
     * count) changes. Before, B either failed on thread_count_state's key or
     * subtracted a state A had already replaced. The label goes on the email
     * and the conversation, as the app writes it; on the conversation alone
     * it would be taken off again, since a conversation's labels are its
     * emails'.
     */
    public function testALabelAndAStarAtOnceLeaveTheCountsARecountGives(): void
    {
        $thread = $this->thread([[$this->inbox]]);
        $this->writerA->beginTransaction();
        $this->labelAsWriterA($thread);

        $this->sendB(sprintf('UPDATE message_thread SET starred_at = now() WHERE id = %d', $thread->id));
        $this->assertBWaits();

        $this->writerA->commit();
        $this->finishB();

        $this->assertCountersMatchARecount();
    }

    /** The same at the level of emails: a label against a read state. */
    public function testAnEmailsLabelAndItsReadStateAtOnceLeaveTheCountsARecountGives(): void
    {
        $thread  = $this->thread([[$this->inbox]]);
        $message = $this->messagesOf($thread)[0];

        $this->writerA->beginTransaction();
        $this->writerA->executeStatement('INSERT INTO message_label (message_id, label_id) VALUES (?, ?)', [$message->id, $this->receipts->id]);

        $this->sendB(sprintf('UPDATE message SET seen_at = now() WHERE id = %d', $message->id));
        $this->assertBWaits();

        $this->writerA->commit();
        $this->finishB();

        $this->assertCountersMatchARecount();
    }

    /**
     * A reply arriving while the conversation's last email goes to the bin.
     * B's trigger used to look only at conversations already binned, and A
     * could not see the reply: the conversation stayed in the bin with new
     * mail in it, out of the Inbox.
     */
    public function testAReplyArrivingWhileTheConversationIsBinnedTakesItOutOfTheBin(): void
    {
        $thread  = $this->thread([[$this->inbox]]);
        $message = $this->messagesOf($thread)[0];

        $this->writerA->beginTransaction();
        $this->writerA->executeStatement('DELETE FROM message_label WHERE message_id = ? AND label_id = ?', [$message->id, $this->inbox->id]);
        $this->writerA->executeStatement('INSERT INTO message_label (message_id, label_id) VALUES (?, ?)', [$message->id, $this->trash->id]);
        // And the conversation's, as ThreadLabelSynchronizer writes them.
        $this->writerA->executeStatement('DELETE FROM thread_label WHERE message_thread_id = ? AND label_id = ?', [$thread->id, $this->inbox->id]);
        $this->writerA->executeStatement('INSERT INTO thread_label (message_thread_id, label_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$thread->id, $this->trash->id]);
        self::assertTrue((bool) $this->writerA->fetchOne('SELECT binned FROM message_thread WHERE id = ?', [$thread->id]), 'binned, as A sees it');

        $this->sendB($this->replyInto($thread, $message, $this->inbox));
        $this->assertBWaits();

        $this->writerA->commit();
        $this->finishB();

        self::assertFalse((bool) $this->column($thread, 'binned'), 'a live reply keeps the conversation out of the bin');
        self::assertSame(1, (int) $this->column($thread, 'unread_count'));
        self::assertTrue($this->threadWears($thread, $this->inbox), 'the reply brings the Inbox back');
        $this->assertCountersMatchARecount();
    }

    /**
     * A conversation marked read while a reply arrives. Each side wrote the
     * unread count it worked out from what it had loaded — A none, B one more
     * than before — and the later commit won.
     */
    public function testMarkingReadWhileAReplyArrivesLeavesTheReplyUnread(): void
    {
        $thread  = $this->thread([[$this->inbox]]);
        $message = $this->messagesOf($thread)[0];

        $this->writerA->beginTransaction();
        $this->writerA->executeStatement('UPDATE message SET seen_at = now() WHERE id = ?', [$message->id]);
        $this->writerA->executeStatement('UPDATE message_thread SET unread_count = 0 WHERE id = ?', [$thread->id]);

        $this->sendB($this->replyInto($thread, $message, $this->inbox) . sprintf('; UPDATE message_thread SET unread_count = 2, message_count = 2 WHERE id = %d', $thread->id));
        $this->assertBWaits();

        $this->writerA->commit();
        $this->finishB();

        self::assertSame(1, (int) $this->column($thread, 'unread_count'), 'the reply is unread, the first email read');
        self::assertSame(2, (int) $this->column($thread, 'message_count'));
        $this->assertCountersMatchARecount();
    }

    /**
     * A label leaving one email while it goes on another. A, from the emails
     * it had loaded, took it off the conversation too; B saw the conversation
     * wearing it already and wrote nothing there.
     */
    public function testALabelLeavingOneEmailWhileItReachesAnotherStaysOnTheConversation(): void
    {
        $thread           = $this->thread([[$this->inbox, $this->receipts], [$this->inbox]]);
        [$first, $second] = $this->messagesOf($thread);

        $this->writerA->beginTransaction();
        $this->writerA->executeStatement('DELETE FROM message_label WHERE message_id = ? AND label_id = ?', [$first->id, $this->receipts->id]);
        $this->writerA->executeStatement('DELETE FROM thread_label WHERE message_thread_id = ? AND label_id = ?', [$thread->id, $this->receipts->id]);

        $this->sendB(sprintf('INSERT INTO message_label (message_id, label_id) VALUES (%d, %d)', $second->id, $this->receipts->id));
        $this->assertBWaits();

        $this->writerA->commit();
        $this->finishB();

        self::assertTrue($this->threadWears($thread, $this->receipts), 'the second email wears Receipts');
        $this->assertCountersMatchARecount();
    }

    /**
     * An email arriving while its conversation changes tab. The tab change
     * recounted only the emails it could see, and the new email read the old
     * tab: the Inbox tabs' email counts were off by one each way.
     */
    public function testAnEmailArrivingWhileItsConversationChangesTabIsCountedInTheNewTab(): void
    {
        $thread  = $this->thread([[$this->inbox]]);
        $message = $this->messagesOf($thread)[0];

        $this->writerA->beginTransaction();
        $this->writerA->executeStatement('UPDATE message_thread SET category = ? WHERE id = ?', [MessageCategory::Promotions->value, $thread->id]);

        $this->sendB($this->replyInto($thread, $message, $this->inbox));
        $this->assertBWaits();

        $this->writerA->commit();
        $this->finishB();

        $this->assertCountersMatchARecount();
    }

    /** What the lock is for and no more: another conversation's writer does not wait. */
    public function testAWriterOfAnotherConversationDoesNotWait(): void
    {
        $thread = $this->thread([[$this->inbox]]);
        $other  = $this->thread([[$this->inbox]]);

        $this->writerA->beginTransaction();
        $this->labelAsWriterA($thread);

        // A lock timeout rather than a pause: if B waited for A at all it
        // would fail, and finishB() fails on any error B reports.
        $this->sendB(sprintf("SET LOCAL lock_timeout = '2s'; UPDATE message_thread SET starred_at = now() WHERE id = %d", $other->id));
        $this->finishB();

        $this->writerA->commit();
        $this->assertCountersMatchARecount();
    }

    /** Receipts on the conversation's first email and on the conversation, in A's open transaction. */
    private function labelAsWriterA(MessageThread $thread): void
    {
        $this->writerA->executeStatement('INSERT INTO message_label (message_id, label_id) VALUES (?, ?)', [$this->messagesOf($thread)[0]->id, $this->receipts->id]);
        $this->writerA->executeStatement('INSERT INTO thread_label (message_thread_id, label_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$thread->id, $this->receipts->id]);
    }

    // ── writer B ─────────────────────────────────────────────────────────────

    private function connectWriterB(): PgConnection
    {
        $params = $this->connection->getParams();
        $dsn    = sprintf(
            "host='%s' port='%s' dbname='%s' user='%s' password='%s'",
            $params['host'] ?? 'localhost',
            $params['port'] ?? 5432,
            $params['dbname'] ?? '',
            $params['user'] ?? '',
            $params['password'] ?? '',
        );

        $connection = pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW);
        self::assertInstanceOf(PgConnection::class, $connection, 'a second session for writer B');

        return $connection;
    }

    private function requireB(): PgConnection
    {
        self::assertNotNull($this->writerB);

        return $this->writerB;
    }

    /** B's change, in a transaction of its own, sent without waiting for it. */
    private function sendB(string $sql): void
    {
        self::assertTrue(pg_send_query($this->requireB(), sprintf('BEGIN; %s; COMMIT', $sql)));
    }

    /**
     * B blocked on a lock, as PostgreSQL itself reports it. Still busy after a
     * pause was the first version of this check, and it could not tell a
     * writer that waits from one that is merely slow.
     */
    private function assertBWaits(): void
    {
        $pid      = pg_get_pid($this->requireB());
        $deadline = microtime(true) + self::WAIT_SECONDS;

        do {
            $waiting = 'Lock' === $this->connection->fetchOne('SELECT wait_event_type FROM pg_stat_activity WHERE pid = ?', [$pid]);

            if (true === $waiting) {
                break;
            }

            usleep(20_000);
        } while (microtime(true) < $deadline);

        self::assertTrue($waiting, 'writer B must wait for writer A, who has this conversation open');
    }

    /** Every result B's statements give, none of them an error. */
    private function finishB(): void
    {
        while (false !== ($result = pg_get_result($this->requireB()))) {
            $error = pg_result_error($result);
            self::assertSame('', false === $error ? '' : $error, 'writer B succeeds once writer A has committed');
        }
    }

    /**
     * An unread reply into the thread, made from one of its emails: every
     * column copied but the ones that must differ, so the INSERT is a row the
     * app could have written whatever columns the table grows.
     */
    private function replyInto(MessageThread $thread, Message $source, Label $label): string
    {
        $columns = $this->connection->fetchFirstColumn(
            "SELECT column_name FROM information_schema.columns
              WHERE table_schema = current_schema() AND table_name = 'message'
                AND column_name <> 'id' AND is_generated = 'NEVER'
              ORDER BY ordinal_position",
        );

        $override = [
            'message_id'  => "md5(random()::text) || '@example.test'",
            'seen_at'     => 'NULL',
            'received_at' => 'now()',
            'gmail_id'    => 'NULL',
            'graph_id'    => 'NULL',
            'jmap_id'     => 'NULL',
            'thread_id'   => (string) $thread->id,
        ];

        $select = array_map(
            static fn (string $column): string => $override[$column] ?? sprintf('"%s"', $column),
            $columns,
        );

        return sprintf(
            'WITH reply AS (INSERT INTO message (%s) SELECT %s FROM message WHERE id = %d RETURNING id)'
            . ' INSERT INTO message_label (message_id, label_id) SELECT id, %d FROM reply',
            implode(', ', array_map(static fn (string $column): string => sprintf('"%s"', $column), $columns)),
            implode(', ', $select),
            $source->id,
            $label->id,
        );
    }

    // ── fixture and reading back ─────────────────────────────────────────────

    /**
     * A conversation of unread emails, one per entry, each wearing those labels.
     *
     * @param list<list<Label>> $emails
     */
    private function thread(array $emails): MessageThread
    {
        $thread                    = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = 'Rechnung';
        $thread->normalizedSubject = 'rechnung';
        $thread->threadingMethod   = ThreadingMethod::References;
        $thread->category          = MessageCategory::Primary;
        $thread->lastMessageAt     = new DateTimeImmutable();
        $this->em->persist($thread);

        foreach ($emails as $labels) {
            $message                 = new Message();
            $message->account        = $this->account;
            $message->thread         = $thread;
            $message->subject        = 'Rechnung';
            $message->messageId      = uniqid('', true) . '@example.test';
            $message->receivedAt     = new DateTimeImmutable();
            $message->hasAttachments = false;
            $message->flags          = [];

            foreach ($labels as $label) {
                $message->addLabel($label);
            }

            $this->em->persist($message);
        }

        $this->em->flush();
        self::getContainer()->get(ThreadLabelSynchronizer::class)->sync($thread);
        $this->em->flush();

        return $thread;
    }

    /** @return list<Message> */
    private function messagesOf(MessageThread $thread): array
    {
        return $this->em->getRepository(Message::class)->findBy(['thread' => $thread], ['id' => 'ASC']);
    }

    private function column(MessageThread $thread, string $column): mixed
    {
        return $this->connection->fetchOne(sprintf('SELECT %s FROM message_thread WHERE id = ?', $column), [$thread->id]);
    }

    private function threadWears(MessageThread $thread, Label $label): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM thread_label WHERE message_thread_id = ? AND label_id = ?',
            [$thread->id, $label->id],
        );
    }

    /**
     * The account's counters as readers see them, then as counting the
     * account again from nothing makes them. The recount commits, which is
     * fine: the account is this test's and goes in tearDown.
     */
    private function assertCountersMatchARecount(): void
    {
        $sql = 'SELECT bucket, label_id, role, category, user_category_id, threads, unread_threads, live_threads, live_unread_threads,'
            . ' emails, unread_emails, live_emails, live_unread_emails FROM mail_count_now'
            . ' WHERE account_id = :account'
            . ' AND (threads, unread_threads, live_threads, live_unread_threads, emails, unread_emails, live_emails, live_unread_emails)'
            . ' <> (0, 0, 0, 0, 0, 0, 0, 0)'
            . ' ORDER BY bucket, label_id NULLS FIRST, role NULLS FIRST, category NULLS FIRST, user_category_id NULLS FIRST';
        $before = $this->connection->fetchAllAssociative($sql, ['account' => $this->account->id]);

        self::getContainer()->get(MailCountRepository::class)->recount((int) $this->account->id);

        self::assertSame($this->connection->fetchAllAssociative($sql, ['account' => $this->account->id]), $before, 'kept counters differ from a recount');
    }
}
