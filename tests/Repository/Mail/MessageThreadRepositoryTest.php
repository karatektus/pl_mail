<?php

declare(strict_types=1);

namespace App\Tests\Repository\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ListSortOrder;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Repository\Mail\MessageThread\MessageThreadRebuildRepository;
use App\Repository\Mail\MessageThread\MessageThreadBadgeRepository;
use App\Service\Label\ThreadLabelSynchronizer;
use App\Service\Mail\ListViewResolver;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The thread reads that are not simply "give me rows".
 *
 * Two of these encode a decision that is invisible in the code and expensive to
 * get wrong. The account's inbox is newest-first, which is the one thing a mail
 * list may never lose. And the rethread backfill's carry-over is a COALESCE, not
 * an assignment — several old conversations can collapse into one rebuilt
 * thread, so a later snapshot that happens to be empty must not blank what an
 * earlier one restored. Written as an assignment it would still pass a
 * single-thread test and silently unstar people's mail on every real run.
 */
final class MessageThreadRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private MessageThreadRepository $repository;
    private MessageThreadBadgeRepository $messageThreadBadgeRepository;
    private MessageThreadRebuildRepository $messageThreadRebuildRepository;
    private User $user;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->repository = $container->get(MessageThreadRepository::class);
        $this->messageThreadBadgeRepository = $container->get(MessageThreadBadgeRepository::class);
        $this->messageThreadRebuildRepository = $container->get(MessageThreadRebuildRepository::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    // ── the account's inbox ──────────────────────────────────────────────────

    public function testTheAccountInboxIsNewestFirst(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);

        $this->inboxThread('older', '2026-01-01 09:00', $inbox);
        $this->inboxThread('newest', '2026-03-01 09:00', $inbox);
        $this->inboxThread('middle', '2026-02-01 09:00', $inbox);

        self::assertSame(
            ['newest', 'middle', 'older'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account)),
        );
    }

    public function testPagingWalksThatOrderWithoutRepeatingOrSkipping(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);

        $this->inboxThread('one', '2026-03-01 09:00', $inbox);
        $this->inboxThread('two', '2026-02-01 09:00', $inbox);
        $this->inboxThread('three', '2026-01-01 09:00', $inbox);

        self::assertSame(
            ['one', 'two'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account, page: 1, perPage: 2)),
        );
        self::assertSame(
            ['three'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account, page: 2, perPage: 2)),
        );
    }

    public function testTheCountIsScopedToTheAccount(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);
        $other = $this->seedAccount($this->user, 'other@example.test');

        $this->inboxThread('mine', '2026-03-01 09:00', $inbox);
        $this->inboxThread('theirs', '2026-03-01 09:00', $inbox, account: $other);

        self::assertSame(1, $this->repository->countForAccountInbox($this->account));
        self::assertSame(1, $this->repository->countForAccountInbox($other));
    }

    /**
     * The whole point of the change: clicking an account in the sidebar means
     * "show me what came in", and it used to answer with everything the account
     * held — your own sent mail interleaved through it, drafts and spam among
     * it. Sent is the one this test names because it is the one that made the
     * list unreadable: every conversation you had ever replied to appeared
     * twice over, once as it arrived and once as you answered it.
     */
    public function testTheAccountInboxLeavesOutEverythingThatIsNotInIt(): void
    {
        $inbox  = $this->seedSystemLabel(LabelRole::Inbox);
        $sent   = $this->seedSystemLabel(LabelRole::Sent);
        $drafts = $this->seedSystemLabel(LabelRole::Drafts);

        $this->inboxThread('arrived', '2026-03-01 09:00', $inbox);
        $this->inboxThread('i sent this', '2026-02-01 09:00', $sent);
        $this->inboxThread('half written', '2026-01-01 09:00', $drafts);

        self::assertSame(
            ['arrived'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account)),
        );
        self::assertSame(1, $this->repository->countForAccountInbox($this->account));
    }

    /**
     * A thread wearing the inbox label twice — which a provider can produce, and
     * which is exactly what countForUnifiedInbox()'s COUNT(DISTINCT …) exists
     * for — is one row in the list and one in the count. Counted twice, the
     * paginator offers a page that is not there.
     */
    public function testATwiceLabelledThreadIsListedAndCountedOnce(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);

        $second       = $this->seedSystemLabel(LabelRole::Inbox);
        $second->name = 'Inbox (second binding)';
        $this->em->flush();

        $thread  = $this->thread('arrived', '2026-03-01 09:00');
        $message = $this->message($thread, '2026-03-01 09:00');
        $message->addLabel($inbox);
        $message->addLabel($second);
        $this->syncThreadLabels($thread);

        self::assertSame(
            ['arrived'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account)),
        );
        self::assertSame(1, $this->repository->countForAccountInbox($this->account));

        // The grouped read the inbox page takes its pager total from tests the
        // label with EXISTS instead of joining it; still one thread.
        self::assertSame(1, array_sum($this->repository->countTabsForUnifiedInbox($this->user)['threads']));
    }

    /**
     * The sidebar's per-account Inbox badge counts a conversation once,
     * however many Inbox labels it wears, and leaves out what is read, in the
     * bin or still held for the assistant.
     */
    public function testTheInboxBadgePerAccountCountsAConversationOnce(): void
    {
        $inbox        = $this->seedSystemLabel(LabelRole::Inbox);
        $second       = $this->seedSystemLabel(LabelRole::Inbox);
        $second->name = 'Inbox (second binding)';
        $this->em->flush();

        foreach (['twice' => 1, 'once' => 1, 'read' => 0, 'held' => 1, 'binned' => 1] as $subject => $unread) {
            $thread              = $this->thread($subject, '2026-03-01 09:00');
            $thread->category    = 'held' === $subject ? null : MessageCategory::Primary;
            $thread->unreadCount = $unread;

            $message = $this->message($thread, '2026-03-01 09:00');
            $message->addLabel($inbox);
            $message->seenAt = 0 === $unread ? new DateTimeImmutable('2026-03-01 09:00') : null;

            if ('twice' === $subject) {
                $message->addLabel($second);
            }

            $this->syncThreadLabels($thread);

            if ('binned' === $subject) {
                $this->em->getConnection()->executeStatement('UPDATE message_thread SET binned = true WHERE id = ?', [$thread->id]);
            }
        }

        $badges = self::getContainer()->get(MessageThreadBadgeRepository::class);

        self::assertSame([(int) $this->account->id => 2], $badges->countUnreadInboxPerAccount($this->user));
    }

    public function testTwoInboxLabelsDoNotMoveAPageBoundary(): void
    {
        $inbox        = $this->seedSystemLabel(LabelRole::Inbox);
        $second       = $this->seedSystemLabel(LabelRole::Inbox);
        $second->name = 'Inbox (second binding)';
        $this->em->flush();

        $at = '2026-03-01 09:00';

        foreach (['one', 'two', 'three'] as $subject) {
            $thread              = $this->thread($subject, $at);
            $thread->category    = MessageCategory::Primary;
            $thread->unreadCount = 1;

            $message = $this->message($thread, $at);
            $message->addLabel($inbox);

            // The middle thread sits on the page boundary in either
            // direction. A second join row would put it on both pages.
            if ('two' === $subject) {
                $message->addLabel($second);
            }

            $this->syncThreadLabels($thread);
        }

        $expected = [
            'threads' => ['primary' => 3],
            'unread'  => ['primary' => 3],
        ];

        self::assertSame($expected, $this->repository->countTabsForUnifiedInbox($this->user));
        self::assertSame($expected, $this->repository->countTabsForAccountInbox($this->account));
        self::assertSame(
            ['primary' => 3],
            $this->repository->countUnreadByCategoryForUnifiedInbox($this->user),
        );
        self::assertSame(3, $this->repository->countForUnifiedInbox($this->user, null));
        self::assertSame(3, $this->repository->countForAccountInbox($this->account));

        foreach ([ListSortOrder::Newest, ListSortOrder::Oldest] as $sort) {
            $ordered = ListSortOrder::Newest === $sort
                ? ['three', 'two', 'one']
                : ['one', 'two', 'three'];

            foreach ([1, 2, 3] as $page) {
                $subjects = array_slice($ordered, ($page - 1) * 2, 2);

                self::assertSame(
                    $subjects,
                    $this->subjectsOf($this->repository->findForUnifiedInbox(
                        $this->user, MessageCategory::Primary, $page, 2, $sort,
                    )),
                    $sort->value . ', unified page ' . $page,
                );

                self::assertSame(
                    $subjects,
                    $this->subjectsOf($this->repository->findForAccountInbox(
                        $this->account, $page, 2, $sort, MessageCategory::Primary,
                    )),
                    $sort->value . ', account page ' . $page,
                );
            }
        }
    }

    /**
     * All Mail is every conversation outside Spam and the bin (#57): archived
     * mail that wears no label at all, sent mail, drafts and snoozed mail
     * included, each once however many labels it wears. A Spam label anywhere
     * on a conversation takes the whole of it out, and so does the bin once
     * every message of it is there.
     */
    public function testAllMailIncludesUnlabelledSentDraftAndSnoozedWithoutDuplicates(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);
        $sent  = $this->seedSystemLabel(LabelRole::Sent);
        $spam  = $this->seedSystemLabel(LabelRole::Spam);
        $trash = $this->seedSystemLabel(LabelRole::Trash);

        $thread = $this->inboxThread('multi', '2026-03-01 09:00', $inbox);
        $thread->labels->add($sent);

        $this->thread('unlabelled archive', '2026-02-01 09:00');
        $this->inboxThread('draft', '2026-01-02 09:00', $this->seedSystemLabel(LabelRole::Drafts));
        $this->inboxThread('snoozed', '2026-01-01 09:00', $this->seedSystemLabel(LabelRole::Snoozed));

        $bad = $this->inboxThread('spam union', '2026-04-01 09:00', $inbox);
        $bad->labels->add($spam);

        // Trash on the message, through the synchroniser: the bin takes a
        // conversation out once all of its messages are in it (#268), which
        // a Trash label added to the thread alone does not say.
        $bad = $this->inboxThread('trash union', '2026-04-02 09:00', $sent);
        $bad->messages->first()->addLabel($trash);
        $this->syncThreadLabels($bad);

        $this->em->flush();

        self::assertSame(
            ['multi', 'unlabelled archive', 'draft', 'snoozed'],
            $this->subjectsOf($this->repository->findForAccountAllMail($this->account)),
        );
        self::assertSame(4, $this->repository->countForAccountAllMail($this->account));
    }

    /**
     * One account's All Mail pages like any list, holds that account's mail
     * only, and keeps listing while the account is switched off — its own row
     * in the sidebar is how somebody reaches a sleeping account's mail.
     * "Select all" asks the same question through ListViewResolver, and an
     * account id that is not the reader's selects nothing.
     */
    public function testAllMailPaginationAndAccountIsolation(): void
    {
        for ($i = 0; $i < 51; ++$i) {
            $this->thread('row-' . $i, '2026-03-01 09:00');
        }

        $other = $this->seedAccount($this->user, 'other@example.test');
        $this->thread('other account', '2026-04-01 09:00', $other);

        $foreign = $this->seedAccount($this->seedUser(), 'foreign@example.test');
        $this->thread('foreign owner', '2026-04-01 09:00', $foreign);

        $first  = $this->repository->findForAccountAllMail($this->account);
        $second = $this->repository->findForAccountAllMail($this->account, page: 2);

        self::assertCount(50, $first);
        self::assertCount(1, $second);
        self::assertNotContains($second[0]->id, array_map(static fn ($t) => $t->id, $first));
        self::assertSame(51, $this->repository->countForAccountAllMail($this->account));

        $this->account->mailEnabled = false;
        $first[0]->unreadCount   = 1;
        $this->em->flush();

        self::assertCount(1, $this->repository->findForAccountAllMail($this->account, unreadOnly: true));
        self::assertSame(1, $this->repository->countForAccountAllMail($this->account, true));

        $resolver = self::getContainer()->get(ListViewResolver::class);

        self::assertCount(51, iterator_to_array($resolver->threadsIn($this->user, 'all_mail', (string) $this->account->id, false), false));
        self::assertSame([], iterator_to_array($resolver->threadsIn($this->user, 'all_mail', (string) $foreign->id, false), false));
        self::assertSame([], iterator_to_array($resolver->threadsIn($this->user, 'all_mail', '1invalid', false), false));
    }

    /**
     * All Mail across accounts: the reader's active accounts only, each
     * conversation once, newest first, and the unread filter narrowing the
     * same set. One scope for both lists — an empty value is every account,
     * an account id is that account's (AllMailView).
     */
    public function testUnifiedAllMailUsesOnlyOwnedActiveAccountsWithoutLabelDuplicates(): void
    {
        $second   = $this->seedAccount($this->user, 'second@example.test');
        $disabled = $this->seedAccount($this->user, 'disabled@example.test');
        $foreign  = $this->seedAccount($this->seedUser(), 'foreign@example.test');

        $disabled->mailEnabled = false;

        for ($i = 0; $i < 51; ++$i) {
            $this->thread('owned-' . $i, '2026-03-01 09:00');
        }

        $sent  = $this->thread('owned sent', '2026-04-01 09:00', $second);
        $draft = $this->thread('owned draft', '2026-04-02 09:00', $second);

        $draft->snoozedUntil = new DateTimeImmutable('2030-01-01');
        $draft->unreadCount  = 1;

        foreach ([LabelRole::Sent, LabelRole::Drafts] as $role) {
            $label       = $this->seedLabel($role->value);
            $label->role = $role;

            $sent->labels->add($label);
            $draft->labels->add($label);
        }

        foreach ([LabelRole::Spam, LabelRole::Trash] as $role) {
            $bad         = $this->thread('excluded-' . $role->value, '2026-05-01 09:00', $second);
            $label       = $this->seedLabel($role->value);
            $label->role = $role;

            $bad->labels->add($label);
        }

        $this->thread('disabled', '2026-05-01 09:00', $disabled);
        $this->thread('foreign', '2026-05-01 09:00', $foreign);
        $this->em->flush();

        self::assertSame(53, $this->repository->countForUnifiedAllMail($this->user));

        $first = $this->repository->findForUnifiedAllMail($this->user);
        $last  = $this->repository->findForUnifiedAllMail($this->user, page: 2);

        self::assertCount(50, $first);
        self::assertCount(3, $last);
        self::assertCount(53, array_unique(array_map(static fn ($t) => $t->id, [...$first, ...$last])));
        self::assertSame($draft->id, $first[0]->id);
        self::assertSame(1, $this->repository->countForUnifiedAllMail($this->user, true));
        self::assertSame(
            [$draft->id],
            array_map(static fn ($t) => $t->id, $this->repository->findForUnifiedAllMail($this->user, unreadOnly: true)),
        );

        $resolver = self::getContainer()->get(ListViewResolver::class);

        self::assertCount(53, iterator_to_array($resolver->threadsIn($this->user, 'all_mail', '', false), false));
        self::assertSame([], iterator_to_array($resolver->threadsIn($this->user, 'all_mail', (string) $foreign->id, false), false));
    }

    // ── rethread carry-over ──────────────────────────────────────────────────

    /**
     * The snapshot anchors each thread to its earliest message, because that is
     * the only handle that survives the rebuild — the thread rows themselves
     * are about to be deleted.
     */
    public function testTheSnapshotAnchorsAThreadToItsEarliestMessage(): void
    {
        $thread = $this->thread('anchored', '2026-03-01 09:00');

        $earliest = $this->message($thread, '2026-02-01 09:00');
        $this->message($thread, '2026-03-01 09:00');

        $rows = $this->messageThreadRebuildRepository->findCarriedOverStateForAccount((int) $this->account->id);

        self::assertCount(1, $rows);
        self::assertSame((int) $earliest->id, (int) $rows[0]['anchor']);
    }

    /**
     * The reason this is COALESCE. Two old threads collapse into one rebuilt
     * one; the first carried a star, the second carried nothing. Restoring them
     * in that order must leave the star standing.
     */
    public function testCarryOverNeverBlanksAValueAnEarlierSnapshotRestored(): void
    {
        $thread = $this->thread('collapsed', '2026-03-01 09:00');

        $this->messageThreadRebuildRepository->restoreCarriedOverState(
            (int) $thread->id,
            '2026-02-14 08:00:00',
            null,
            MessageCategory::Primary->value,
        );

        $this->messageThreadRebuildRepository->restoreCarriedOverState((int) $thread->id, null, null, null);

        $row = $this->connection->fetchAssociative(
            'SELECT starred_at, category FROM message_thread WHERE id = :id',
            ['id' => $thread->id],
        );

        self::assertNotFalse($row);
        self::assertNotNull($row['starred_at'], 'the star survived the empty snapshot');
        self::assertSame(MessageCategory::Primary->value, $row['category']);
    }

    /** Collapsed threads restore the same label twice; the second is a no-op. */
    public function testRestoringALabelTwiceLeavesOneAssignment(): void
    {
        $thread = $this->thread('labelled', '2026-03-01 09:00');
        $label  = $this->seedLabel('Carried');

        $this->messageThreadRebuildRepository->addLabelIfAbsent((int) $thread->id, (int) $label->id);
        $this->messageThreadRebuildRepository->addLabelIfAbsent((int) $thread->id, (int) $label->id);

        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM thread_label WHERE message_thread_id = :id',
            ['id' => $thread->id],
        ));
    }

    public function testLabelIdsComeBackKeyedByThread(): void
    {
        $thread = $this->thread('labelled', '2026-03-01 09:00');
        $label  = $this->seedLabel('Carried');

        $this->messageThreadRebuildRepository->addLabelIfAbsent((int) $thread->id, (int) $label->id);

        self::assertSame(
            [(int) $thread->id => [(int) $label->id]],
            $this->messageThreadRebuildRepository->findLabelIdsByThread([(int) $thread->id]),
        );
    }

    // ── derived counters ─────────────────────────────────────────────────────

    /**
     * The counter is rebuilt from the messages rather than patched, so it has
     * to be right whatever it started as — including too high.
     */
    public function testAttachmentCountsAreRebuiltFromTheMessagesThemselves(): void
    {
        $thread                  = $this->thread('with attachments', '2026-03-01 09:00');
        $thread->attachmentCount = 99;
        $this->em->flush();

        $this->message($thread, '2026-03-01 09:00', hasAttachments: true);
        $this->message($thread, '2026-03-01 10:00', hasAttachments: false);

        $this->messageThreadRebuildRepository->recomputeAttachmentCounts();

        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT attachment_count FROM message_thread WHERE id = :id',
            ['id' => $thread->id],
        ));
    }

    // ── emptied threads ──────────────────────────────────────────────────────

    public function testAThreadThatStillHasMailIsNotEmpty(): void
    {
        $empty     = $this->thread('nothing left', '2026-03-01 09:00');
        $populated = $this->thread('still here', '2026-03-01 09:00');

        $this->message($populated, '2026-03-01 09:00');

        $found = array_map(
            static fn (MessageThread $thread): int => (int) $thread->id,
            $this->messageThreadRebuildRepository->findEmptyForUser($this->user),
        );

        self::assertContains((int) $empty->id, $found);
        self::assertNotContains((int) $populated->id, $found);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    /**
     * @param list<MessageThread> $threads
     *
     * @return list<string>
     */
    // ── the bin is a place, not a label you also happen to carry ─────────────

    /**
     * The reported bug, end to end and through the real derivation.
     *
     * Trashing takes Inbox away and leaves every custom label alone, and thread
     * labels are the union of message labels — so the thread genuinely carries
     * both "Receipts" and Trash. Listing by label alone therefore showed
     * deleted mail under Receipts, which is where someone finds a conversation
     * they threw away a month ago and starts replying to it.
     */
    public function testATrashedThreadDropsOutOfItsOtherLabelViews(): void
    {
        $receipts = $this->seedLabel('Receipts');
        $trash    = $this->seedSystemLabel(LabelRole::Trash);

        $thread  = $this->thread('a receipt', '2026-02-01 09:00');
        $message = $this->message($thread, '2026-02-01 09:00');

        $message->addLabel($receipts);
        $this->syncThreadLabels($thread);

        self::assertSame(
            ['a receipt'],
            $this->subjectsOf($this->repository->findForLabel($receipts)),
            'precondition: it lists under its label before being trashed',
        );

        $message->addLabel($trash);
        $this->syncThreadLabels($thread);

        self::assertSame([], $this->subjectsOf($this->repository->findForLabel($receipts)));
        self::assertSame(0, $this->repository->countForLabel($receipts));
    }

    public function testTheTrashViewStillShowsIt(): void
    {
        $receipts = $this->seedLabel('Receipts');
        $trash    = $this->seedSystemLabel(LabelRole::Trash);

        $thread  = $this->thread('a receipt', '2026-02-01 09:00');
        $message = $this->message($thread, '2026-02-01 09:00');

        $message->addLabel($receipts);
        $message->addLabel($trash);
        $this->syncThreadLabels($thread);

        self::assertSame(
            ['a receipt'],
            $this->subjectsOf($this->repository->findForRole($this->user, LabelRole::Trash)),
        );
        self::assertSame(1, $this->repository->countForRole($this->user, LabelRole::Trash));
    }

    /**
     * The per-account folder row, which is the trap in this change: those rows
     * are built from the labels bound to an account and include its Trash
     * folder, and they go through findForLabel() like any other label. An
     * unconditional exclusion would render that folder permanently empty.
     */
    public function testTheAccountsOwnTrashFolderRowStillLists(): void
    {
        $trash = $this->seedSystemLabel(LabelRole::Trash);

        $thread  = $this->thread('binned', '2026-02-01 09:00');
        $message = $this->message($thread, '2026-02-01 09:00');

        $message->addLabel($trash);
        $this->syncThreadLabels($thread);

        self::assertSame(
            ['binned'],
            $this->subjectsOf($this->repository->findForLabel($trash)),
        );
    }

    public function testUntrashingPutsItBackUnderItsLabels(): void
    {
        $receipts = $this->seedLabel('Receipts');
        $trash    = $this->seedSystemLabel(LabelRole::Trash);

        $thread  = $this->thread('a receipt', '2026-02-01 09:00');
        $message = $this->message($thread, '2026-02-01 09:00');

        $message->addLabel($receipts);
        $message->addLabel($trash);
        $this->syncThreadLabels($thread);

        self::assertSame([], $this->subjectsOf($this->repository->findForLabel($receipts)));

        $message->removeLabel($trash);
        $this->syncThreadLabels($thread);

        self::assertSame(
            ['a receipt'],
            $this->subjectsOf($this->repository->findForLabel($receipts)),
        );
        self::assertSame(1, $this->repository->countForLabel($receipts));
    }

    /**
     * The account row, where deleted mail used to pile up most. Trashing
     * normally takes the inbox label off, but a provider that leaves both on
     * must not put the thread back in the account's inbox either — the same
     * belt-and-braces the unified list gets below.
     */
    public function testTheAccountInboxHidesTrashedThreads(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);
        $trash = $this->seedSystemLabel(LabelRole::Trash);

        $this->inboxThread('kept', '2026-03-01 09:00', $inbox);

        $binned  = $this->thread('binned', '2026-02-01 09:00');
        $message = $this->message($binned, '2026-02-01 09:00');
        $message->addLabel($inbox);
        $message->addLabel($trash);
        $this->syncThreadLabels($binned);

        self::assertSame(
            ['kept'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account)),
        );
        self::assertSame(1, $this->repository->countForAccountInbox($this->account));
    }

    /**
     * #268, the reported case: an old message deleted, a reply arriving in the
     * same conversation. The thread carries Trash because one of its messages
     * does, and the bin rule used to take it out of the Inbox on that alone —
     * new, unread mail the phone app showed and the web inbox did not.
     *
     * The thread is in the Inbox list, its count, its tab count and the
     * unread badge, and in Trash too: one message of it is there.
     */
    public function testAReplyInAPartlyDeletedConversationIsInTheInbox(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);
        $trash = $this->seedSystemLabel(LabelRole::Trash);

        $thread           = $this->thread('half deleted', '2026-03-01 09:00');
        $thread->category = MessageCategory::Primary;

        $deleted = $this->message($thread, '2026-02-01 09:00');
        $deleted->addLabel($trash);
        $deleted->seenAt = new DateTimeImmutable('2026-02-01 10:00');

        $reply = $this->message($thread, '2026-03-01 09:00');
        $reply->addLabel($inbox);
        $thread->unreadCount = 1;
        $this->syncThreadLabels($thread);

        self::assertSame(['half deleted'], $this->subjectsOf($this->repository->findForUnifiedInbox($this->user, null)));
        self::assertSame(1, $this->repository->countForUnifiedInbox($this->user, null));
        self::assertSame(['half deleted'], $this->subjectsOf($this->repository->findForAccountInbox($this->account)));
        self::assertSame(1, $this->repository->countForAccountInbox($this->account));
        self::assertSame(['primary' => 1], $this->repository->countByCategoryForAccountInbox($this->account));
        self::assertSame(1, $this->messageThreadBadgeRepository->countUnreadPerRole($this->user)[LabelRole::Inbox->value] ?? 0, 'the Inbox badge does not count the list it opens');

        self::assertSame(['half deleted'], $this->subjectsOf($this->repository->findForRole($this->user, LabelRole::Trash)));
    }

    /**
     * Deleting one message of a labelled conversation leaves the conversation
     * under its label; deleting the last one takes it out — the rule
     * testATrashedThreadDropsOutOfItsOtherLabelViews() pins, reached one
     * message at a time.
     */
    public function testAConversationLeavesItsLabelOnlyWhenAllOfItIsInTheBin(): void
    {
        $receipts = $this->seedLabel('Receipts');
        $trash    = $this->seedSystemLabel(LabelRole::Trash);

        $thread = $this->thread('two receipts', '2026-02-02 09:00');
        $first  = $this->message($thread, '2026-02-01 09:00');
        $second = $this->message($thread, '2026-02-02 09:00');
        $first->addLabel($receipts);
        $second->addLabel($receipts);

        $first->addLabel($trash);
        $this->syncThreadLabels($thread);

        self::assertSame(['two receipts'], $this->subjectsOf($this->repository->findForLabel($receipts)));
        self::assertSame(1, $this->repository->countForLabel($receipts));

        $second->addLabel($trash);
        $this->syncThreadLabels($thread);

        self::assertSame([], $this->subjectsOf($this->repository->findForLabel($receipts)));
        self::assertSame(0, $this->repository->countForLabel($receipts));
    }

    // ── the account's inbox, by category ─────────────────────────────────────

    /**
     * The tab strip on an account's own inbox, and the list a tab opens.
     *
     * Fixture: primary ×1, promotions ×2. A category narrows the list AND its
     * count to the same rows — a pager offering a page the list does not have
     * is what the two drifting apart looks like — and null is still the whole
     * inbox, which is what an untabbed reader and every caller from before the
     * tabs existed get.
     */
    public function testTheAccountInboxNarrowsToOneCategory(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);

        $this->categorisedThread('person', '2026-03-03 09:00', $inbox, MessageCategory::Primary);
        $this->categorisedThread('sale one', '2026-03-02 09:00', $inbox, MessageCategory::Promotions);
        $this->categorisedThread('sale two', '2026-03-01 09:00', $inbox, MessageCategory::Promotions);

        self::assertSame(
            ['sale one', 'sale two'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account, category: MessageCategory::Promotions)),
        );
        self::assertSame(2, $this->repository->countForAccountInbox($this->account, MessageCategory::Promotions));

        // The presence companion: the other tab is not empty, so the two
        // lines above are narrowing rather than finding nothing.
        self::assertSame(
            ['person'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account, category: MessageCategory::Primary)),
        );
        self::assertSame(1, $this->repository->countForAccountInbox($this->account, MessageCategory::Primary));

        self::assertSame(
            ['person', 'sale one', 'sale two'],
            $this->subjectsOf($this->repository->findForAccountInbox($this->account)),
        );
        self::assertSame(3, $this->repository->countForAccountInbox($this->account));
    }

    /**
     * What decides which tabs the strip shows.
     *
     * Fixture, by hand: this account's inbox holds primary ×2 and promotions ×1
     * that count. Three more are there to be left out — a promotion in ANOTHER
     * account, a promotion in the sent folder, and a binned update whose inbox
     * label a provider left on. So: primary 2, promotions 1, and no `updates`
     * key at all.
     */
    public function testCategoryCountsCoverOnlyThisAccountsLiveInbox(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);
        $sent  = $this->seedSystemLabel(LabelRole::Sent);
        $trash = $this->seedSystemLabel(LabelRole::Trash);
        $other = $this->seedAccount($this->user, 'other@example.test');

        $this->categorisedThread('person one', '2026-03-05 09:00', $inbox, MessageCategory::Primary);
        $this->categorisedThread('person two', '2026-03-04 09:00', $inbox, MessageCategory::Primary);
        $this->categorisedThread('sale', '2026-03-03 09:00', $inbox, MessageCategory::Promotions);

        $this->categorisedThread('their sale', '2026-03-02 09:00', $inbox, MessageCategory::Promotions, $other);
        $this->categorisedThread('my own sale', '2026-03-01 09:00', $sent, MessageCategory::Promotions);

        $binned           = $this->thread('binned update', '2026-02-01 09:00');
        $binned->category = MessageCategory::Updates;
        $binnedMessage    = $this->message($binned, '2026-02-01 09:00');
        $binnedMessage->addLabel($inbox);
        $binnedMessage->addLabel($trash);
        $this->syncThreadLabels($binned);

        self::assertSame(
            ['primary' => 2, 'promotions' => 1],
            $this->repository->countByCategoryForAccountInbox($this->account),
        );

        // And the other account has its own answer, so the first one is
        // scoped rather than empty-handed.
        self::assertSame(
            ['promotions' => 1],
            $this->repository->countByCategoryForAccountInbox($other),
        );
    }

    /** One thread wearing the inbox label twice is one in the tab's number. */
    public function testACategoryCountCountsATwiceLabelledThreadOnce(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);

        $second       = $this->seedSystemLabel(LabelRole::Inbox);
        $second->name = 'Inbox (second binding)';
        $this->em->flush();

        $thread           = $this->thread('arrived', '2026-03-01 09:00');
        $thread->category = MessageCategory::Social;
        $message          = $this->message($thread, '2026-03-01 09:00');
        $message->addLabel($inbox);
        $message->addLabel($second);
        $this->syncThreadLabels($thread);

        self::assertSame(['social' => 1], $this->repository->countByCategoryForAccountInbox($this->account));
    }

    public function testTheInboxHidesTrashedThreads(): void
    {
        $inbox = $this->seedSystemLabel(LabelRole::Inbox);
        $trash = $this->seedSystemLabel(LabelRole::Trash);

        $kept           = $this->thread('kept', '2026-03-01 09:00');
        $kept->category = MessageCategory::Primary;
        $keptMessage    = $this->message($kept, '2026-03-01 09:00');
        $keptMessage->addLabel($inbox);
        $this->syncThreadLabels($kept);

        // Trashing normally removes Inbox, but a provider that leaves both on
        // must not put the thread back in the inbox either.
        $binned           = $this->thread('binned', '2026-02-01 09:00');
        $binned->category = MessageCategory::Primary;
        $binnedMessage    = $this->message($binned, '2026-02-01 09:00');
        $binnedMessage->addLabel($inbox);
        $binnedMessage->addLabel($trash);
        $this->syncThreadLabels($binned);

        self::assertSame(
            ['kept'],
            $this->subjectsOf(
                $this->repository->findForUnifiedInbox($this->user, MessageCategory::Primary),
            ),
        );
    }

    public function testTheStarredListHidesTrashedThreads(): void
    {
        $trash = $this->seedSystemLabel(LabelRole::Trash);

        $kept            = $this->thread('kept', '2026-03-01 09:00');
        $kept->starredAt = new DateTimeImmutable('2026-03-01 09:00');

        $binned            = $this->thread('binned', '2026-02-01 09:00');
        $binned->starredAt = new DateTimeImmutable('2026-02-01 09:00');
        $this->em->flush();

        $message = $this->message($binned, '2026-02-01 09:00');
        $message->addLabel($trash);
        $this->syncThreadLabels($binned);

        self::assertSame(['kept'], $this->subjectsOf($this->repository->findForStarred($this->user)));
        self::assertSame(1, $this->repository->countForStarred($this->user));
    }

    // ── threading a message onto an existing conversation ───────────────────

    /**
     * Which conversation a subject-threaded message joins is a property of the
     * mailbox, not of the query planner's mood.
     *
     * The lookup takes ONE row, and two candidate conversations sharing a
     * lastMessageAt is ordinary rather than exotic — an import, a bulk sync,
     * anything that lands a batch stamped with one instant. Without a
     * tiebreaker the database was free to hand back either of them, so the same
     * mailbox could thread the same message differently on two runs, and a
     * report of "this reply went to the wrong conversation" would be
     * unreproducible by construction.
     *
     * The newest row wins, which is what `id DESC` means here: of two equally
     * recent conversations, the one started later is the better guess.
     */
    public function testATieBetweenCandidateConversationsIsBrokenTheSameWayEveryTime(): void
    {
        $sameInstant = '2026-03-01 09:00:00';

        $this->thread('Quarterly report', $sameInstant);
        $later = $this->thread('Quarterly report', $sameInstant);

        $found = $this->messageThreadRebuildRepository->findMatchingNormalizedSubjectThreadForAccount(
            'quarterly report',
            $this->account,
            new DateTimeImmutable('2026-02-01 00:00:00'),
        );

        self::assertNotNull($found, 'neither candidate conversation was found at all');
        self::assertSame(
            $later->id,
            $found->id,
            'a tie on lastMessageAt was broken by something other than the row order',
        );
    }

    // ── Drafts ───────────────────────────────────────────────────────────────

    /**
     * Drafts is ordered by when its drafts were written, not by the
     * conversation's last message. A draft does not move lastMessageAt, so a
     * reply written just now to last week's mail was listed a week down, under
     * drafts nobody had touched since.
     */
    public function testDraftsAreOrderedByWhenTheDraftWasWritten(): void
    {
        $drafts = $this->seedSystemLabel(LabelRole::Drafts);

        // A conversation from last week, answered just now.
        $answered = $this->thread('answered', '2026-01-01 09:00');
        $this->message($answered, '2026-01-01 09:00');
        $reply = $this->localDraft($answered, $drafts, '2026-03-01 12:00');

        // A fresh compose from yesterday, its thread seeded by the draft.
        $fresh = $this->thread('fresh', '2026-02-28 09:00');
        $this->localDraft($fresh, $drafts, '2026-02-28 09:00');

        // A draft synced from another client: its provider date counts, not
        // when it was synced here.
        $synced = $this->thread('synced', '2026-02-01 09:00');
        $syncedDraft = $this->message($synced, '2026-02-01 09:00');
        $syncedDraft->sentAt = null;
        $syncedDraft->addFlag(MessageFlag::DRAFT);
        $syncedDraft->addLabel($drafts);
        $this->syncThreadLabels($synced);

        self::assertSame(
            ['answered', 'fresh', 'synced'],
            $this->subjectsOf($this->repository->findForRole($this->user, LabelRole::Drafts)),
        );
        self::assertSame(
            ['synced', 'fresh', 'answered'],
            $this->subjectsOf($this->repository->findForRole($this->user, LabelRole::Drafts, sort: ListSortOrder::Oldest)),
        );
        self::assertSame(
            ['answered', 'fresh', 'synced'],
            $this->subjectsOf($this->repository->findForLabel($drafts)),
        );

        // A draft thrown in the bin does not place the conversation: the
        // answered one keeps an older live draft and sorts by that.
        $this->localDraft($answered, $drafts, '2026-01-02 09:00');
        $reply->addLabel($this->seedSystemLabel(LabelRole::Trash));
        $this->syncThreadLabels($answered);

        self::assertSame(
            ['fresh', 'synced', 'answered'],
            $this->subjectsOf($this->repository->findForRole($this->user, LabelRole::Drafts)),
        );
    }

    /**
     * A draft written here: no receivedAt, and its time is its last save,
     * which only PrePersist/PreUpdate write — set in the database instead.
     */
    private function localDraft(MessageThread $thread, Label $drafts, string $savedAt): Message
    {
        $draft             = $this->message($thread, $savedAt);
        $draft->receivedAt = null;
        $draft->sentAt     = null;
        $draft->addFlag(MessageFlag::DRAFT);
        $draft->addLabel($drafts);
        $this->syncThreadLabels($thread);

        $this->connection->executeStatement(
            'UPDATE message SET updated_at = :at WHERE id = :id',
            ['at' => $savedAt, 'id' => $draft->id],
        );

        return $draft;
    }

    /**
     * Runs the real derivation rather than writing thread_label by hand: the
     * whole point of the bug is that the thread's labels are DERIVED from its
     * messages, so a test that set them directly would be testing a state the
     * application never produces.
     */
    private function syncThreadLabels(MessageThread $thread): void
    {
        self::getContainer()->get(ThreadLabelSynchronizer::class)->sync($thread);

        // Flushed but deliberately not cleared: the tests keep hold of the
        // message and label objects to trash and untrash them, and the queries
        // under test read the database, which the flush has already caught up.
        $this->em->flush();
    }

    private function seedSystemLabel(LabelRole $role): Label
    {
        $label            = new Label();
        $label->usr       = $this->user;
        $label->name      = ucfirst($role->value);
        $label->role      = $role;
        $label->isVisible = true;

        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }

    /**
     * A thread that is actually IN a folder.
     *
     * The plain thread() helper makes a thread with no labels at all, which was
     * enough while the account listing meant "everything in this account". It
     * means the account's inbox now, so a thread has to be labelled to appear
     * in it — and labels are derived from the messages, so the label goes on a
     * message and the synchroniser does the rest.
     */
    private function inboxThread(
        string $subject,
        string $lastMessageAt,
        Label $label,
        ?Account $account = null,
    ): MessageThread {
        $thread  = $this->thread($subject, $lastMessageAt, $account);
        $message = $this->message($thread, $lastMessageAt);
        $message->addLabel($label);
        $this->syncThreadLabels($thread);

        return $thread;
    }

    /** An inbox thread with the category the tabs are built from. */
    private function categorisedThread(
        string $subject,
        string $lastMessageAt,
        Label $label,
        MessageCategory $category,
        ?Account $account = null,
    ): MessageThread {
        $thread           = $this->inboxThread($subject, $lastMessageAt, $label, $account);
        $thread->category = $category;
        $this->em->flush();

        return $thread;
    }

    private function subjectsOf(array $threads): array
    {
        return array_map(
            static fn (MessageThread $thread): string => (string) $thread->subject,
            $threads,
        );
    }

    private function thread(string $subject, string $lastMessageAt, ?Account $account = null): MessageThread
    {
        $thread                    = new MessageThread();
        $thread->account           = $account ?? $this->account;
        $thread->subject           = $subject;
        $thread->normalizedSubject = mb_strtolower($subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable($lastMessageAt);

        $this->em->persist($thread);
        $this->em->flush();

        return $thread;
    }

    private function message(MessageThread $thread, string $receivedAt, bool $hasAttachments = false): Message
    {
        $message                 = new Message();
        $message->account        = $thread->account ?? $this->account;
        $message->thread         = $thread;
        $message->subject        = $thread->subject;
        $message->fromAddress    = 'sender@example.test';
        $message->receivedAt     = new DateTimeImmutable($receivedAt);
        $message->sentAt         = $message->receivedAt;
        $message->hasAttachments = $hasAttachments;
        $message->flags          = [];

        $thread->addMessage($message);

        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function seedLabel(string $name): Label
    {
        $label            = new Label();
        $label->usr       = $this->user;
        $label->name      = $name;
        $label->isVisible = true;

        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }

    private function seedAccount(User $user, string $email = 'threads@example.test'): Account
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'Threads fixture';
        $account->email          = $email;
        $account->username       = uniqid('threads-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function seedUser(): User
    {
        $user            = new User();
        $user->email     = 'threads-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Threads';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
