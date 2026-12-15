<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\DTO\Mail\IngestedMessage;
use App\Domain\DTO\Mail\PostIngestResult;
use App\Domain\DTO\Push\NotifyScope;
use App\Domain\Enum\Mail\ArrivalPlace;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Interface\PostIngestStepInterface;
use App\Jmap\State\StateManager;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Contact\ContactRepository;
use App\Service\Imap\MessageThreader;
use App\Service\Mail\InitialImportState;
use App\Service\Mail\ClassificationHold;
use App\Service\Mail\MailBodySanitizer;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Mail\NotifyScopes;
use App\Service\Mail\MessageCategorizer;
use App\Service\Mail\PostIngestPipeline;
use App\Service\Mail\RawMessageResolver;
use App\Service\Rule\MailRuleEngine;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The pipeline exists to own an order, so the order is what is pinned here.
 *
 * Not with a mock call log: every collaborator it takes is `final` and cannot
 * be doubled — the same reason ThreadSnoozeServiceTest gives. That turns out to
 * be the better test anyway. What the three sync paths actually depend on is
 * not "sanitize() was called fourth", it is the guarantee the step interface
 * advertises: by the time anything downstream looks, every id exists, every
 * message is threaded and categorised, and all of it is durable. So the
 * assertions are made from inside a real step, which is the one vantage point
 * where being wrong would cost something.
 *
 * The thread-id case is here because it is a bug that already happened once:
 * reading thread ids before the flush that creates them published every new
 * thread to JMAP clients as id 0.
 */
final class PostIngestPipelineTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private Account $account;
    private Mailbox $mailbox;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        // Never committed, so the suite leaves nothing behind and can be run
        // repeatedly against the same database.
        $this->connection->beginTransaction();

        $this->account = $this->seedAccount();
        $this->mailbox = $this->seedMailbox();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * The contract the step interface promises, asserted from inside a step:
     * ids exist, threading and categorisation have happened, and the row is
     * durable rather than merely pending in the unit of work.
     */
    public function testStepsSeeAFullyProcessedBatch(): void
    {
        $observed = null;

        $step = new class ($this->connection, $observed) implements PostIngestStepInterface {
            /** @param array<string,mixed>|null $observed */
            public function __construct(
                private readonly Connection $connection,
                public ?array &$observed,
            ) {
            }

            public function afterCommit(PostIngestResult $result): void
            {
                $message = $result->messages[0];
                $id      = $message->id;

                $this->observed = [
                    'count'    => count($result->messages),
                    'id'       => $id,
                    'thread'   => $message->thread?->id,
                    'category' => $message->category,
                    // Straight past the identity map, and deliberately on a
                    // column the PIPELINE writes rather than one the fixture
                    // already flushed: still NULL here would mean a step is
                    // seeing work that has not been committed.
                    'storedCategory' => $this->connection->fetchOne(
                        'SELECT category FROM message WHERE id = ?',
                        [$id],
                    ),
                ];
            }
        };

        $this->pipeline([$step])->run($this->account, [
            new IngestedMessage($this->seedMessage('one'), $this->account),
            new IngestedMessage($this->seedMessage('two'), $this->account),
        ]);

        self::assertNotNull($observed, 'the step must run');
        self::assertSame(2, $observed['count']);
        self::assertNotNull($observed['id'], 'ids exist by the time a step runs');
        self::assertNotNull($observed['thread'], 'threading has happened');
        self::assertNotNull($observed['category'], 'categorisation has happened');
        self::assertNotFalse($observed['storedCategory'], 'the message row is still there');
        self::assertNotNull($observed['storedCategory'], 'the batch is flushed before steps run');
    }

    /**
     * A step is follow-up work. Whatever it throws is its own problem, and must
     * cost neither the mail nor the steps behind it in the queue.
     */
    public function testAThrowingStepNeitherPropagatesNorBlocksLaterSteps(): void
    {
        $reached = false;

        $throwing = new class implements PostIngestStepInterface {
            public function afterCommit(PostIngestResult $result): void
            {
                throw new \RuntimeException('extractor exploded');
            }
        };

        $later = new class ($reached) implements PostIngestStepInterface {
            public function __construct(public bool &$reached)
            {
            }

            public function afterCommit(PostIngestResult $result): void
            {
                $this->reached = true;
            }
        };

        $message = $this->seedMessage('survives');

        $this->pipeline([$throwing, $later])->run($this->account, [
            new IngestedMessage($message, $this->account),
        ]);

        self::assertTrue($reached, 'a later step still runs');
        self::assertNotNull($message->thread, 'the sync itself still succeeded');
    }

    /**
     * The bug this ordering exists to prevent: thread ids read before the flush
     * that creates them went out to every JMAP client as id 0.
     */
    public function testTouchedThreadsAreNeverRecordedAsIdZero(): void
    {
        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedMessage('threaded'), $this->account),
        ]);

        $zeroes = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM jmap_change_log WHERE object_type = 'Thread' AND entity_id = '0'",
        );

        self::assertSame(0, $zeroes);
    }

    /**
     * IMAP updates the mailbox's last-seen UID and then calls the pipeline, so
     * an empty batch still has to flush. Skipping the work when there is
     * nothing to process would silently strand that write and re-fetch the
     * same UID range forever.
     */
    public function testAnEmptyBatchStillFlushesTheCallersWork(): void
    {
        $this->mailbox->lastSeenUid = 4242;

        $this->pipeline()->run($this->account, []);

        $this->em->clear();

        self::assertSame(
            4242,
            (int) $this->connection->fetchOne(
                'SELECT last_seen_uid FROM mailbox WHERE id = ?',
                [$this->mailbox->id],
            ),
        );
    }

    /** Nothing was ingested, so there is nothing to follow up on. */
    public function testStepsDoNotRunForAnEmptyBatch(): void
    {
        $ran = false;

        $step = new class ($ran) implements PostIngestStepInterface {
            public function __construct(public bool &$ran)
            {
            }

            public function afterCommit(PostIngestResult $result): void
            {
                $this->ran = true;
            }
        };

        $this->pipeline([$step])->run($this->account, []);

        self::assertFalse($ran);
    }

    /**
     * "New mail" means mail that ARRIVED in the Inbox, not any Email created: a
     * spam, filed or unplaced message is a create too, and must not reach the
     * arrivals buffer. The Inbox case is the presence companion for the three
     * absences, in the same test.
     */
    public function testOnlyAnInboxArrivalInALiveBatchIsRecordedAsAnArrival(): void
    {
        $state = self::getContainer()->get(StateManager::class);
        $state->drainArrivals();

        // Not importing any more, so the batch is live. The fixture mailbox
        // starts out syncing, which is an import in progress.
        $this->mailbox->isSyncEnabled = false;
        $this->em->flush();

        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedArrival(ArrivalPlace::Spam), $this->account),
        ]);
        self::assertSame([], $state->drainArrivals(), 'spam is not new mail');

        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedArrival(ArrivalPlace::Elsewhere), $this->account),
        ]);
        self::assertSame([], $state->drainArrivals(), 'mail filed elsewhere is not new mail');

        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedArrival(null), $this->account),
        ]);
        self::assertSame([], $state->drainArrivals(), 'a message with no arrival place is not new mail');

        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedArrival(ArrivalPlace::Inbox), $this->account),
        ]);
        self::assertSame([(int) $this->account->id => [NotifyScope::PRIMARY]], $state->drainArrivals(), 'an Inbox arrival is new mail');
    }

    /**
     * An import is tens of thousands of messages nobody is watching arrive.
     * The same Inbox message in a batch that is not live must not be announced
     * as new mail; once the mailbox is done importing it must be.
     */
    public function testAnInboxMessageDuringAnImportIsNotAnArrivalButAfterItIs(): void
    {
        $state = self::getContainer()->get(StateManager::class);
        $state->drainArrivals();

        $this->mailbox->isSyncEnabled = true;
        $this->em->flush();

        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedArrival(ArrivalPlace::Inbox), $this->account),
        ]);
        self::assertSame([], $state->drainArrivals(), 'an import is not new mail');

        $this->mailbox->isSyncEnabled = false;
        $this->em->flush();

        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedArrival(ArrivalPlace::Inbox), $this->account),
        ]);
        self::assertSame([(int) $this->account->id => [NotifyScope::PRIMARY]], $state->drainArrivals(), 'presence: once the import is done, it is');
    }

    /**
     * Which mail notifies is judged on the server (#369), so the pipeline has
     * to say which switches an arrival falls under: an Inbox arrival Gmail
     * filed under Promotions is Promotions mail, an ordinary one Primary.
     */
    public function testAnArrivalIsRecordedUnderItsTab(): void
    {
        $state = self::getContainer()->get(StateManager::class);
        $state->drainArrivals();

        $this->mailbox->isSyncEnabled = false;
        $this->em->flush();

        $promotion = $this->seedArrival(ArrivalPlace::Inbox);
        $promotion->gmailLabelIds = ['INBOX', 'CATEGORY_PROMOTIONS'];
        $this->em->flush();

        $this->pipeline()->run($this->account, [new IngestedMessage($promotion, $this->account)]);

        self::assertSame([(int) $this->account->id => ['category:promotions']], $state->drainArrivals(), 'it is filed under Promotions');

        $this->pipeline()->run($this->account, [
            new IngestedMessage($this->seedArrival(ArrivalPlace::Inbox), $this->account),
        ]);

        self::assertSame([(int) $this->account->id => [NotifyScope::PRIMARY]], $state->drainArrivals(), 'presence: an ordinary arrival is Primary');
    }

    /**
     * Mail that arrives outside the Inbox — a provider's own filter filed it
     * under Work — is news under its label, and only there: it has no tab. A
     * sent copy in the same conversation is news to nobody.
     */
    public function testMailFiledElsewhereArrivesUnderItsLabelAndASentCopyUnderNothing(): void
    {
        $state = self::getContainer()->get(StateManager::class);
        $state->drainArrivals();

        $this->mailbox->isSyncEnabled = false;
        $this->em->flush();

        $work = $this->seedLabel('Work');

        $filed = $this->seedArrival(ArrivalPlace::Elsewhere);
        $filed->addLabel($work);
        $this->em->flush();

        $this->pipeline()->run($this->account, [new IngestedMessage($filed, $this->account)]);

        self::assertSame([(int) $this->account->id => ['label:' . $work->id]], $state->drainArrivals(), 'Work mail, and no tab');

        $sent = $this->seedArrival(ArrivalPlace::Elsewhere);
        $sent->addLabel($work);
        $sent->addLabel($this->seedLabel('Sent', LabelRole::Sent));
        $this->em->flush();

        $this->pipeline()->run($this->account, [new IngestedMessage($sent, $this->account)]);

        self::assertSame([], $state->drainArrivals(), 'what you sent is never news to you');
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    /**
     * A persisted message whose arrival place is set the way ArrivalStamper
     * would set it at persist. The stamper itself needs provider headers this
     * fixture does not carry, so the place is written here.
     */
    private function seedArrival(?ArrivalPlace $arrivedIn): Message
    {
        $message = $this->seedMessage('arrival-' . uniqid('', true));
        $message->arrivedIn = $arrivedIn;
        $this->em->flush();

        return $message;
    }

    /**
     * Built by hand rather than pulled from the container so the test can pass
     * its own steps — the real service takes them from a tagged iterator.
     *
     * @param list<PostIngestStepInterface> $steps
     */
    private function pipeline(array $steps = []): PostIngestPipeline
    {
        $container = self::getContainer();

        return new PostIngestPipeline(
            $container->get(ContactRepository::class),
            $container->get(MailBodySanitizer::class),
            $container->get(RawMessageResolver::class),
            $container->get(MessageCategorizer::class),
            $container->get(InitialImportState::class),
            $container->get(ClassificationHold::class),
            $container->get(MessageThreader::class),
            $container->get(MailRuleEngine::class),
            $container->get(MailChangeRecorder::class),
            $container->get(NotifyScopes::class),
            $this->em,
            $container->get(LoggerInterface::class),
            $steps,
        );
    }

    private function seedLabel(string $name, ?LabelRole $role = null): Label
    {
        $label            = new Label();
        $label->usr       = $this->account->usr;
        $label->name      = $name;
        $label->role      = $role;
        $label->isVisible = true;

        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }

    /** Persisted and flushed, which is the pipeline's stated precondition. */
    private function seedMessage(string $slug): Message
    {
        $message = new Message();
        $message->account = $this->account;
        $message->addLocation($this->mailbox, null);
        $message->subject = 'Post-ingest fixture ' . $slug;
        $message->fromAddress = 'sender@example.test';
        $message->receivedAt = new \DateTimeImmutable('-1 hour');
        $message->hasAttachments = false;
        $message->bodyHtml = '<p>hello</p>';
        $message->messageId = sprintf('<post-ingest-%s-%s@example.test>', $slug, uniqid('', true));

        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function seedAccount(): Account
    {
        $user = new User();
        $user->email = 'post-ingest-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Post';
        $user->nameLast = 'Ingest';
        $user->roles = ['ROLE_USER'];
        $user->password = 'x';
        $this->em->persist($user);

        $account = new Account();
        $account->usr = $user;
        $account->email = 'Post Ingest Fixture';
        $account->username = 'post-ingest-fixture@example.test';
        $account->imapHost = 'localhost';
        $account->imapPort = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost = 'localhost';
        $account->smtpPort = 587;
        $account->smtpEncryption = 'starttls';
        $account->password = 'x';
        $account->authType = 'password';
        $account->mailEnabled = true;
        $this->em->persist($account);

        $this->em->flush();

        return $account;
    }

    private function seedMailbox(): Mailbox
    {
        $mailbox = new Mailbox();
        $mailbox->account = $this->account;
        $mailbox->name = 'INBOX';
        $mailbox->fullPath = 'INBOX';
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;

        $this->em->persist($mailbox);
        $this->em->flush();

        return $mailbox;
    }
}
