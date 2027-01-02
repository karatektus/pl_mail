<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Messaging\Handler;

use App\Domain\Enum\Job\JobKind;
use App\Domain\Enum\Job\JobState;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Job\BackgroundJob;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\RunBulkStatusHandler;
use App\Infrastructure\Messaging\Message\RunBulkStatusMessage;
use App\Repository\Mail\MailCount\MailCountRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Service\Label\LabelResolver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bulk handler over MORE THAN ONE CHUNK, which is the only size at which
 * the interesting thing happens.
 *
 * BulkStatusOffloadTest next door pins the controller's contract — a job is
 * created and the request returns — against a fixture of a few threads. That
 * is one chunk, and one chunk is exactly the size at which this handler's
 * central hazard is invisible: it clears the EntityManager at the foot of every
 * chunk, so anything it was still holding from before the clear is detached,
 * and flushing a detached thread makes Doctrine announce
 *
 *     Multiple non-persisted new entities were found through the given
 *     association graph … App\Entity\Mail\Message#thread
 *
 * which is what a real mailbox produced on the first run over five thousand.
 * The suite was green throughout, because nothing in it ever asked for a second
 * chunk.
 *
 * So the fixture here is deliberately oversized: enough threads to force three
 * passes, seeded as cheaply as possible.
 */
final class RunBulkStatusHandlerTest extends KernelTestCase
{
    /**
     * Two and a half chunks' worth — see RunBulkStatusHandler::CHUNK.
     *
     * Two would prove the clear is survivable once. Three also proves the
     * progress counter keeps counting across several, which is the other thing
     * that only shows up past the first.
     */
    private const int THREADS = 250;

    private EntityManagerInterface $em;
    private Connection $connection;
    private LabelResolver $labelResolver;

    private User $user;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        $this->em            = $container->get(EntityManagerInterface::class);
        $this->connection    = $container->get(Connection::class);
        $this->labelResolver = $container->get(LabelResolver::class);

        $this->connection->beginTransaction();

        $this->seedAccount();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Every thread in the view is marked read, and the job says so.
     *
     * The assertion that matters is simply that this completes: before the fix
     * it threw on the second chunk, the job stayed Running for ever, and the
     * user watched an indicator that would never move again.
     */
    public function testAViewLargerThanOneChunkIsAppliedInFull(): void
    {
        $messageIds = $this->seedThreads();

        $job = $this->job();

        $this->handler()(new RunBulkStatusMessage((int) $job->id));

        // Re-read everything: the handler cleared the EntityManager repeatedly,
        // so every object this test held before the call is stale.
        $this->em->clear();

        $fresh = $this->em->find(BackgroundJob::class, $job->id);

        self::assertNotNull($fresh);
        self::assertSame(JobState::Done, $fresh->state, (string) $fresh->failureReason);
        self::assertSame(self::THREADS, $fresh->total);
        self::assertSame(self::THREADS, $fresh->processed, 'the counter must keep counting across chunks');

        $stillUnread = 0;

        foreach ($messageIds as $id) {
            if (null === $this->em->find(Message::class, $id)?->seenAt) {
                ++$stillUnread;
            }
        }

        self::assertSame(0, $stillUnread, 'every message in the view should have been marked read');
    }

    /**
     * "Move to" over a whole view, across the chunk boundary.
     *
     * The target label and the plan are both entities the chunk loop's clear
     * detaches, which is the same shape as the bug the test above exists for:
     * a move that worked for the first hundred conversations and threw on the
     * hundred-and-first. So this asserts the LAST message as well as the job.
     */
    public function testAWholeViewIsMovedOutOfTheInbox(): void
    {
        $messageIds = $this->seedThreads();
        $target     = $this->labelResolver->customChain(['Receipts'], $this->account);

        self::assertNotNull($target);

        $job       = new BackgroundJob($this->user, JobKind::MoveTo);
        $job->view = ['scope' => 'inbox', 'value' => 'primary', 'unreadOnly' => false, 'labelId' => (int) $target->id];

        $this->em->persist($job);
        $this->em->flush();

        $this->handler()(new RunBulkStatusMessage((int) $job->id));

        $this->em->clear();

        $fresh = $this->em->find(BackgroundJob::class, $job->id);

        self::assertNotNull($fresh);
        self::assertSame(JobState::Done, $fresh->state, (string) $fresh->failureReason);

        $last  = $this->em->find(Message::class, $messageIds[array_key_last($messageIds)]);
        $names = $last?->labels->map(static fn ($label): string => (string) $label->name)->toArray() ?? [];

        sort($names);

        self::assertSame(['Archive', 'Receipts'], $names, 'the last conversation in the view was not moved');
    }

    /** Archiving marks read, for a person who asked for it, over a whole view too. */
    public function testAWholeViewArchivedIsMarkedReadWhenAskedTo(): void
    {
        $messageIds = $this->seedThreads(2);

        $this->user->archiveMarksRead = true;

        $job = $this->wholeViewJob(JobKind::Archive, 'inbox');

        $this->handler()(new RunBulkStatusMessage((int) $job->id));

        $this->em->clear();

        foreach ($messageIds as $id) {
            self::assertTrue($this->wearsRole($id, LabelRole::Archive), 'presence companion: it was archived');
            self::assertNotNull($this->em->find(Message::class, $id)?->seenAt);
        }
    }

    /**
     * "Label as" over a whole view (#804), on and then off again, across the
     * chunk boundary: the label is an entity the chunk loop's clear detaches,
     * so the LAST conversation is the one that proves it was re-read.
     */
    public function testAWholeViewIsLabelledAndUnlabelled(): void
    {
        $messageIds = $this->seedThreads();
        $label      = $this->labelResolver->customChain(['Receipts'], $this->account);

        self::assertNotNull($label);

        $labelId = (int) $label->id;
        $last    = $messageIds[array_key_last($messageIds)];

        $names = function () use ($last): array {
            $this->em->clear();
            $names = $this->em->find(Message::class, $last)?->labels->map(static fn ($l): string => (string) $l->name)->toArray() ?? [];
            sort($names);

            return $names;
        };

        foreach ([[JobKind::Label, ['Inbox', 'Receipts']], [JobKind::Unlabel, ['Inbox']]] as [$kind, $expected]) {
            // Read again each time round: the clear after the first job
            // detached the one setUp() made.
            $user = $this->em->find(User::class, $this->user->id);

            self::assertNotNull($user);

            $job       = new BackgroundJob($user, $kind);
            $job->view = ['scope' => 'inbox', 'value' => 'primary', 'unreadOnly' => false, 'labelId' => $labelId];

            $this->em->persist($job);
            $this->em->flush();

            $this->handler()(new RunBulkStatusMessage((int) $job->id));

            $this->em->clear();

            $fresh = $this->em->find(BackgroundJob::class, $job->id);

            self::assertNotNull($fresh);
            self::assertSame(JobState::Done, $fresh->state, (string) $fresh->failureReason);
            self::assertSame($expected, $names(), sprintf('%s did not reach the last conversation in the view', $kind->name));
        }
    }

    /**
     * A deadlock on the first attempt is retried, not reported as a failure.
     *
     * WHAT CAME OUT OF PRODUCTION
     *
     *     SQLSTATE[40P01]: Deadlock detected … while updating tuple (496,11)
     *     in relation "message"
     *
     * Two transactions took row locks on the same messages in opposite orders
     * and PostgreSQL killed one of them, which is the database doing its job:
     * the loser rolled back whole and would very likely win a moment later.
     * What the handler did with it was mark the whole bulk action Failed, so a
     * collision that would have cleared on its own became an error and a dead
     * indicator in front of whoever pressed "mark all read".
     *
     * THE COLLISION IS INJECTED AT THE REPOSITORY, which is the one seam in
     * apply() that a test can reach: ThreadStatusUpdater is final and the flush
     * that really deadlocks is inside it. What matters is not WHERE the
     * RetryableException comes from — the handler catches the marker, not a
     * call site — but that one of them does not end the job, and that the
     * chunk it interrupted is applied in full afterwards. Thrown once, on the
     * first chunk, so the retry has to succeed for the assertion below to hold
     * over all 250 threads.
     */
    public function testALockCollisionIsRetriedAndTheWorkStillLands(): void
    {
        $messageIds = $this->seedThreads();

        $job = $this->job();

        $threads = new class (self::getContainer()->get(ManagerRegistry::class), self::getContainer()->get(MailCountRepository::class)) extends MessageThreadRepository {
            public int $collisions = 0;

            /**
             * @param array<string, mixed> $criteria
             * @param array<string, string>|null $orderBy
             *
             * @return list<MessageThread>
             */
            public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
            {
                if (0 === $this->collisions++) {
                    // Closed first, because that is the state a real one leaves
                    // behind: UnitOfWork::commit() shuts the manager in a
                    // `finally` before the exception escapes. Without it this
                    // test would exercise the retry and skip the only line in
                    // it that can go wrong — a retry through a manager Doctrine
                    // has already closed throws EntityManagerClosed instead of
                    // re-applying anything.
                    $this->getEntityManager()->close();

                    throw new DeadlockException(
                        new class ('deadlock detected') extends \RuntimeException implements DriverException {
                            public function getSQLState(): string
                            {
                                return '40P01';
                            }
                        },
                        null,
                    );
                }

                return parent::findBy($criteria, $orderBy, $limit, $offset);
            }
        };

        $this->handler($threads)(new RunBulkStatusMessage((int) $job->id));

        // The collision really happened: one throw plus one lookup per chunk.
        self::assertGreaterThan(1, $threads->collisions, 'the repository was never reached twice');

        $this->em->clear();

        $reloaded = $this->em->find(BackgroundJob::class, $job->id);

        self::assertNotNull($reloaded);
        self::assertSame(JobState::Done, $reloaded->state, (string) $reloaded->failureReason);
        self::assertSame(self::THREADS, $reloaded->processed);

        $stillUnread = 0;

        foreach ($messageIds as $id) {
            if (null === $this->em->find(Message::class, $id)?->seenAt) {
                ++$stillUnread;
            }
        }

        self::assertSame(0, $stillUnread, 'the chunk that collided was never re-applied');
    }

    /**
     * Collisions that outlast the retries hand the job BACK, they do not end it.
     *
     * The difference is whether the transport gets another go. A job marked
     * Failed is one the redelivery skips — __invoke() returns early on anything
     * that is no longer active — so recording a lock collision as a failure
     * would quietly turn the `bulk` queue's five-attempt ladder into one
     * attempt. Left active, the envelope comes back with a fresh
     * EntityManager, re-resolves the view and finishes what is left.
     *
     * Four collisions against three attempts, so the retry is exhausted on the
     * first chunk rather than by arithmetic that happens to line up.
     */
    public function testCollisionsThatOutlastTheRetriesLeaveTheJobToTheQueue(): void
    {
        $this->seedThreads();

        $job = $this->job();

        $threads = new class (self::getContainer()->get(ManagerRegistry::class), self::getContainer()->get(MailCountRepository::class)) extends MessageThreadRepository {
            public int $collisions = 0;

            /**
             * @param array<string, mixed> $criteria
             * @param array<string, string>|null $orderBy
             *
             * @return list<MessageThread>
             */
            public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
            {
                ++$this->collisions;

                $this->getEntityManager()->close();

                throw new DeadlockException(
                    new class ('deadlock detected') extends \RuntimeException implements DriverException {
                        public function getSQLState(): string
                        {
                            return '40P01';
                        }
                    },
                    null,
                );
            }
        };

        try {
            $this->handler($threads)(new RunBulkStatusMessage((int) $job->id));

            self::fail('the collision was swallowed instead of being handed back');
        } catch (DeadlockException) {
            // What the transport sees, and what makes it redeliver.
        }

        self::assertSame(3, $threads->collisions, 'the chunk was not retried the documented number of times');

        $this->em->clear();

        $reloaded = $this->em->find(BackgroundJob::class, $job->id);

        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isActive(), 'a lock collision ended the job instead of leaving it to be redelivered');
    }

    /**
     * Emptying Spam deletes what is in Spam and nothing that is not.
     *
     * Three conversations are in the view when the job is resolved. Two are
     * spam through and through. The third carries Spam on the conversation and
     * the Inbox on its message, which is what a conversation looks like when
     * part of it was moved back between the click and the worker: it is in the
     * view and must survive it. There is no undo behind this one, so the
     * survivor is the assertion that matters.
     */
    public function testEmptyingSpamDeletesOnlyTheMailThatIsInSpam(): void
    {
        [$first, $second, $mixed] = $this->seedThreads(3);

        $this->moveToSpam($first, true);
        $this->moveToSpam($second, true);
        $this->moveToSpam($mixed, false);

        $this->user->deleteNowButtons = true;

        $job = $this->purgeJob();

        $this->handler()(new RunBulkStatusMessage((int) $job->id));

        $this->em->clear();

        $fresh = $this->em->find(BackgroundJob::class, $job->id);

        self::assertNotNull($fresh);
        self::assertSame(JobState::Done, $fresh->state, (string) $fresh->failureReason);
        self::assertSame(3, $fresh->total, 'all three were in the view, or the survivor below proves nothing');

        self::assertNull($this->em->find(Message::class, $first), 'spam is deleted for good');
        self::assertNull($this->em->find(Message::class, $second), 'all of it');
        self::assertNotNull(
            $this->em->find(Message::class, $mixed),
            'a conversation with a message outside Spam was deleted with the rest',
        );
    }

    /**
     * Emptying the bin deletes the deleted part of a conversation and leaves
     * the rest of it alone.
     *
     * A conversation one message of which was trashed is listed in Trash by
     * that message, and its row there shows only it (BinView). Emptying the
     * bin skipped such a conversation whole, so the deleted message stayed;
     * deleting the conversation would have taken live mail with it.
     */
    public function testEmptyingTheBinDeletesOnlyTheDeletedPartOfAConversation(): void
    {
        [$whole, $live] = $this->seedThreads(2);

        $inbox = $this->labelResolver->systemLabel(LabelRole::Inbox, $this->account);
        $trash = $this->labelResolver->systemLabel(LabelRole::Trash, $this->account);

        $wholeMessage = $this->em->find(Message::class, $whole);
        $liveMessage  = $this->em->find(Message::class, $live);

        self::assertNotNull($wholeMessage?->thread);
        self::assertNotNull($liveMessage?->thread);

        $wholeMessage->removeLabel($inbox);
        $wholeMessage->addLabel($trash);
        $wholeMessage->thread->removeLabel($inbox);
        $wholeMessage->thread->addLabel($trash);

        $deleted                 = new Message();
        $deleted->account        = $this->account;
        $deleted->subject        = $liveMessage->subject;
        $deleted->fromAddress    = 'sender@example.test';
        $deleted->messageId      = 'bulk-deleted-' . uniqid('', true) . '@example.test';
        $deleted->receivedAt     = new \DateTimeImmutable();
        $deleted->sentAt         = $deleted->receivedAt;
        $deleted->hasAttachments = false;
        $deleted->flags          = [];
        $deleted->addLocation($liveMessage->mailbox, 9900);
        $deleted->addLabel($trash);
        $liveMessage->thread->addMessage($deleted);
        $liveMessage->thread->addLabel($trash);

        $this->em->persist($deleted);
        $this->em->flush();

        $deletedId = (int) $deleted->id;

        $this->user->deleteNowButtons = true;

        $job = $this->purgeJob('trash');

        $this->handler()(new RunBulkStatusMessage((int) $job->id));

        $this->em->clear();

        $fresh = $this->em->find(BackgroundJob::class, $job->id);

        self::assertNotNull($fresh);
        self::assertSame(JobState::Done, $fresh->state, (string) $fresh->failureReason);

        self::assertNull($this->em->find(Message::class, $whole), 'a conversation wholly in the bin is deleted');
        self::assertNull($this->em->find(Message::class, $deletedId), 'and so is the deleted message of the other');
        self::assertNotNull($this->em->find(Message::class, $live), 'whose live message stays');
    }

    /**
     * A job that waited in the queue while the switch was turned off deletes
     * nothing, and says it failed rather than that it finished.
     */
    public function testEmptyingSpamIsRefusedOnceTheSwitchIsOff(): void
    {
        [$spam] = $this->seedThreads(1);

        $this->moveToSpam($spam, true);

        $job = $this->purgeJob();

        try {
            $this->handler()(new RunBulkStatusMessage((int) $job->id));
            self::fail('the handler deleted for good with the switch off');
        } catch (\LogicException) {
        }

        $this->em->clear();

        self::assertNotNull($this->em->find(Message::class, $spam), 'the mail is still there');
        self::assertSame(JobState::Failed, $this->em->find(BackgroundJob::class, $job->id)?->state);
    }

    /**
     * "Select all" and Delete in Drafts bins the drafts, not the mail they
     * answer — the whole-view twin of NarrowedDeleteAndRestoreTest.
     */
    public function testDeletingAllOfDraftsBinsOnlyTheDrafts(): void
    {
        [$received] = $this->seedThreads(1);

        $drafts = $this->labelResolver->systemLabel(LabelRole::Drafts, $this->account);
        $receivedMessage = $this->em->find(Message::class, $received);

        self::assertNotNull($receivedMessage?->thread);

        $draft = $this->sibling($receivedMessage, 9901);
        $draft->flags = [\App\Domain\Enum\Mail\MessageFlag::DRAFT->value];
        $draft->addLabel($drafts);
        $receivedMessage->thread->addLabel($drafts);
        $this->em->flush();

        $draftId = (int) $draft->id;

        $job = $this->wholeViewJob(JobKind::Trash, 'drafts');

        $this->handler()(new RunBulkStatusMessage((int) $job->id));
        $this->em->clear();

        self::assertSame(JobState::Done, $this->em->find(BackgroundJob::class, $job->id)?->state);
        self::assertTrue($this->wearsRole($draftId, LabelRole::Trash), 'the draft is in the bin');
        self::assertFalse($this->wearsRole($received, LabelRole::Trash), 'the mail it answers is not');
    }

    /**
     * "Select all" and Not spam brings back what is in Spam, not the rest of
     * the conversations it is part of.
     */
    public function testRestoringAllOfSpamBringsBackOnlyTheSpam(): void
    {
        [$archived] = $this->seedThreads(1);

        $inbox   = $this->labelResolver->systemLabel(LabelRole::Inbox, $this->account);
        $spam    = $this->labelResolver->systemLabel(LabelRole::Spam, $this->account);
        $archive = $this->labelResolver->systemLabel(LabelRole::Archive, $this->account);

        $archivedMessage = $this->em->find(Message::class, $archived);

        self::assertNotNull($archivedMessage?->thread);

        $archivedMessage->removeLabel($inbox);
        $archivedMessage->addLabel($archive);

        $thrown = $this->sibling($archivedMessage, 9902);
        $thrown->addLabel($spam);
        $archivedMessage->thread->removeLabel($inbox);
        $archivedMessage->thread->addLabel($spam);
        $this->em->flush();

        $thrownId = (int) $thrown->id;

        $job = $this->wholeViewJob(JobKind::Restore, 'spam');

        $this->handler()(new RunBulkStatusMessage((int) $job->id));
        $this->em->clear();

        self::assertSame(JobState::Done, $this->em->find(BackgroundJob::class, $job->id)?->state);
        self::assertTrue($this->wearsRole($thrownId, LabelRole::Inbox), 'the spam is back in the inbox');
        self::assertFalse($this->wearsRole($archived, LabelRole::Inbox), 'the archived message is not');
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function wholeViewJob(JobKind $kind, string $scope): BackgroundJob
    {
        $job       = new BackgroundJob($this->user, $kind);
        $job->view = ['scope' => $scope, 'value' => '', 'unreadOnly' => false];

        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /** Read back after a clear, so by role rather than by entity identity. */
    private function wearsRole(int $messageId, LabelRole $role): bool
    {
        foreach ($this->em->find(Message::class, $messageId)->labels ?? [] as $label) {
            if ($role === $label->role) {
                return true;
            }
        }

        return false;
    }

    /** A second message in the same conversation, with no labels yet. */
    private function sibling(Message $of, int $uid): Message
    {
        $message                 = new Message();
        $message->account        = $this->account;
        $message->subject        = $of->subject;
        $message->fromAddress    = 'sender@example.test';
        $message->messageId      = 'bulk-sibling-' . uniqid('', true) . '@example.test';
        $message->receivedAt     = new \DateTimeImmutable();
        $message->sentAt         = $message->receivedAt;
        $message->hasAttachments = false;
        $message->flags          = [];
        $message->addLocation($of->mailbox, $uid);
        $of->thread?->addMessage($message);

        $this->em->persist($message);

        return $message;
    }

    private function purgeJob(string $scope = 'spam'): BackgroundJob
    {
        $job       = new BackgroundJob($this->user, JobKind::Purge);
        $job->view = ['scope' => $scope, 'value' => '', 'unreadOnly' => false];

        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /**
     * Puts a seeded conversation in Spam.
     *
     * @param bool $whole false leaves the message itself in the Inbox, so the
     *                    conversation is listed under Spam without being
     *                    wholly in it
     */
    private function moveToSpam(int $messageId, bool $whole): void
    {
        $inbox   = $this->labelResolver->systemLabel(LabelRole::Inbox, $this->account);
        $spam    = $this->labelResolver->systemLabel(LabelRole::Spam, $this->account);
        $message = $this->em->find(Message::class, $messageId);

        self::assertNotNull($message);
        self::assertNotNull($message->thread);

        $message->thread->removeLabel($inbox);
        $message->thread->addLabel($spam);

        if (true === $whole) {
            $message->removeLabel($inbox);
            $message->addLabel($spam);
        }

        $this->em->flush();
    }

    private function handler(?MessageThreadRepository $threads = null): RunBulkStatusHandler
    {
        $container = self::getContainer();

        return new RunBulkStatusHandler(
            $container->get(\App\Repository\Job\BackgroundJob\BackgroundJobRepository::class),
            $threads ?? $container->get(\App\Repository\Mail\MessageThread\MessageThreadRepository::class),
            $container->get(\App\Repository\Mail\Message\MessageRepository::class),
            $container->get(\App\Service\Mail\ListViewResolver::class),
            $container->get(\App\Service\Mail\ThreadStatusUpdater::class),
            $container->get(\App\Service\Mail\ThreadSnoozeService::class),
            $container->get(\App\Service\Mail\MoveToService::class),
            $container->get(\App\Service\Mail\MessagePurger::class),
            $container->get(\App\Service\Mail\MailPlacement::class),
            $container->get(\App\Repository\Label\Label\LabelRepository::class),
            $container->get(\App\Service\Job\JobNotifier::class),
            $this->em,
            $container->get(\Doctrine\Persistence\ManagerRegistry::class),
            $container->get(\Psr\Log\LoggerInterface::class),
            $container->get(\App\Service\Mail\DraftsView::class),
            $container->get(\App\Service\Mail\DiscardedView::class),
            $container->get(\App\Service\Label\LabelForMailbox::class),
        );
    }

    /**
     * "Select all N" in All Mail reaches every chunk of it (#57): All Mail is
     * not a label, so ListViewResolver answers it with its own query, and a
     * whole-view job has to keep asking that query page after page.
     */
    public function testUnifiedAllMailWholeViewProcessesEveryChunk(): void
    {
        $ids = $this->seedThreads();
        $job = $this->job();

        $job->view = ['scope' => 'all_mail', 'value' => '', 'unreadOnly' => true];
        $this->em->flush();

        $this->handler()(new RunBulkStatusMessage((int) $job->id));
        $this->em->clear();

        $fresh = $this->em->find(BackgroundJob::class, $job->id);

        self::assertNotNull($fresh);
        self::assertSame(JobState::Done, $fresh->state);
        self::assertSame(self::THREADS, $fresh->processed);

        foreach ($ids as $id) {
            self::assertNotNull($this->em->find(Message::class, $id)?->seenAt);
        }
    }

    private function job(): BackgroundJob
    {
        $job = new BackgroundJob($this->user, JobKind::MarkRead);
        $job->view = ['scope' => 'inbox', 'value' => 'primary', 'unreadOnly' => true];

        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /**
     * @return list<int> the seeded message ids
     */
    private function seedThreads(int $count = self::THREADS): array
    {
        $inbox    = $this->labelResolver->systemLabel(LabelRole::Inbox, $this->account);
        $mailbox  = $this->seedMailbox();
        $now      = new \DateTimeImmutable();
        $messages = [];
        $ids      = [];

        for ($i = 0; $i < $count; ++$i) {
            $thread = new MessageThread();
            $thread->account           = $this->account;
            $thread->subject           = 'Bulk fixture ' . $i;
            $thread->normalizedSubject = 'bulk fixture ' . $i;
            $thread->lastMessageAt     = $now;
            $thread->threadingMethod   = ThreadingMethod::References;
            $thread->unreadCount       = 1;
            $thread->category          = MessageCategory::Primary;
            $thread->addLabel($inbox);

            $this->em->persist($thread);

            $message = new Message();
            $message->account        = $this->account;
            $message->subject        = 'Bulk fixture ' . $i;
            $message->fromAddress    = 'sender@example.test';
            $message->messageId      = 'bulk-' . $i . '-' . uniqid('', true) . '@example.test';
            $message->receivedAt     = $now;
            $message->sentAt         = $now;
            $message->hasAttachments = false;
            $message->flags          = [];
            $message->category       = MessageCategory::Primary;
            $message->addLocation($mailbox, 9000 + $i);
            $message->addLabel($inbox);
            $thread->addMessage($message);

            $this->em->persist($message);

            $messages[] = $message;
        }

        $this->em->flush();

        foreach ($messages as $message) {
            $ids[] = (int) $message->id;
        }

        return $ids;
    }

    private function seedAccount(): void
    {
        $user = new User();
        $user->email     = 'bulk-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Bulk';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account = new Account();
        $account->usr            = $user;
        $account->email          = 'bulk-fixture@example.test';
        $account->username       = 'bulk-fixture@example.test';
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);

        $this->em->flush();

        $this->user    = $user;
        $this->account = $account;
    }

    private function seedMailbox(): Mailbox
    {
        $mailbox = new Mailbox();
        $mailbox->account       = $this->account;
        $mailbox->name          = 'INBOX';
        $mailbox->fullPath      = 'INBOX';
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;

        $this->em->persist($mailbox);
        $this->em->flush();

        return $mailbox;
    }
}
