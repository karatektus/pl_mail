<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\DTO\Layout\LayoutNode;
use App\Domain\DTO\Layout\Workspace;
use App\Domain\DTO\Layout\Workspaces;
use App\Domain\Enum\Layout\PaneKind;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Label\Label;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A list page costs a fixed number of queries, whatever is on it.
 *
 * The suite was fully green while every row of every list fired two extra
 * queries of its own — one for `item.account`, one for `item.messages` — so a
 * test that renders a list and reads the HTML back cannot be what guards this.
 * Nothing in the markup changes when a lazy load creeps back in; only the
 * query count does, and only against a list long enough for fifty of them to
 * be distinguishable from four.
 *
 * Hence a budget, asserted at PER_PAGE rows. The numbers below are ceilings
 * rather than equalities: a page that legitimately grows one grouped count
 * should not fail, and the gap between "a handful" and "one per row" is two
 * orders of magnitude, so a loose ceiling still catches the only regression
 * that matters.
 */
final class ThreadListQueryBudgetTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    /** MailController::PER_PAGE — a full page is the only size that shows the bug. */
    private const int PER_PAGE = 50;

    /**
     * The ceiling for one full list render.
     *
     * The six lists below currently measure 21 to 24: the list query and its
     * count, the three row preloads, the category tab counts, the sidebar's
     * grouped counters, the user read and a couple of small per-user reads.
     * Twenty-seven is that with room for a page that grows another grouped
     * query or two, and it is nowhere near the 120 the inbox cost before (52
     * account reads, 50 message-collection reads) or the 167 search cost.
     *
     * The gap is what makes the number safe to be approximate. A single
     * reintroduced per-row lazy load costs PER_PAGE queries — fifty — so it
     * cannot fit under this ceiling however much slack the ceiling has, while
     * ordinary feature work never lands anywhere near it. Raising this constant
     * by more than a few at a time means something is being paid per row again;
     * find it rather than widening this.
     *
     * ── Why this was thirty, and what moved ─────────────────────────────────
     * The 18-to-21 this docblock used to quote had drifted to 26-to-29 without
     * anything per-row coming back — page furniture accumulating one honest
     * query at a time, which is precisely what a loose ceiling is there to
     * tolerate. Five of those were then found to be the SAME question asked
     * twice or three times by services that could not see each other: three
     * `label … role = ?` single-row reads where one `role IN (…)` serves the
     * sidebar's whole system block (SidebarCounts::roleLabelId), two identical
     * visible-calendar reads plus their superset where one read serves all
     * three (App\Service\Calendar\UserCalendars), and an account read plus its
     * own superset, likewise (App\Service\Mail\UserAccounts).
     *
     * Every remaining statement on every one of the six lists is now distinct.
     * That is what the QUERY_BUDGET_VERBOSE=1 dump is for: a repeat count above
     * 1 on a shape is the thing to look at, and there are none left that are
     * not deliberate — the two `GROUP BY l0_.role` statements and the two
     * starred ones differ by `listed_at IS NULL`, which is new-mail markers
     * against plain unread, and they are two answers rather than one asked
     * twice.
     */
    // 28 since the sidebar reads the user's change sequence when it is drawn
    // (SidebarCounts::changeSequence()): one MAX over an index, per page that
    // has a sidebar and not per row. A list-frame navigation draws no sidebar
    // and FRAME_BUDGET below is unchanged.
    //
    // 29 since the sidebar marks Drafts while a draft's send has finally
    // failed (#125, SidebarCounts::unsentDrafts()): one COUNT over a partial
    // index that holds only the marked rows, per page with a sidebar. Not per
    // row, and not in a frame, so FRAME_BUDGET is unchanged again.
    //
    // 31 since the sidebar draws the reader's unified inboxes (#265): their
    // rows (`unified_inbox WHERE usr_id = ?`) and which accounts each holds
    // (one read of the accounts LEFT JOINed to unified_inbox_account). Both
    // made once per request, whoever asks (UnifiedInboxes). Their badges and
    // dots add nothing while one inbox holds every account — they are the
    // Inbox role's numbers then, already read — and one grouped read each when
    // there are several.
    //
    // 34 since a row can show the sender's picture (#639): other users'
    // profile pictures by address, the reader's contacts' photos by address,
    // and the administrator's lookup switch — three reads per PAGE, made once
    // for every sender on it (SenderPictures::preload() from ThreadRows). A
    // fourth, the looked-up pictures, is made only while lookups are on.
    //
    // 36 since the page knows what is about to happen (#783): the dot on
    // Happening soon and the moment the workspace tabs' "new" counts can
    // change by the clock alone — one read over the calendars and one over
    // the tasks, each answering both (WorkspaceNews::pulse()). The other
    // workspaces' counts add nothing for somebody with one workspace, which
    // the fixture user is.
    //
    // 37 since policies decide which features a person may use (#596): the
    // sidebar, the settings tree and the layout ask, and one read answers
    // them all — the values that apply to the reader, with the team switch
    // and their groups folded into the same statement
    // (PolicySettingRepository::findApplyingTo()).
    //
    // 38 since the sidebar lists the mailboxes shared with the reader (#597):
    // one read of the access rows that reach them, with the team switch and
    // their groups folded into the same statement, as the policies do
    // (AccountAccessRepository::findAllReachingOrOwned()), made once per request
    // (MailboxAccess). Not in a frame, so FRAME_BUDGET is unchanged.
    //
    // 35 since the sidebar reads its unread badges and its new-mail dots
    // together (#1142, BadgeTallies): role, label and Starred were each two
    // scans of the same join, a count and the same count of what is new, and
    // are one each now. Not per row, so FRAME_BUDGET is unchanged by it.
    //
    // 39 since the counts are stored (#961). Each badge and total that was
    // one aggregate over the reader's mail is a read of a few counter rows
    // now, and the "new" dots, which depend on the clock, a count over the
    // recent unlisted conversations only: role, label and Starred are two
    // small reads each where they were one large one, and the reader's
    // accounts are read once per request to know whose rows to add up. More
    // statements, each an index lookup, instead of statements that read the
    // whole mailbox (946 ms for one on a mailbox of 436,628 messages). Still
    // per page, not per row, which is what this budget is for.
    //
    // 40 since a conversation list filed under a role reads the role's label
    // ids first, as an email list has since #922 (MailListQuery::withRole(),
    // #1299): one small read of `label` per list, and Postgres no longer
    // sorts the whole folder for one page.
    //
    // 42 since LABELS lists the rows of the merged label list (#1347): the
    // labels of the mailboxes in the reader's inbox, in one read with the
    // mailboxes as a join (LabelRepository::findCustomForLabelList()), and
    // the unread number of every member of every row, in one read of the
    // stored counts (MailCountRepository::unreadPerLabel()). The heading's
    // number is still one read, now over the rows' label ids. Per page with a
    // sidebar, not per row, so FRAME_BUDGET is unchanged.
    private const int BUDGET = 42;

    /**
     * The ceiling for the INBOX alone: one above BUDGET, and the one read that
     * moved it.
     *
     * The inbox was at BUDGET exactly, so the one read the reader's own
     * tabs need — `SELECT … FROM inbox_category WHERE usr_id = ?`, an indexed
     * lookup of a table that is empty for most people — took it over. It is the
     * only statement added, it is made once per request however many callers ask
     * (App\Service\Mail\InboxTabs), and resolving `?tab=` does not add a second
     * one: a key that could not be a custom tab is answered without asking.
     *
     * Its own constant rather than a raised BUDGET, so the other five lists keep
     * the ceiling they had: a shared ceiling raised for one view would let each
     * of the others regress by a query and still pass.
     *
     * Raised with BUDGET, by the same two reads, for #265, by the same
     * three for #639, by the same two for #783, and by the same one for
     * #596 and for #597, by the four reads of the stored counts for #961, and
     * by the read of the role's label ids for #1299, and by the two reads of
     * the merged label list for #1347.
     */
    private const int INBOX_BUDGET = 43;

    /**
     * The ceiling for /mail/sidebar/counts (#1142), the request every change
     * sets off in every open tab — the most often made read in the app, and
     * the one no budget guarded.
     *
     * Twenty, measured with the same fixtures: the user, the change sequence
     * and the sidebar's shape (the labels in one read, the snoozed count, the
     * inboxes and the shared mailboxes), the three combined badge-and-dot
     * reads (BadgeTallies), the Unread view's count, the category tabs' three,
     * and the rest one each. It was 24 before those reads were combined, and
     * the shape added one.
     *
     * Twenty-five since the counts are stored (#961), for the reason BUDGET
     * gives: the three combined reads are a counter read and a count of what
     * is new each, the tabs read their counter rows, and the reader's
     * accounts are read once. Every one an index lookup.
     *
     * Twenty-six since the count of what is new in each account's Inbox reads
     * the Inbox role's label ids first (#1299).
     *
     * Thirty since it patches the rows of the merged label list (#1347): the
     * rows' labels and their unread numbers, one read each as on the page,
     * the heading's number over their ids in place of the one it replaces,
     * and the two reads the LABELS rule asks — every binding with its folder
     * and the reader's accounts (LabelKinds::inLabels()) — which a page pays
     * already for the rows it draws, and which the old per-label tree keys
     * only paid when a label had children.
     */
    private const int COUNTS_BUDGET = 30;

    /**
     * The ceiling for the same list NAVIGATED rather than visited.
     *
     * Its own number rather than a fraction of the one above, because the two
     * measure different work. A visit renders a page: the list, and around it a
     * sidebar whose counters are eight grouped queries, a topbar, a calendar
     * pane and a reading pane. A frame navigation renders the list and the
     * document head — the head is NOT optional, see App\Twig\ListFragmentGlobal
     * — and Turbo discards the rest of the body without reading it, so the
     * chrome is not made cheaper here, it is not done at all.
     *
     * Measured at PER_PAGE rows, against 21 to 24 for the same six visited:
     *
     *   archive  9    account  9    starred 10
     *   label   11    search  12    inbox   13
     *
     * Nine is the floor and it is almost all list: the user, the conversations
     * and their count, the three row preloads, and three the TOOLBAR spends on
     * the menus inside the frame (the visible labels, the accounts and their
     * aliases, for "move to" and "label as"). What separates the six from there
     * is honest per-view work that a navigation genuinely has to redo — the
     * inbox's category-tab counts and the unread number its <title> carries,
     * the label's own row, search's settings read.
     *
     * FIFTEEN, from the thirteen the busiest of them costs with room for a view
     * that grows one grouped query. Deliberately tighter than BUDGET: that one
     * is loose because page furniture accumulates honestly around a list, and
     * the whole point here is that there is no furniture left inside the frame
     * to accumulate. Something that pushes a role list over this is chrome
     * creeping back in, and finding out what is the exercise.
     *
     * Seventeen since rows show the sender's picture (#639). That is list
     * work, not chrome — the rows are what wear the pictures — and it is two
     * reads per frame, other users' pictures and the reader's contacts' photos
     * for every sender on the page, made once (SenderPictures::preload()). The
     * administrator's lookup switch is the third read on a full page; inside a
     * frame it is answered by the same read the page already made or, on the
     * inbox, adds one.
     *
     * Eighteen since policies (#596): the rows' actions ask whether rules and
     * labels are on for the reader, the one read BUDGET names.
     *
     * Nineteen since a shared mailbox's rows say who answered and who started
     * a draft (#980): the rows ask whether their mailbox is shared, which the
     * access rows reaching the reader answer, the reader's own mailboxes'
     * rows included (MailboxAccess::isSharedFor()). The sidebar's read on a
     * full page, which is why BUDGET did not move; the inbox frame made it
     * already, for #1000.
     *
     * Twenty since the counts are stored (#961): the list's total is a read
     * of its counter rows, after a read of whose accounts they are — two
     * index lookups where one COUNT read every conversation of the label.
     */
    //
    // 21 since the toolbar's "Label as" and "Move to" offer the rows of the
    // merged label list (#1347, label_picker()): one read of the labels of
    // the mailboxes in the inbox, which the page pays for its sidebar anyway.
    private const int FRAME_BUDGET = 21;

    /**
     * The same ceiling for the INBOX frame alone: sixteen, since the reader's own
     * tabs, and not chrome. The category strip is inside the inbox's frame, so
     * the one read that names the reader's own categories (`inbox_category`,
     * indexed, empty for most people, made once per request) is list work, and
     * the inbox is the only view that pays for it. It was at fifteen exactly.
     * Separate from FRAME_BUDGET for the reason INBOX_BUDGET is separate from
     * BUDGET.
     *
     * Three more since the sender pictures (#639), for the reads FRAME_BUDGET
     * names, the lookup switch included.
     *
     * Eighteen since the inbox is one of the reader's unified inboxes (#265):
     * the frame has to know which one it is and which accounts it holds, the
     * same two reads the sidebar makes on a full page, and here they are list
     * work too — they narrow the list, its count and its tab strip.
     *
     * Sixteen since the pager total, every tab's total and every tab's unread
     * come out of one grouped read (countTabsForUnifiedInbox()): those were
     * three reads of the whole inbox, the largest fixed cost of a tab click.
     *
     * Twenty since policies (#596): the rows' actions ask whether rules and
     * labels are on for the reader, the one read BUDGET names.
     *
     * Twenty-one since a shared mailbox can be put in one of the reader's
     * inboxes (#1000): which accounts the frame holds includes the shared
     * mailboxes placed in it, so the frame reads the access rows that reach the
     * reader (MailboxAccess::sharedWith()) — the read the sidebar makes on a
     * full page, which is why BUDGET and INBOX_BUDGET did not move.
     *
     * Twenty-three since the counts are stored (#961): the pager total and
     * the tab strip are reads of the Inbox's counter rows, after a read of
     * the accounts the frame adds up and of the names of the custom tabs
     * those rows are filed in — three index lookups where one grouped read
     * went through the whole inbox.
     *
     * Twenty-four since the list reads the Inbox role's label ids first
     * (#1299), the read that keeps it from sorting the whole inbox.
     */
    //
    // 25 for the same read as FRAME_BUDGET (#1347).
    private const int INBOX_FRAME_BUDGET = 25;

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        // Same reason as NewMailMarkerTest: a reboot between requests would
        // take the connection holding this test's transaction with it.
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        // A workspace of the list alone. The calendar is in a new user's first
        // workspace, and a pane on screen arrives with its body embedded: a
        // fixed handful of queries of its own, the same on an empty list as on
        // a full one. What this measures is what the LIST costs, so the other
        // panes stay out of the count.
        $this->user->setSetting(User::SETTING_WORKSPACES, (new Workspaces([
            new Workspace('w1', 'Mail', LayoutNode::pane(PaneKind::List)),
        ], 0))->toArray());
        $this->em->flush();

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * The inbox tab the regression was profiled on.
     */
    public function testAFullInboxPageStaysWithinItsQueryBudget(): void
    {
        $this->seedPage(MessageCategory::Promotions);

        $queries = $this->queriesFor('/mail/inbox?tab=promotions');

        self::assertLessThanOrEqual(
            self::INBOX_BUDGET,
            $queries,
            sprintf(
                'the inbox spent %d queries on %d rows — a per-row lazy load is back',
                $queries,
                self::PER_PAGE,
            ),
        );

        $this->assertNavigatingCostsFarLess('/mail/inbox?tab=promotions', $queries, self::INBOX_FRAME_BUDGET);
    }

    /**
     * Every other list goes through the same row partial, so a fix that only
     * reached the inbox is not a fix. Archive stands in for findForRole(),
     * which serves six of them.
     */
    public function testAFullRoleListStaysWithinItsQueryBudget(): void
    {
        $archive = $this->seedLabel('Archive', LabelRole::Archive);
        $this->seedPage(MessageCategory::Primary, $archive);

        $queries = $this->queriesFor('/mail/archive');

        self::assertLessThanOrEqual(self::BUDGET, $queries, sprintf('archive spent %d queries', $queries));

        $this->assertNavigatingCostsFarLess('/mail/archive', $queries);
    }

    /** findForStarred(). */
    public function testAFullStarredListStaysWithinItsQueryBudget(): void
    {
        $this->seedPage(MessageCategory::Primary, null, true);

        $queries = $this->queriesFor('/mail/starred');

        self::assertLessThanOrEqual(self::BUDGET, $queries, sprintf('starred spent %d queries', $queries));

        $this->assertNavigatingCostsFarLess('/mail/starred', $queries);
    }

    /** findForLabel(). */
    public function testAFullLabelListStaysWithinItsQueryBudget(): void
    {
        $label = $this->seedLabel('Receipts');
        $this->seedPage(MessageCategory::Primary, $label);

        $queries = $this->queriesFor('/mail/label/' . $label->id);

        self::assertLessThanOrEqual(self::BUDGET, $queries, sprintf('the label view spent %d queries', $queries));

        $this->assertNavigatingCostsFarLess('/mail/label/' . $label->id, $queries);
    }

    /** findForAccountInbox(). */
    public function testAFullAccountListStaysWithinItsQueryBudget(): void
    {
        $this->seedPage(MessageCategory::Primary);

        $queries = $this->queriesFor('/mail/account/' . $this->account->id);

        self::assertLessThanOrEqual(self::BUDGET, $queries, sprintf('the account view spent %d queries', $queries));

        $this->assertNavigatingCostsFarLess('/mail/account/' . $this->account->id, $queries);
    }

    /** The search results list, which renders the same rows. */
    public function testAFullSearchResultListStaysWithinItsQueryBudget(): void
    {
        $this->seedPage(MessageCategory::Primary);

        $queries = $this->queriesFor('/mail/search?q=budget');

        self::assertLessThanOrEqual(self::BUDGET, $queries, sprintf('search spent %d queries', $queries));

        $this->assertNavigatingCostsFarLess('/mail/search?q=budget', $queries);
    }

    // ── the same lists, navigated rather than visited ─────────────────────

    /**
     * The same list, fetched as a frame navigation instead of as a page.
     *
     * This is the whole point of answering Turbo's `Turbo-Frame` header with
     * the document stripped to the list frame (App\Twig\ListFragmentGlobal):
     * clicking a folder in the sidebar cannot change the sidebar, and it used
     * to re-render it anyway — along with the topbar, the calendar pane and the
     * reading pane, which is where more than half of a list page's queries go.
     *
     * Called from each of the six tests above rather than written once against
     * one list, for the same reason those six exist rather than one: the six
     * views reach the same rows through six different queries, and a saving
     * that only reached the one it was measured on is not a saving. It is also
     * the only way the ceiling below can honestly be a ceiling — it is drawn
     * over the busiest of the six, not the cheapest.
     *
     * @param int $page    what the same URI cost as an ordinary visit, so the two
     *                     numbers in a failure message are from the same fixtures
     *                     on the same run.
     * @param int $ceiling the absolute ceiling for the navigation; the inbox's own
     *                     where it differs, see INBOX_FRAME_BUDGET.
     */
    private function assertNavigatingCostsFarLess(string $uri, int $page, int $ceiling = self::FRAME_BUDGET): void
    {
        $frame = $this->queriesFor($uri, ['HTTP_TURBO_FRAME' => 'inbox-list-frame']);

        self::assertLessThanOrEqual(
            $ceiling,
            $frame,
            sprintf('%s spent %d queries navigated, where the visit spends %d', $uri, $frame, $page),
        );

        // Relative as well as absolute. The absolute number is only meaningful
        // beside the one it replaces, and a day when the page itself gets
        // cheaper is not a day this should quietly stop saving anything.
        self::assertLessThan(
            $page * 0.7,
            $frame,
            sprintf('%s: the navigation (%d) has stopped being much cheaper than the visit (%d)', $uri, $frame, $page),
        );
    }

    /**
     * The counts every change asks for, whatever the sidebar holds: a label
     * with mail in it and a full inbox behind it cost no more than an empty
     * one, because every number on it comes out of a grouped read.
     */
    public function testTheSidebarCountsStayWithinTheirQueryBudget(): void
    {
        $label = $this->seedLabel('Receipts');
        $this->seedPage(MessageCategory::Primary, $label);

        $queries = $this->queriesFor('/mail/sidebar/counts');

        self::assertLessThanOrEqual(self::COUNTS_BUDGET, $queries, sprintf('the sidebar counts spent %d queries', $queries));
    }

    /**
     * The poll's own fragment, which has been the cheap answer all along and
     * must not be made expensive by the navigation path sharing its machinery.
     */
    public function testThePollFragmentStaysTheCheapestAnswerOfAll(): void
    {
        $archive = $this->seedLabel('Archive', LabelRole::Archive);
        $this->seedPage(MessageCategory::Primary, $archive);

        $queries = $this->queriesFor('/mail/archive', ['HTTP_X_LIST_FRAGMENT' => 'inbox-list-frame']);

        self::assertLessThanOrEqual(
            self::FRAME_BUDGET,
            $queries,
            sprintf('the poll fragment spent %d queries', $queries),
        );
    }

    /**
     * The preload has to hand the collection over in the association's own
     * order, and nothing else in the suite would notice if it did not.
     *
     * The row's `latest` is only "the newest message" while the row fields
     * are sorted; #[ORM\OrderBy] guarantees that for a lazy load and a
     * hand-written query does NOT inherit it. Drop the addOrderBy in
     * MessageRepository::findRowFieldsForThreads() and every row in every list quietly starts previewing
     * whichever message Postgres happened to return last — a silent, plausible
     * wrong answer, which is the worst kind.
     */
    public function testTheBatchPreloadStillYieldsTheNewestMessageAsTheSnippet(): void
    {
        $this->seedPage(MessageCategory::Promotions);

        $this->client->request('GET', '/mail/inbox?tab=promotions');

        self::assertResponseIsSuccessful();

        $html = (string) $this->client->getResponse()->getContent();

        // Thread 04 has five messages, so it has four wrong answers available.
        self::assertStringContainsString(
            'newest body of budget thread 04',
            $html,
            'the snippet is not coming from the newest message',
        );
        self::assertStringNotContainsString(
            'older body of',
            $html,
            'an older message surfaced as a row snippet — the preload lost its order',
        );
    }

    /**
     * Rows, not just queries: a list page reads a few fields of each message
     * and must not hydrate the messages themselves.
     *
     * The query count cannot see this. The old batch preload was ONE query and
     * still pulled every body, header blob and search vector of every message
     * on the page — 175 Message entities for these fixtures, to print one
     * snippet per row. See App\Service\Mail\ThreadRows.
     */
    public function testAListPageHydratesNoMessageEntity(): void
    {
        $this->seedPage(MessageCategory::Promotions);

        $this->queriesFor('/mail/inbox?tab=promotions');

        $map = $this->em->getUnitOfWork()->getIdentityMap();

        self::assertCount(0, $map[Message::class] ?? [], 'the list hydrated whole messages again');
    }

    // ── fixtures ──────────────────────────────────────────────────────────

    /**
     * A full page of conversations of varying length.
     *
     * The lengths vary because a lazy `item.messages` costs one query per
     * THREAD regardless of how many messages come back, while the batch that
     * replaces it costs rows — so a page of uniform one-message threads would
     * flatter both and tell us nothing about either.
     */
    private function seedPage(MessageCategory $category, ?Label $extraLabel = null, bool $starred = false): void
    {
        for ($i = 0; $i < self::PER_PAGE; ++$i) {
            $thread                    = new MessageThread();
            $thread->account           = $this->account;
            $thread->subject           = sprintf('budget thread %02d', $i);
            $thread->normalizedSubject = mb_strtolower($thread->subject);
            $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
            $thread->lastMessageAt     = new DateTimeImmutable(sprintf('-%d minutes', $i));
            $thread->category          = $category;
            $thread->unreadCount       = 0 === $i % 3 ? 1 : 0;
            $thread->starredAt         = true === $starred ? new DateTimeImmutable() : null;
            $thread->addLabel($this->inbox);

            if (null !== $extraLabel) {
                $thread->addLabel($extraLabel);
            }

            $this->em->persist($thread);

            // 1 to 6 messages, so the page holds both singletons and long
            // conversations.
            $length               = ($i % 6) + 1;
            $thread->messageCount = $length;

            // INSERTED NEWEST FIRST, deliberately. A fixture written in date
            // order would sit in the table in date order, Postgres would hand
            // it back that way with no ORDER BY at all, and the ordering test
            // below would pass against a preload that had lost its sort.
            for ($m = 0; $m < $length; ++$m) {
                $message                 = new Message();
                $message->account        = $this->account;
                $message->thread         = $thread;
                $message->subject        = $thread->subject;
                $message->fromAddress    = sprintf('sender%d@example.test', $m);
                $message->fromName       = sprintf('Sender %d', $m);
                $message->receivedAt     = new DateTimeImmutable(sprintf('-%d minutes', ($i * 10) + $m + 1));
                $message->sentAt         = $message->receivedAt;
                $message->seenAt         = $message->receivedAt;
                $message->flags          = [];
                $message->hasAttachments = false;
                // The snippet is taken from the NEWEST message, and the batch
                // preload is what now decides which one that is — see the
                // ordering test.
                $message->bodyText = sprintf(
                    '%s body of %s',
                    0 === $m ? 'newest' : 'older',
                    $thread->subject,
                );

                $thread->addMessage($message);
                $this->em->persist($message);
            }
        }

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * Queries spent serving one request, as a difference rather than a total.
     *
     * The kernel is not rebooted between requests here (it cannot be — the
     * fixtures live in an open transaction on this connection), so Doctrine's
     * debug data holder never resets and its collector reports everything the
     * connection has done since the client was built, fixture INSERTs
     * included. Two identical requests and the gap between them is the cost of
     * one render, with the seeding already behind both of them.
     *
     * The first of the pair is also the warm-up the measurement needs for its
     * own reason: it is the render that retires the "New" badges, so the
     * second is the steady state every subsequent visit pays.
     */
    private function queriesFor(string $uri, array $server = []): int
    {
        // Warm-up, deliberately not the measured one. It carries the fixture
        // INSERTs the collector had not yet flushed, and it is the render that
        // retires the "New" badges — the steady state is the visit after that.
        $this->totalQueriesAfter($uri, $server);

        // Nothing may be left managed from the warm-up, or an association that
        // is still lazily mapped would look preloaded simply because the
        // previous request had already initialised it — the test would pass on
        // the strength of a warm identity map that no real request has.
        $this->em->clear();

        [$count, $sql] = $this->totalQueriesAfter($uri, $server);

        if (true === (bool) getenv('QUERY_BUDGET_VERBOSE')) {
            $map = $this->em->getUnitOfWork()->getIdentityMap();

            // Rows as well as queries. The batch preload was chosen over
            // denormalising onto MessageThread on the strength of this number
            // being UNCHANGED by it — the lazy loads hydrated every message of
            // every thread too, just fifty queries at a time.
            fwrite(\STDERR, sprintf(
                "\n%s => %d queries, %d message rows over %d threads\n",
                $uri,
                $count,
                count($map[Message::class] ?? []),
                count($map[MessageThread::class] ?? []),
            ));

            foreach ($sql as $statement => $times) {
                fwrite(\STDERR, sprintf("  %4dx %s\n", $times, (string) preg_replace('/SELECT .*? FROM /', 'SELECT … FROM ', $statement)));
            }
        }

        return $count;
    }

    /**
     * @param array<string,string> $server
     *
     * @return array{int, array<string,int>}
     */
    private function totalQueriesAfter(string $uri, array $server = []): array
    {
        $this->client->enableProfiler();
        $this->client->request('GET', $uri, server: $server);

        self::assertResponseIsSuccessful();

        $profile = $this->client->getProfile();

        self::assertNotFalse($profile, 'no profile — the query count cannot be asserted');

        $collector = $profile->getCollector('db');

        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $seen = [];

        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                $sql        = (string) preg_replace('/\s+/', ' ', (string) $query['sql']);
                $seen[$sql] = ($seen[$sql] ?? 0) + 1;
            }
        }

        arsort($seen);

        return [$collector->getQueryCount(), $seen];
    }
}
