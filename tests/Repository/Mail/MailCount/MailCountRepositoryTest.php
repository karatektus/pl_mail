<?php

declare(strict_types=1);

namespace App\Tests\Repository\Mail\MailCount;

use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ListLevel;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\MailCount\MailCountRepository;
use App\Repository\Mail\Message\MessageLabelRepository;
use App\Repository\Mail\Message\MessageListBadgeRepository;
use App\Repository\Mail\Message\MessageListRepository;
use App\Repository\Mail\MessageThread\MailListQuery;
use App\Repository\Mail\MessageThread\MessageThreadBadgeRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Service\Label\ThreadLabelSynchronizer;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The stored counters say what the lists would count (#961).
 *
 * Two claims, and each is the way stored numbers go wrong. First, every total
 * a repository now reads from mail_count equals MailListQuery::count() over
 * the same list, at both levels, on a mailbox that has each thing a counter
 * has to get right: the bin, a conversation only partly in it, mail held for
 * the assistant, Spam and Snoozed, a custom tab, a conversation wearing two
 * Inbox labels, a hidden and a switched-off account. Second, after a run of
 * the writes that move counts — reading, starring, binning and restoring,
 * moving tabs, deleting a label, a conversation and an email — the counters
 * are what counting everything again from nothing gives. A counter kept by
 * adjusting is only as right as its worst write path, and this is the check
 * that none of them leaves it behind.
 *
 * Against the real database: the counters are kept by triggers there, and a
 * double could only agree with itself.
 */
final class MailCountRepositoryTest extends KernelTestCase
{
    /**
     * The counters as readers see them: mail_count plus the journal not yet
     * folded into it (#1309), without the keys whose changes cancelled out.
     */
    private const string COUNTERS = '(SELECT * FROM mail_count_now WHERE (threads, unread_threads, live_threads, live_unread_threads,'
        . ' emails, unread_emails, live_emails, live_unread_emails) <> (0, 0, 0, 0, 0, 0, 0, 0)) c';

    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;
    private Account $account;
    private Account $second;
    private Account $hidden;
    private Account $switchedOff;

    /** @var array<string, Label> by role value */
    private array $roles = [];

    private Label $receipts;
    private Label $work;
    private Label $secondInbox;
    private InboxCategory $shipping;

    /** @var list<Message> */
    private array $messages = [];

    /** @var list<MessageThread> */
    private array $threads = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->seedMailbox();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testEveryConversationTotalIsWhatItsListCounts(): void
    {
        $this->assertListsAgree(ListLevel::Conversation);
    }

    public function testEveryEmailTotalIsWhatItsListCounts(): void
    {
        $this->assertListsAgree(ListLevel::Email);
    }

    public function testTheTabStripAddsUpToTheTabsItOpens(): void
    {
        foreach ([ListLevel::Conversation, ListLevel::Email] as $level) {
            foreach ([null, [(int) $this->account->id]] as $accountIds) {
                $strip = $this->countsFor($level)->countTabsForUnifiedInbox($this->user, $accountIds);

                foreach ($this->tabs() as $key => $tab) {
                    self::assertSame(
                        $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->inbox($level, $this->user, $tab, false, $accountIds)),
                        $strip['threads'][$key] ?? 0,
                        sprintf('%s total of tab %s', $level->name, $key),
                    );
                    self::assertSame(
                        $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->inbox($level, $this->user, $tab, true, $accountIds)),
                        $strip['unread'][$key] ?? 0,
                        sprintf('%s unread of tab %s', $level->name, $key),
                    );
                }
            }

            $accountStrip = $this->countsFor($level)->countTabsForAccountInbox($this->account);

            foreach ($this->tabs() as $key => $tab) {
                self::assertSame(
                    $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->accountInbox($level, $this->account, $tab, true)),
                    $accountStrip['unread'][$key] ?? 0,
                    sprintf('%s unread of the account tab %s', $level->name, $key),
                );
            }
        }
    }

    /**
     * The sidebar's numbers, which are not list totals: the Inbox leaves out
     * held mail, the bin counts its own, Starred counts a binned conversation,
     * and a conversation wearing two Inbox labels or two custom labels is one.
     * Asserted as numbers, from the fixture, because there is no list that
     * counts any of them.
     */
    public function testTheBadgesCountWhatTheSidebarPromises(): void
    {
        $badges = self::getContainer()->get(MessageThreadBadgeRepository::class);

        $perRole = $badges->countUnreadPerRole($this->user);

        // Primary, the custom tab's, the partly binned, the twice-labelled,
        // and the second account's; not the held one, the hidden account's or
        // the switched-off one's.
        self::assertSame(5, $perRole['inbox'] ?? 0, 'Inbox: no held mail, one per conversation');
        // The binned conversation, and the partly binned one wearing Trash.
        self::assertSame(2, $perRole['trash'] ?? 0, 'Trash counts what wears it, binned or not');
        self::assertSame(1, $perRole['spam'] ?? 0);
        self::assertSame(1, $perRole['snoozed'] ?? 0);
        self::assertSame(2, $badges->countUnreadForStarred($this->user), 'Starred counts a binned conversation too');
        self::assertSame(2, $badges->countUnreadInUserLabels($this->user), 'One conversation wears both custom labels; the binned one does not count');
        self::assertSame(self::byKey([(int) $this->receipts->id => 2, (int) $this->work->id => 1]), self::byKey($badges->countUnreadPerUserLabel($this->user)));
        self::assertSame(self::byKey([(int) $this->receipts->id => 1, (int) $this->work->id => 1]), self::byKey($badges->countUnreadPerUserLabel($this->user, $this->account)));
        self::assertSame(self::byKey([(int) $this->account->id => 4, (int) $this->second->id => 1]), self::byKey($badges->countUnreadInboxPerAccount($this->user)));

        $emailBadges = self::getContainer()->get(MessageListBadgeRepository::class);

        // One email in each of the five conversations above.
        self::assertSame(5, $emailBadges->countUnreadPerRole($this->user)['inbox'] ?? 0);
        self::assertSame(1, $emailBadges->countUnreadPerRole($this->user)['trash'] ?? 0, 'Two binned emails, one of them read');
        self::assertSame(2, $emailBadges->countUnreadForStarred($this->user));
    }

    /**
     * What Email/query lists in each Mailbox: every label but the bin leaves
     * out the mail in the bin (#1329), as the web lists do.
     */
    public function testJmapCountsEveryLabelledEmailAndConversationOutsideTheBin(): void
    {
        $labels = self::getContainer()->get(MessageLabelRepository::class);
        $emails = $labels->countEmailsPerLabelForAccount((int) $this->account->id);
        $byHand = $this->connection->fetchAllAssociativeIndexed(
            "SELECT ml.label_id, COUNT(*) AS total, COUNT(*) FILTER (WHERE m.seen_at IS NULL) AS unread
               FROM message_label ml JOIN message m ON m.id = ml.message_id JOIN label l ON l.id = ml.label_id
              WHERE m.account_id = :account
                AND (l.role = 'trash' OR NOT EXISTS (
                     SELECT 1 FROM message_label bml JOIN label bl ON bl.id = bml.label_id
                      WHERE bml.message_id = m.id AND bl.role = 'trash'))
              GROUP BY ml.label_id",
            ['account' => $this->account->id],
        );

        self::assertNotSame([], $byHand);

        foreach ($byHand as $labelId => $row) {
            self::assertSame(['total' => (int) $row['total'], 'unread' => (int) $row['unread']], $emails[(int) $labelId] ?? null, sprintf('label %d', $labelId));
        }

        $threads = $labels->countThreadsPerLabelForAccount((int) $this->account->id);

        self::assertSame(['total' => 1, 'unread' => 1], $threads[(int) $this->receipts->id] ?? null, 'Receipts: the live conversation, not the binned one');
    }

    public function testAfterEveryKindOfWriteTheCountersAreWhatARecountGives(): void
    {
        $synchronizer = self::getContainer()->get(ThreadLabelSynchronizer::class);
        [$primary, , , $receipts, $binned, $partly] = $this->threads;

        // Read one, star one, unread another.
        $this->messages[0]->seenAt = new DateTimeImmutable();
        $primary->unreadCount      = 0;
        $primary->starredAt        = new DateTimeImmutable();
        $this->em->flush();

        // Bin the rest of the partly binned conversation, restore the binned
        // one, move a conversation to another tab and back out of a custom one.
        foreach ($partly->messages as $message) {
            $message->removeLabel($this->roles['inbox'])->addLabel($this->roles['trash']);
        }
        $synchronizer->sync($partly);

        foreach ($binned->messages as $message) {
            $message->removeLabel($this->roles['trash'])->addLabel($this->roles['inbox']);
        }
        $synchronizer->sync($binned);

        $primary->category      = MessageCategory::Updates;
        $receipts->userCategory = null;
        $this->em->flush();

        $this->assertCountersMatchARecount();

        // Raw SQL, which no PHP hook would have seen.
        $this->connection->executeStatement('UPDATE message SET seen_at = NULL WHERE account_id = :account', ['account' => $this->account->id]);
        $this->connection->executeStatement('UPDATE message_thread SET unread_count = message_count WHERE account_id = :account', ['account' => $this->account->id]);
        $this->assertCountersMatchARecount();

        // Deletions, by the ORM and by cascade.
        $this->em->remove($this->threads[2]);
        $this->em->flush();
        $this->connection->executeStatement('DELETE FROM message WHERE id = :id', ['id' => $this->messages[1]->id]);
        $this->connection->executeStatement('DELETE FROM label WHERE id = :id', ['id' => $this->work->id]);
        $this->connection->executeStatement('DELETE FROM inbox_category WHERE id = :id', ['id' => $this->shipping->id]);
        $this->assertCountersMatchARecount();

        // An account going takes its counters with it.
        $this->connection->executeStatement('DELETE FROM account WHERE id = :id', ['id' => $this->second->id]);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::COUNTERS . ' WHERE account_id = :id', ['id' => $this->second->id]));
        $this->assertCountersMatchARecount();
    }

    /**
     * Writes go to the journal and the fold moves them into mail_count
     * (#1309): what readers see is the same before and after, and the journal
     * is empty once folded. A label deleted before the fold leaves journal
     * rows behind, with no foreign key to take them; readers never see them
     * and the fold drops them.
     */
    public function testFoldingTheJournalChangesNoNumber(): void
    {
        $sql = 'SELECT * FROM ' . self::COUNTERS
            . ' ORDER BY account_id, bucket, label_id NULLS FIRST, role NULLS FIRST, category NULLS FIRST, user_category_id NULLS FIRST';

        self::assertNotSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM mail_count_delta'), 'the fixture\'s writes are in the journal');

        $this->connection->executeStatement('DELETE FROM label WHERE id = :id', ['id' => $this->work->id]);
        self::assertNotSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM mail_count_delta WHERE label_id = :id', ['id' => $this->work->id]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::COUNTERS . ' WHERE label_id = :id', ['id' => $this->work->id]), 'a deleted label has no numbers');

        $before = $this->connection->fetchAllAssociative($sql);

        self::assertGreaterThan(0, self::getContainer()->get(MailCountRepository::class)->fold());

        self::assertSame($before, $this->connection->fetchAllAssociative($sql));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM mail_count_delta'), 'folded, and the deleted label\'s rows dropped');
        $this->assertCountersMatchARecount();
    }

    public function testATruncatedMailboxKeepsNoNumbers(): void
    {
        self::assertNotSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::COUNTERS));

        $this->connection->executeStatement('TRUNCATE message_thread CASCADE');

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::COUNTERS));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM thread_count_state'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM message_count_state'));
    }

    // ── assertions ───────────────────────────────────────────────────────────

    private function assertListsAgree(ListLevel $level): void
    {
        $repository = $this->countsFor($level);
        $user       = $this->user;

        foreach ([false, true] as $unread) {
            $what = sprintf('%s, unread only: %s', $level->name, true === $unread ? 'yes' : 'no');

            foreach ([null, [(int) $this->account->id], []] as $accountIds) {
                foreach ([null, ...array_values($this->tabs())] as $tab) {
                    self::assertSame(
                        $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->inbox($level, $user, $tab, $unread, $accountIds)),
                        $repository->countForUnifiedInbox($user, $tab, $unread, $accountIds),
                        sprintf('unified inbox, tab %s, %s', null === $tab ? 'all' : $tab->value, $what),
                    );
                }
            }

            foreach ([$this->account, $this->second, $this->hidden, $this->switchedOff] as $account) {
                foreach ([null, ...array_values($this->tabs())] as $tab) {
                    self::assertSame(
                        $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->accountInbox($level, $account, $tab, $unread)),
                        $repository->countForAccountInbox($account, $tab, $unread),
                        sprintf('inbox of %s, tab %s, %s', $account->email, null === $tab ? 'all' : $tab->value, $what),
                    );
                }

                self::assertSame(
                    $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->allMail($level, $account, $unread)),
                    $repository->countForAccountAllMail($account, $unread),
                    sprintf('All Mail of %s, %s', $account->email, $what),
                );
            }

            foreach (LabelRole::cases() as $role) {
                if (LabelRole::AllMail === $role) {
                    continue;
                }

                self::assertSame(
                    $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->role($level, $user, $role, $unread)),
                    $repository->countForRole($user, $role, $unread),
                    sprintf('role %s, %s', $role->value, $what),
                );
            }

            foreach ([...array_values($this->roles), $this->receipts, $this->work, $this->secondInbox] as $label) {
                foreach ([null, $this->account, $this->second] as $account) {
                    self::assertSame(
                        $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->label($level, $label, $account, $unread)),
                        $repository->countForLabel($label, $account, $unread),
                        sprintf('label %s under %s, %s', $label->name, null === $account ? 'every account' : $account->email, $what),
                    );
                }
            }

            self::assertSame(
                $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->allMail($level, $user, $unread)),
                $repository->countForUnifiedAllMail($user, $unread),
                'unified All Mail, ' . $what,
            );
            self::assertSame(
                $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->starred($level, $user, $unread)),
                $repository->countForStarred($user, $unread),
                'Starred, ' . $what,
            );
        }

        self::assertSame(
            $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->unread($level, $user)),
            $repository->countForUnread($user),
            'the Unread view',
        );

        // A workspace narrows every list to its accounts.
        $scoped = $repository->withScope([(int) $this->second->id]);

        self::assertSame(
            $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->role($level, $user, LabelRole::Inbox, false), [(int) $this->second->id]),
            $scoped->countForRole($user, LabelRole::Inbox),
            'Inbox in a workspace',
        );
        self::assertSame(
            $this->listCount($level, fn (MailListQuery $lists): QueryBuilder => $lists->label($level, $this->receipts, null, false), [(int) $this->second->id]),
            $scoped->countForLabel($this->receipts),
            'a label in a workspace',
        );
    }

    /**
     * The counters as they are, then as counting everything again from
     * nothing makes them. Inside the test's transaction, so the recount is
     * rolled back with it.
     */
    private function assertCountersMatchARecount(): void
    {
        $sql    = 'SELECT account_id, bucket, label_id, role, category, user_category_id, threads, unread_threads, live_threads, live_unread_threads,'
            . ' emails, unread_emails, live_emails, live_unread_emails FROM ' . self::COUNTERS
            . ' ORDER BY account_id, bucket, label_id NULLS FIRST, role NULLS FIRST, category NULLS FIRST, user_category_id NULLS FIRST';
        $before = $this->connection->fetchAllAssociative($sql);

        self::getContainer()->get(MailCountRepository::class)->recount(null);

        self::assertSame($this->connection->fetchAllAssociative($sql), $before, 'kept counters differ from a recount');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::COUNTERS . ' WHERE LEAST(threads, unread_threads, live_threads, live_unread_threads, emails, unread_emails, live_emails, live_unread_emails) < 0'));
    }

    /**
     * @param \Closure(MailListQuery): \Doctrine\ORM\QueryBuilder $list
     * @param list<int>|null                                       $scope
     */
    private function listCount(ListLevel $level, \Closure $list, ?array $scope = null): int
    {
        $lists = new MailListQuery($this->em, $scope);

        return $lists->count($list($lists), $level);
    }

    private function countsFor(ListLevel $level): MessageThreadRepository|MessageListRepository
    {
        return self::getContainer()->get(ListLevel::Conversation === $level ? MessageThreadRepository::class : MessageListRepository::class);
    }

    /** @return array<string, InboxTab> */
    private function tabs(): array
    {
        $tabs = [];

        foreach ([MessageCategory::Primary, MessageCategory::Promotions, MessageCategory::Updates] as $category) {
            $tabs[$category->value] = InboxTab::builtIn($category);
        }

        $custom               = InboxTab::custom((int) $this->shipping->id, $this->shipping->name);
        $tabs[$custom->value] = $custom;

        return $tabs;
    }

    // ── the mailbox ──────────────────────────────────────────────────────────

    private function seedMailbox(): void
    {
        $this->user        = $this->seedUser();
        $this->account     = $this->seedAccount('counts@example.test');
        $this->second      = $this->seedAccount('counts-second@example.test');
        $this->hidden      = $this->seedAccount('counts-hidden@example.test', hidden: true);
        $this->switchedOff = $this->seedAccount('counts-off@example.test', mailEnabled: false);

        foreach ([LabelRole::Inbox, LabelRole::Trash, LabelRole::Spam, LabelRole::Snoozed, LabelRole::Drafts, LabelRole::Sent, LabelRole::Archive] as $role) {
            $this->roles[$role->value] = $this->seedLabel(ucfirst($role->value), $role);
        }

        $this->receipts    = $this->seedLabel('Receipts');
        $this->work        = $this->seedLabel('Work');
        $this->secondInbox = $this->seedLabel('Inbox (2)', LabelRole::Inbox);

        $this->shipping       = new InboxCategory();
        $this->shipping->usr  = $this->user;
        $this->shipping->name = 'Shipping';
        $this->em->persist($this->shipping);
        $this->em->flush();

        $inbox = $this->roles['inbox'];
        $trash = $this->roles['trash'];

        // 0: Primary, one of two emails unread.
        $this->conversation(MessageCategory::Primary, [[false, [$inbox]], [true, [$inbox]]]);
        // 1: Promotions, read.
        $this->conversation(MessageCategory::Promotions, [[true, [$inbox]]]);
        // 2: held for the assistant: in the Inbox, in no tab.
        $this->conversation(null, [[false, [$inbox]]]);
        // 3: filed in the custom tab, wearing both custom labels.
        $this->conversation(MessageCategory::Updates, [[false, [$inbox, $this->receipts, $this->work]]], tab: $this->shipping);
        // 4: in the bin as a whole, still wearing Receipts, starred.
        $this->conversation(MessageCategory::Primary, [[false, [$trash, $this->receipts]], [true, [$trash]]], starred: true);
        // 5: one email binned, a reply in the Inbox.
        $this->conversation(MessageCategory::Primary, [[true, [$trash]], [false, [$inbox]]]);
        // 6, 7: Spam, Snoozed.
        $this->conversation(null, [[false, [$this->roles['spam']]]]);
        $this->conversation(null, [[false, [$this->roles['snoozed']]]]);
        // 8: archived, unlabelled, starred.
        $this->conversation(null, [[false, []]], starred: true);
        // 9: wearing two Inbox labels.
        $this->conversation(MessageCategory::Promotions, [[false, [$inbox, $this->secondInbox]]]);
        // 10: sent and a draft.
        $this->conversation(null, [[true, [$this->roles['sent']]], [true, [$this->roles['drafts']]]]);
        // 11–13: the other accounts.
        $this->conversation(MessageCategory::Primary, [[false, [$inbox, $this->receipts]]], account: $this->second);
        $this->conversation(MessageCategory::Primary, [[false, [$inbox]]], account: $this->hidden);
        $this->conversation(MessageCategory::Primary, [[false, [$inbox]]], account: $this->switchedOff);
    }

    /**
     * A conversation of emails, each [read, labels], labelled the way the
     * application labels: on the emails, then the synchroniser.
     *
     * @param list<array{bool, list<Label>}> $emails
     */
    private function conversation(?MessageCategory $category, array $emails, ?InboxCategory $tab = null, bool $starred = false, ?Account $account = null): void
    {
        $account ??= $this->account;
        $at        = new DateTimeImmutable('2026-12-01 09:00');

        $thread                    = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = 'Counts ' . count($this->threads);
        $thread->normalizedSubject = mb_strtolower($thread->subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = $at;
        $thread->category          = $category;
        $thread->userCategory      = $tab;
        $thread->starredAt         = true === $starred ? $at : null;
        $thread->messageCount      = count($emails);
        $thread->unreadCount       = count(array_filter($emails, static fn (array $email): bool => false === $email[0]));
        $this->em->persist($thread);

        foreach ($emails as [$read, $labels]) {
            $message              = new Message();
            $message->account     = $account;
            $message->thread      = $thread;
            $message->subject     = $thread->subject;
            $message->fromAddress = 'sender@example.test';
            $message->receivedAt  = $at;
            $message->sentAt      = $at;
            $message->seenAt      = true === $read ? $at : null;
            $message->starredAt   = true === $starred ? $at : null;
            $message->flags       = [];
            $message->hasAttachments = false;

            foreach ($labels as $label) {
                $message->addLabel($label);
            }

            $thread->addMessage($message);
            $this->em->persist($message);
            $this->messages[] = $message;
        }

        $this->em->flush();
        self::getContainer()->get(ThreadLabelSynchronizer::class)->sync($thread);
        $this->em->flush();

        $this->threads[] = $thread;
    }

    private function seedLabel(string $name, ?LabelRole $role = null): Label
    {
        $label            = new Label();
        $label->usr       = $this->user;
        $label->name      = $name;
        $label->role      = $role;
        $label->isVisible = true;

        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }

    private function seedAccount(string $email, bool $hidden = false, bool $mailEnabled = true): Account
    {
        $account                 = new Account();
        $account->usr            = $this->user;
        $account->name           = 'Counts fixture';
        $account->email          = $email;
        $account->username       = uniqid('counts-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = $mailEnabled;
        $account->hidden         = $hidden;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function seedUser(): User
    {
        $user            = new User();
        $user->email     = 'counts-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Counts';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * A map keyed by id, in key order. The badges are maps their callers look
     * up by id; the order the rows come back in is Postgres's to choose, and
     * assertSame() would compare it too.
     *
     * @param array<int, int> $map
     *
     * @return array<int, int>
     */
    private static function byKey(array $map): array
    {
        ksort($map);

        return $map;
    }
}
