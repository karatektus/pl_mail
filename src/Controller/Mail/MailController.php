<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ListSortOrder;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Insight\MailInsight;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Domain\DTO\Ai\StoredThreadSummary;
use App\Repository\Insight\MailInsight\MailInsightRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Repository\Mail\Message\MessageListRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Repository\Mail\MessageThread\MessageThreadBadgeRepository;
use App\Security\Voter\LabelVoter;
use App\Security\Voter\MailboxVoter;
use App\Security\Voter\OwnershipVoter;
use App\Service\Ai\ThreadSummariser;
use App\Service\Ai\ThreadSummaryStore;
use App\Service\Ai\ThreadTranscript;
use App\Service\Label\LabelGroupCounts;
use App\Service\Label\LabelGroups;
use App\Service\Mail\BinView;
use App\Service\Mail\InboxTabs;
use App\Service\Layout\WorkspaceScope;
use App\Service\Mail\MailLists;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\Reaction\ConversationReactionResolver;
use App\Service\Mail\MailPlacement;
use App\Service\Mail\NewMailMarkers;
use App\Service\Label\LabelKinds;
use App\Service\Mail\SidebarCounts;
use App\Service\Mail\TabIconCount;
use App\Service\Mail\ThreadListRenderer;
use App\Service\Mail\SenderPicture\SenderPictures;
use App\Service\Mail\ThreadRows;
use App\Service\Mail\ThreadSenderFacts;
use App\Service\Mail\UnifiedInboxes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionUtils;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/mail', name: 'app_mail_')]
final class MailController extends AbstractController
{
    /**
     * The key the counts payload carries its change sequence under. Namespaced
     * so it cannot be taken for a badge: no element has a count key starting
     * "state:".
     */
    public const string COUNTS_SEQUENCE_KEY = 'state:sequence';

    /**
     * The key the counts payload carries the sidebar's shape under (#1142):
     * which rows it has, as SidebarCounts::shape() hashes them. In the same
     * "state:" namespace as the sequence, for the same reason.
     */
    public const string COUNTS_SHAPE_KEY = 'state:shape';

    use ChecksCsrf;

    public function __construct(
        private readonly MailboxRepository $mailboxRepository,
        private readonly MessageRepository $messageRepository,
        private readonly MessageThreadBadgeRepository $messageThreadBadgeRepository,
        private readonly LabelRepository $labelRepository,
        private readonly AccountRepository $accountRepository,
        private readonly ThreadListRenderer $listRenderer,
        private readonly MailInsightRepository $insightRepository,
        private readonly MailPlacement $placement,
        private readonly ThreadSummariser $summariser,
        private readonly ThreadTranscript $transcript,
        private readonly ThreadSummaryStore $summaries,
        private readonly ThreadRows $threadRows,
        private readonly ThreadSenderFacts $senderFacts,
        private readonly InboxTabs $inboxTabs,
        private readonly BinView $bin,
        private readonly UnifiedInboxes $unifiedInboxes,
        private readonly NewMailMarkers $newMail,
        private readonly SenderPictures $senderPictures,
        private readonly MailLists $mailLists,
        private readonly WorkspaceScope $workspaceScope,
        private readonly MailboxAccess $mailboxAccess,
        private readonly ConversationReactionResolver $reactions,
    )
    {
    }

    /**
     * The reader's lists: conversations, or one row per email when they have
     * switched conversation view off (#615). Both answer the same methods, so
     * every list action below reads the same either way.
     */
    private function lists(): MessageThreadRepository|MessageListRepository
    {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        // Narrowed to the workspace's accounts (#783). A list that names its
        // account (one account's inbox, its All Mail) asks by that account and
        // is not narrowed further: it shows what it says.
        return $this->mailLists->for($user, $this->workspaceScope->accountIds($user));
    }

    /**
     * What a page of rows reads besides the rows, for either kind of row.
     *
     * @param list<MessageThread>|list<Message> $rows
     */
    private function preloadRows(array $rows): void
    {
        $threads = array_values(array_filter($rows, static fn (object $row): bool => $row instanceof MessageThread));
        $emails  = array_values(array_filter($rows, static fn (object $row): bool => $row instanceof Message));

        $this->threadRows->preload($threads);
        $this->threadRows->preloadEmails($emails);
    }

    /**
     * The insight strip over a conversation — none at all while it is in Spam
     * (#304).
     *
     * The strip restates the mail's claim in the app's own voice, with a
     * "track parcel" button on it, and a spam mail's claim is the thing not to
     * vouch for: the link is the phishing. The body below is still there to
     * read, under the renderer's spam rules (MessageRenderer). Moving the mail
     * out of Spam brings the strip back, since nothing is deleted.
     *
     * Spam only, not the bin: binned mail is the user's own, and its facts are
     * as true as they were (MailInsightRepository::leaveOutSpam()).
     *
     * @return list<MailInsight>
     */
    private function insightCards(MessageThread $thread): array
    {
        if (MailPlacement::SPAM === $this->placement->of($thread)) {
            return [];
        }

        return $this->insightRepository->forThread($thread);
    }

    /** Rows per page, for every list view and the pagination that clamps them. */
    private const int PER_PAGE = 50;

    /** Where the chosen list order is remembered between visits. */
    private const string SORT_SESSION_KEY = 'mail.list_sort';

    /**
     * Which order to list in: what the URL asks for, else what was asked for
     * last time, else newest-first.
     *
     * Per SESSION and across all list views, rather than per view or per user.
     * Per view would mean Inbox and Trash disagreeing about a preference the
     * user expressed once and thinks of as "how I read my mail"; storing it on
     * the user would make a choice made to scan one backlog permanent, and
     * survive into the next month on another device. A session is the span over
     * which "I am reading oldest-first right now" is actually true.
     *
     * Writing on read is deliberate: the menu is a set of plain links (see
     * _sort_menu.html.twig), so following one IS the request that records the
     * choice. That keeps the whole feature free of JavaScript, at the cost of a
     * GET with a side effect — acceptable because the effect is a display
     * preference and the same GET is idempotent in every other respect.
     */
    private function listSort(Request $request): ListSortOrder
    {
        $session = $request->getSession();
        $asked   = $request->query->get('sort');

        if (null !== $asked && '' !== $asked) {
            $sort = ListSortOrder::fromSetting($asked);
            $session->set(self::SORT_SESSION_KEY, $sort->value);

            return $sort;
        }

        return ListSortOrder::fromSetting($session->get(self::SORT_SESSION_KEY));
    }

    /**
     * The page to render — or a redirect to the last page that exists.
     *
     * `?page=999` on a 193-row folder used to render the header "201–193 of
     * 193" above nothing at all: the lower bound was clamped and the upper one
     * was not, so the arithmetic ran off the end of the list and said so. The
     * page number is user input via the URL, and the honest answer to a page
     * that does not exist is the last one that does.
     *
     * A redirect rather than a silent clamp, so the address bar stops claiming
     * a page the user is not on — otherwise reloading, bookmarking or sharing
     * the URL all carry the phantom page number along.
     *
     * Built from the current path and query rather than from a route name: this
     * serves ten list actions whose route parameters differ, and the one thing
     * they share is that only `page` needs changing.
     */
    private function pageOrRedirect(Request $request, int $total): int|RedirectResponse
    {
        $page     = max(1, (int) $request->query->get('page', 1));
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));

        if ($page <= $lastPage) {
            return $page;
        }

        $query = $request->query->all();

        // Page 1 is the bare URL. Carrying `?page=1` would make the canonical
        // first page of every list a different URL depending on how it was
        // reached.
        if (1 === $lastPage) {
            unset($query['page']);
        } else {
            $query['page'] = $lastPage;
        }

        return $this->redirect(
            $request->getPathInfo() . ([] === $query ? '' : '?' . http_build_query($query)),
        );
    }

    /**
     * Render a thread list through the shared collect-render-then-mark path.
     *
     * A thin forward to ThreadListRenderer, which SearchController uses too —
     * search results are rows the user has been shown like any others.
     *
     * @param MessageThread[]      $threads
     * @param array<string, mixed> $parameters
     */
    private function renderList(Request $request, string $template, array $threads, array $parameters): Response
    {
        return $this->listRenderer->render($request, $template, $threads, $parameters);
    }

    /**
     * "These rows are on screen" — the client half of the marker.
     *
     * This exists because the server cannot tell a render from a display, and
     * one particular gap between the two made the badge permanent. Turbo 8
     * prefetches links on hover and then reuses that response for the click, so
     * every visit to a list reached from the sidebar or the category tabs
     * arrived carrying `X-Sec-Purpose: prefetch`. renderList() correctly
     * declined to mark a speculative fetch; nothing ever marked the visit,
     * because there was no second request to mark it on. The badge survived
     * navigation, reload and everything else, forever.
     *
     * So the DOM reports in. Rows that actually entered the document say so,
     * which is the statement the feature has always claimed to make, and the
     * one no response header can make on their behalf.
     *
     * Idempotent by construction: markListedForUser() only writes where
     * listedAt is still null, so the ordinary non-prefetched case — already
     * marked server-side during the render — costs one UPDATE matching no rows.
     */
    #[Route('/threads/listed', name: 'threads_listed', methods: ['POST'])]
    public function markListed(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');
        // The new-marker controller already sends the layout's token as
        // X-CSRF-Token; nothing checked it, so any page could retire badges.
        $this->assertCsrf($request, 'ajax');

        $body = json_decode((string) $request->getContent(), true);
        $ids  = \is_array($body) && \is_array($body['ids'] ?? null) ? $body['ids'] : [];

        // Ints only, and capped. The cap is not a security boundary — ownership
        // is — but a page renders PER_PAGE rows, so a body an order of
        // magnitude past that is not a list anybody looked at.
        $ids = \array_slice(
            \array_values(\array_filter(\array_map(
                static fn (mixed $id): int => (int) $id,
                $ids,
            ), static fn (int $id): bool => $id > 0)),
            0,
            self::PER_PAGE * 2,
        );

        $marked = $this->messageThreadBadgeRepository->markListedForUser(
            $ids,
            $this->getUser(),
            new \DateTimeImmutable(),
        );

        return new JsonResponse(['marked' => $marked]);
    }

    /**
     * One of the reader's unified inboxes (#265), or the first of them at the
     * bare `/mail/inbox` — the address every link, bookmark and redirect that
     * predates several inboxes still uses, and what the first one is.
     *
     * Rendered there rather than redirected to its numbered address: the
     * frame requests, the tests and the installed app all expect the list in
     * the answer, and a redirect inside a frame navigation is one more round
     * trip for the same page.
     *
     * An id that is not one of the reader's inboxes is a 404, like a label
     * that is not theirs.
     */
    #[Route('/inbox/{inbox}', name: 'inbox', requirements: ['inbox' => '\d+'], defaults: ['inbox' => null])]
    public function inbox(
        Request $request,
        ?int $inbox = null,
    ): Response {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $unified = null === $inbox ? $this->unifiedInboxes->first($user) : $this->unifiedInboxes->find($user, $inbox);

        if (null === $unified) {
            throw $this->createNotFoundException();
        }

        // The plain /mail/inbox in a workspace of some account groups (#783)
        // is those groups together — a workspace of one group draws it as its
        // one Inbox row. A group asked for by id is that group, within the
        // workspace's accounts.
        $scope      = $this->workspaceScope->accountIds($user);
        $wholeScope = null === $inbox && null !== $scope;
        $accountIds = $wholeScope ? $scope : $this->workspaceScope->narrow($user, $this->unifiedInboxes->scopeOf($user, $unified));

        // The tab marks the strip draws are this inbox's, not every account's.
        $this->newMail->scopeTabsTo($wholeScope ? null : $unified);

        // What `?tab=` may hold, what a key that is not a tab opens, and the
        // one list somebody with the tabs switched off gets: requestedTab().
        $tab    = $this->requestedTab($request);
        $tabbed = null !== $tab;

        $unreadOnly = $this->unreadOnly($request);

        // Every tab's total, for which tabs EXIST, and every tab's unread, for
        // the icon tint — the tint is not limited to the unread filter, so
        // neither is this. The unread NUMBERS on the tabs come from the
        // sidebarCounts global in the template, the same memoised read the
        // counts endpoint answers with, so the two cannot disagree.
        //
        // One grouped read answers both, and the pager's total as well: it is
        // this tab's entry. Three reads of the whole inbox per click were the
        // largest fixed cost of switching tabs. See countTabsForUnifiedInbox().
        //
        // Not made without tabs: there is no strip to decide the shape of and
        // no icon to tint, and the one list's total is a single count.
        $tabCounts = $tabbed ? $this->lists()->countTabsForUnifiedInbox($user, $accountIds) : null;
        $tabTotals = $tabCounts['threads'] ?? [];
        $tabUnread = $tabCounts['unread'] ?? [];

        $total = null === $tab
            ? $this->lists()->countForUnifiedInbox($user, null, $unreadOnly, $accountIds)
            : (true === $unreadOnly ? $tabUnread : $tabTotals)[$tab->value] ?? 0;
        $page  = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForUnifiedInbox($user, $tab, $page, self::PER_PAGE, $sort, $unreadOnly, $accountIds);

        // Which tabs the strip shows is visibleTabs()' rule, which the account
        // page draws its own strip by as well.
        $allTabs = $tabbed ? $this->inboxTabs->allFor($user) : [];
        $tabs    = $this->visibleTabs($allTabs, $tab, $tabTotals);

        // The categories the strip does NOT show, so a drag has somewhere to
        // put mail that no thread is in yet.
        //
        // The rule above — a tab exists while it holds something — is right for
        // reading and wrong for filing: it means the only categories you can
        // move a conversation INTO are the ones it could already be in, so
        // Forums stays empty forever because nothing can be dropped there until
        // something is already there. These render as ghost tabs, visible only
        // while a drag is in flight. See mail/inbox.html.twig.
        $shownKeys = array_map(static fn (InboxTab $shown): string => $shown->value, $tabs);

        $dropTabs = false === $tabbed ? [] : array_values(array_filter(
            $allTabs,
            static fn (InboxTab $case): bool => false === $case->shared && false === in_array($case->value, $shownKeys, true),
        ));

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/inbox.html.twig', $threads, [
            'unified_inbox' => $unified,
            'tab'         => $tab,
            'tabs'        => $tabs,
            'drop_tabs'   => $dropTabs,
            'tab_unread'  => $tabUnread,
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    /**
     * The tab `?tab=` names, for the unified inbox and for one account's.
     *
     * tryFrom, not from: `?tab=` is a URL anyone can edit, and a category that
     * does not exist is a mistyped or stale link, not a server fault.
     * ValueError out of an enum here surfaced as a 500 on ?tab=quatsch. Falling
     * back to Primary shows the inbox, which is what the person following that
     * link was after.
     *
     * Resolved against the reader's OWN tabs as well as the five: a key for
     * another person's category, or for one since deleted, is no tab here and
     * takes the same fall-back — see InboxTabs::resolve().
     *
     * Null for somebody who has switched the tabs off (#29): one list, and
     * `?tab=` is then a link from before the switch, or from a bookmark, which
     * opens the inbox — the same answer a tab that does not exist gets. See
     * CategorySorting::$tabs.
     *
     * One definition for both inboxes, so that "what does a key that is not a
     * tab open" has one answer and cannot come to have two.
     */
    private function requestedTab(Request $request): ?InboxTab
    {
        $user = $this->getUser();

        if (false === $user instanceof User || false === $user->categorySorting->tabs) {
            return null;
        }

        return $this->inboxTabs->resolve($user, (string) $request->query->get('tab', ''))
            ?? InboxTab::builtIn(MessageCategory::Primary);
    }

    /**
     * Which tabs the strip is made of, for the unified inbox and for one
     * account's.
     *
     * A tab nobody's mail lands in is a door to an empty room — Gmail itself
     * has quietly retired Forums. Primary always shows, a category shows while
     * it holds anything at all, and the tab being LOOKED AT stays even when its
     * last thread just left, so the ground does not vanish underfoot; it
     * disappears on the next natural navigation.
     *
     * The reader's own tabs follow the five and obey the same rule: one shows
     * while it holds mail, or while it is being looked at.
     *
     * One rule in one place because two inboxes drawing the same strip by two
     * copies of it is how one of them quietly keeps an old answer — which is how
     * the account page came to have no tab for the reader's own categories.
     *
     * Nothing at all for somebody who has switched the tabs off, who is passed
     * no $allTabs.
     *
     * @param list<InboxTab>     $allTabs every tab the reader could be shown, from InboxTabs::allFor()
     * @param array<string, int> $totals  threads per tab key, from a repository's grouped count — for
     *                                    the unified inbox every account's, for an account's its own
     *
     * @return list<InboxTab>
     */
    private function visibleTabs(array $allTabs, ?InboxTab $current, array $totals): array
    {
        return array_values(array_filter(
            $allTabs,
            static fn (InboxTab $case): bool => MessageCategory::Primary === $case->builtIn
                || $case->value === $current?->value
                || ($totals[$case->value] ?? 0) > 0,
        ));
    }

    /**
     * A row of the merged label list by its path ("Work/Invoices", #1347):
     * the mail of every label with that path in the mailboxes whose labels
     * the reader sees, whoever owns each.
     *
     * Every mailbox owns its labels, so one path is a label per mailbox, and
     * LabelGroups is what puts them back together for one reader. It only
     * holds labels of mailboxes the reader may read, so nothing here has to
     * ask again; a path with no row is not found.
     *
     * Declared before the id-based route so "/label/path/…" never collides
     * with "/label/{id}".
     */
    #[Route('/label/path/{path}', name: 'label_path', requirements: ['path' => '.+'])]
    public function labelPathView(string $path, Request $request, LabelGroups $labelGroups): Response
    {
        /** @var User $user */
        $user  = $this->getUser();
        $group = $labelGroups->byPath($user, $path);

        if (null === $group) {
            throw $this->createNotFoundException();
        }

        $account = $this->requestedAccount($request);

        // Narrowed to one mailbox, the row is that mailbox's label.
        if (null !== $account) {
            foreach ($group->members as $member) {
                if ($member->account === $account || ($member->usr === $account->usr && false === $account->ownsLabels)) {
                    return $this->redirectToRoute('app_mail_label', ['id' => $member->id, 'account' => $account->id]);
                }
            }

            throw $this->createNotFoundException();
        }

        $unreadOnly = $this->unreadOnly($request);
        $total      = $this->lists()->countForLabelGroup($group->members, null, $unreadOnly);
        $page       = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForLabelGroup($group->members, null, $page, self::PER_PAGE, $sort, $unreadOnly);

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/label.html.twig', $threads, [
            'label'       => $group->members[0],
            'label_group' => $group,
            'account'     => null,
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    #[Route('/label/{id}', name: 'label', requirements: ['id' => '\d+'])]
    public function labelView(Label $label, Request $request): Response
    {
        // A shared mailbox's own label (#1014) is open to anybody who may read
        // the mailbox, and always narrowed to it. A folder of a mailbox shared
        // with the reader that does not own its labels yet (#597) is the
        // owner's label, and is opened only narrowed to that mailbox.
        if (null !== $label->account) {
            $this->denyAccessUnlessGranted(LabelVoter::SEE, $label);

            if ($this->requestedAccount($request) !== $label->account) {
                return $this->redirectToRoute('app_mail_label', ['id' => $label->id, 'account' => $label->account->id]);
            }
        } elseif (false === $this->isGranted(OwnershipVoter::OWN, $label)) {
            $account = $this->requestedAccount($request);

            if (null === $account || $label->usr !== $account->usr) {
                throw $this->createAccessDeniedException();
            }
        }

        return $this->renderLabel($label, $request);
    }

    private function renderLabel(Label $label, Request $request): Response
    {
        $account    = $this->requestedAccount($request);
        $unreadOnly = $this->unreadOnly($request);
        $total      = $this->lists()->countForLabel($label, $account, $unreadOnly);
        $page       = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForLabel($label, $account, $page, self::PER_PAGE, $sort, $unreadOnly);

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/label.html.twig', $threads, [
            'label'       => $label,
            'account'     => $account,
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    /**
     * Whether this view was opened from an unread badge.
     *
     * `?unread=1`, a query parameter on the same view rather than a route of
     * its own, for the reason `?account=` is one: it is a filter, the view is
     * otherwise identical, and every link that already exists — a sort, a page,
     * the account narrowing — has to keep working underneath it.
     *
     * Read as a boolean rather than compared to "1", so `?unread`, `?unread=1`
     * and `?unread=true` all mean the same thing; anything falsy, including the
     * parameter being absent, is the ordinary unfiltered view. A URL is
     * something people edit and hand to each other, and the failure mode of
     * being strict here is a link that silently shows everything while claiming
     * to show unread.
     */
    private function unreadOnly(Request $request): bool
    {
        return $request->query->getBoolean('unread');
    }

    /**
     * The `?account=` a label view may be narrowed by.
     *
     * A query parameter rather than a second route: it is a filter on the same
     * view, and the label id alone still has to resolve — the sidebar's own
     * label list means "across every account" and links without it.
     *
     * Ownership is checked here rather than trusted, because this comes
     * straight off the query string: without it, appending someone else's
     * account id would scope a label you own to threads you do not.
     */
    private function requestedAccount(Request $request): ?Account
    {
        $id = $request->query->get('account');

        if (null === $id || '' === $id) {
            return null;
        }

        $account = $this->accountRepository->find($id);

        if (null === $account) {
            throw $this->createAccessDeniedException();
        }

        // Readable rather than owned: a shared mailbox's folders are opened
        // narrowed to it (#597).
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $account);

        return $account;
    }

    /**
     * One account's INBOX — what clicking the account itself in the sidebar
     * does. Its labels sit underneath for going anywhere else in it.
     *
     * It used to be everything in the account, whatever it was labelled, and
     * that is the bug this fixes. Clicking your own address opened a list with
     * your sent mail interleaved through the mail you had received, drafts and
     * spam among it — an archive, when what a person means by clicking a
     * mailbox is "show me what came in". The sidebar's top-level Inbox is that
     * question across every account; this is the same question about one.
     *
     * Nothing is hidden by it: Sent, Drafts, Spam and the bin are all folder
     * rows under the account, one click further, which is where mail that is
     * not incoming has always been reachable.
     */
    #[Route('/account/{account}', name: 'account', requirements: ['account' => '\d+'])]
    public function accountView(Account $account, Request $request): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $account);

        // The same tabs as the unified inbox, and read the same way — the
        // reader's own included: see requestedTab(). A key for a category that
        // is not theirs, or is gone, is Primary rather than a fault, and
        // somebody who has switched the tabs off gets the whole inbox whatever
        // a stale link says.
        //
        // Only for somebody who asked for them here (User::$accountInboxTabs,
        // off by default). Everybody else gets the account's whole inbox, as
        // this page always showed, and a `?tab=` link from somebody who has
        // since switched it off opens that too rather than a narrowed list
        // with no strip to leave it by.
        //
        // An organisation mailbox has tabs of its own (#1096): its holder's
        // settings, which its Manage members change, and everybody who opens
        // it sees the same strip whatever their own switches say.
        $user     = $this->getUser();
        $tabOwner = $account->isOrganisation ? $account->usr : $user;

        if (true === $account->isOrganisation) {
            $tab = $tabOwner instanceof User && true === $tabOwner->categorySorting->tabs
                ? ($this->inboxTabs->resolve($tabOwner, (string) $request->query->get('tab', '')) ?? InboxTab::builtIn(MessageCategory::Primary))
                : null;
        } else {
            $tab = $user instanceof User && true === $user->accountInboxTabs
                ? $this->requestedTab($request)
                : null;
        }

        $tabbed = null !== $tab;

        // `?unread=1` is what a tab's unread count opens (#670), and the
        // toolbar's "Show all" takes it off again, as on the unified inbox.
        $unreadOnly = $this->unreadOnly($request);

        // Every tab's total, for which tabs exist, and every tab's unread, for
        // the numbers on them — one grouped read of THIS account's inbox, like
        // countTabsForUnifiedInbox() on the unified one. Not made without tabs.
        $tabCounts = $tabbed ? $this->lists()->countTabsForAccountInbox($account) : null;

        $total   = $this->lists()->countForAccountInbox($account, $tab, $unreadOnly);
        $page    = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForAccountInbox($account, $page, self::PER_PAGE, $sort, $tab, $unreadOnly);

        // Which tabs exist comes from THIS account's mail. The "new" pills and
        // the unread tint the unified inbox draws on them are not passed on
        // purpose: they are summed across every account, and the sidebar
        // controller rewrites them from that same payload, so on this page
        // they would be wrong and then overwritten with the wrong thing. The
        // unread NUMBERS are this account's own (#670) and carry no key the
        // sidebar controller patches; the strip is re-rendered with the list.
        $tabs = $this->visibleTabs(
            $tabbed && $tabOwner instanceof User ? $this->inboxTabs->allFor($tabOwner) : [],
            $tab,
            $tabCounts['threads'] ?? [],
        );

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/account.html.twig', $threads, [
            'account'     => $account,
            'tab'         => $tab,
            'tabs'        => $tabs,
            'tab_unread'  => $tabCounts['unread'] ?? [],
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    /**
     * All Mail across the reader's accounts: every conversation outside Spam
     * and the bin, archived mail included. See LabelRole::AllMail.
     *
     * Rendered whether or not its sidebar row is switched on, as Unread is:
     * a bookmark should not stop working because somebody tidied their
     * sidebar.
     */
    #[Route('/all', name: 'all')]
    public function allMail(Request $request): Response
    {
        /** @var User $user */
        $user       = $this->getUser();
        $unreadOnly = $this->unreadOnly($request);
        $total      = $this->lists()->countForUnifiedAllMail($user, $unreadOnly);
        $page       = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForUnifiedAllMail($user, $page, self::PER_PAGE, $sort, $unreadOnly);

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/unified_all_mail.html.twig', $threads, [
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    /**
     * One account's All Mail — the row under the account in the sidebar,
     * shown while the All Mail label is. Reachable either way, like the
     * unified list above.
     */
    #[Route('/account/{account}/all', name: 'account_all', requirements: ['account' => '\d+'])]
    public function accountAllMail(Account $account, Request $request): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $account);

        $unreadOnly = $this->unreadOnly($request);
        $total      = $this->lists()->countForAccountAllMail($account, $unreadOnly);
        $page       = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForAccountAllMail($account, $page, self::PER_PAGE, $sort, $unreadOnly);

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/all_mail.html.twig', $threads, [
            'account'     => $account,
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    #[Route('/starred', name: 'starred')]
    public function starred(Request $request): Response
    {
        $user       = $this->getUser();
        $unreadOnly = $this->unreadOnly($request);
        $total      = $this->lists()->countForStarred($user, $unreadOnly);
        $page       = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForStarred($user, $page, self::PER_PAGE, $sort, $unreadOnly);

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/starred.html.twig', $threads, [
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    /**
     * Every unread conversation, in one list with no category tabs.
     *
     * Rendered whether or not its sidebar row is switched on, for the reason
     * the Spam view is: a bookmark should not stop working because somebody
     * tidied their sidebar.
     */
    #[Route('/unread', name: 'unread')]
    public function unread(Request $request): Response
    {
        $user  = $this->getUser();
        $total = $this->lists()->countForUnread($user);
        $page  = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForUnread($user, $page, self::PER_PAGE, $sort);

        $this->preloadRows($threads);

        return $this->renderList($request, 'mail/unread.html.twig', $threads, [
            'page'      => $page,
            'total'     => $total,
            'per_page'  => self::PER_PAGE,
            'list_sort' => $sort,
        ]);
    }

    #[Route('/sent', name: 'sent')]
    public function sent(Request $request): Response
    {
        return $this->renderRole($request, LabelRole::Sent, 'mail/sent.html.twig');
    }

    #[Route('/drafts', name: 'drafts')]
    public function drafts(Request $request): Response
    {
        return $this->renderRole($request, LabelRole::Drafts, 'mail/drafts.html.twig');
    }

    #[Route('/trash', name: 'trash')]
    public function trash(Request $request): Response
    {
        return $this->renderRole($request, LabelRole::Trash, 'mail/trash.html.twig');
    }

    /**
     * Spam role view.
     *
     * Its sidebar entry is behind the label-settings eye toggle, like Archive's
     * — but the route is unconditional, exactly as Archive's is. Gating the
     * ROUTE on a display preference would make a bookmark stop working because
     * someone tidied their sidebar, and the folder rows under an expanded
     * account already link to this mail by label id whether the toggle is on
     * or not.
     */
    #[Route('/spam', name: 'spam')]
    public function spam(Request $request): Response
    {
        return $this->renderRole($request, LabelRole::Spam, 'mail/spam.html.twig');
    }

    /** Archive role view. */
    #[Route('/archive', name: 'archive')]
    public function archive(Request $request): Response
    {
        return $this->renderRole($request, LabelRole::Archive, 'mail/archive.html.twig');
    }

    /**
     * Snoozed role view — where conversations wait for their wake time.
     *
     * Ordered by lastMessageAt like every other list rather than by wake time,
     * which is the less obvious choice: the row shows when it comes back, so
     * sorting by it would be legible. But this list is reached to *find* a
     * conversation, and "the one from Tuesday" is how people look, not "the
     * one due third".
     */
    #[Route('/snoozed', name: 'snoozed')]
    public function snoozed(Request $request): Response
    {
        return $this->renderRole($request, LabelRole::Snoozed, 'mail/snoozed.html.twig');
    }

    /**
     * The six role views — Sent, Drafts, Trash, Spam, Archive, Snoozed — differ
     * only in which role they count and which template they hand it to.
     *
     * They were six copies of the same eight lines until the page clamp had to
     * be added to all of them, which is the usual way a fix reaches five of six
     * places. One body means the next such change lands everywhere or nowhere.
     */
    private function renderRole(Request $request, LabelRole $role, string $template): Response
    {
        $user       = $this->getUser();
        $unreadOnly = $this->unreadOnly($request);
        $total      = $this->lists()->countForRole($user, $role, $unreadOnly);
        $page       = $this->pageOrRedirect($request, $total);

        if ($page instanceof RedirectResponse) {
            return $page;
        }

        $sort    = $this->listSort($request);
        $threads = $this->lists()->findForRole($user, $role, $page, self::PER_PAGE, $sort, $unreadOnly);

        $this->preloadRows($threads);

        return $this->renderList($request, $template, $threads, [
            'page'        => $page,
            'total'       => $total,
            'per_page'    => self::PER_PAGE,
            'list_sort'   => $sort,
            'unread_only' => $unreadOnly,
        ]);
    }

    #[Route('/account/{account}/folders', name: 'account_folders', requirements: ['account' => '\d+'])]
    public function accountFolders(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $this->denyAccessUnlessGranted(MailboxVoter::READ, $account);

        // Labels materialized on this account — the per-account folder frame
        // is the one place bindings surface, since it answers "what does this
        // account actually have".
        $labels = array_values(array_filter(
            $this->labelRepository->findBoundToAccount($account),
            static fn(Label $label): bool => true === $label->isVisible,
        ));

        return $this->render('mail/_account_labels.html.twig', [
            'account' => $account,
            'labels'  => $labels,
            'frameId' => $this->folderFrameId($request, $account),
        ]);
    }

    /**
     * The id the answering frame must wear.
     *
     * The desktop rail and the mobile drawer both render the sidebar into the
     * same document, so each account's folder frame needs an id of its own —
     * and Turbo matches a frame response by the id of the frame that asked for
     * it, so the id has to come back on the reply too.
     *
     * Taken from the request rather than derived, because only the caller knows
     * which of the two it is; validated hard, because it lands in an id
     * attribute. Anything that is not this account's own frame falls back to
     * the bare name, which is the desktop one.
     */
    private function folderFrameId(Request $request, Account $account): string
    {
        $default   = 'account-folders-' . $account->id;
        $requested = (string) $request->query->get('frame', '');

        // `-shared` for the Shared mailboxes section's copy (#597).
        return in_array($requested, [$default, $default . '-drawer', $default . '-shared', $default . '-drawer-shared'], true)
            ? $requested
            : $default;
    }

    /**
     * Remembers which accounts' folder lists are open, so the sidebar can
     * render them already expanded rather than expanding them afterwards.
     *
     * `{account, expanded}` opens or closes one, leaving the others as they
     * are (#690: several can be open). `{all: true|false}` opens every one of
     * the user's accounts or closes them all, for the heading's Open all
     * button. `{account: null}` closes them all too, which is what the browser
     * suite resets with between tests. An `account` with no `expanded` opens
     * it, the shape a page loaded before the change still sends.
     *
     * Server-side rather than in localStorage, for the reason the calendar
     * pane's width is: the sidebar re-renders on every visit, and a list
     * restored by JavaScript after that render is a list the user watches
     * blink on every click.
     */
    #[Route('/sidebar/account-expanded', name: 'sidebar_account_expanded', methods: ['POST'])]
    public function sidebarAccountExpanded(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user      = $this->getUser();
        $body      = $request->toArray();
        $accountId = $body['account'] ?? null;

        if (true === is_bool($body['all'] ?? null)) {
            $user->expandedAccountIds = true === $body['all']
                ? array_map(static fn (Account $account): int => (int) $account->id, $this->accountRepository->findBy(['usr' => $user]))
                : [];
            $em->flush();

            return $this->json(['ok' => true]);
        }

        if (null === $accountId) {
            $user->expandedAccountIds = [];
            $em->flush();

            return $this->json(['ok' => true]);
        }

        // Ownership is checked even though this is only a preference: the id
        // comes back in the next render, where it decides whose folder list
        // gets read.
        $account = is_int($accountId) ? $this->accountRepository->find($accountId) : null;

        if (null !== $account && $account->usr === $user) {
            $user->setAccountExpanded((int) $account->id, false !== ($body['expanded'] ?? true));
        }

        $em->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * Remembers which sidebar sections and label trees are collapsed.
     *
     * The same shape as sidebarAccountExpanded above, and per user rather than
     * per browser for the same two reasons: the state is rendered into the
     * first paint, so nothing collapses after it is already on screen, and a
     * preference about your own nav should follow you to your other devices.
     *
     * The key is not validated against anything, and deliberately: label trees
     * are keyed by full name, so validating would mean a lookup per toggle to
     * learn nothing — an unknown key collapses nothing, because the only thing
     * that ever reads this bag is a template asking "is MY key in here?". It is
     * bounded instead, so the bag cannot be used as free storage.
     */
    #[Route('/sidebar/section-collapsed', name: 'sidebar_section_collapsed', methods: ['POST'])]
    public function sidebarSectionCollapsed(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $payload   = $request->toArray();
        $key       = $payload['key'] ?? null;
        $collapsed = $payload['collapsed'] ?? null;

        if (false === is_string($key) || '' === $key || 256 < strlen($key) || false === is_bool($collapsed)) {
            return $this->json(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        // Collapsing is always allowed; it is only the growth of the list that
        // needs a ceiling, and a user with more than this many collapsed things
        // has a nav problem this preference will not fix.
        if (true === $collapsed && 500 <= count($user->collapsedSidebarSections)) {
            return $this->json(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        $user->setSidebarSectionCollapsed($key, $collapsed);

        $em->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * Remembers how wide the sidebar is, and whether a row too long for it may
     * lean out over the mail to show itself (#699).
     *
     * One endpoint for both, because both are about the same box, but they
     * arrive from two places in two shapes: the boundary posts `width` on
     * release (ui--sidebar-split), and the switch in Settings → Layout →
     * Sidebar posts `key=peek` + `enabled` (settings--toggle). A field that is
     * absent is left as it is, so switching the peek on does not reset the
     * width. Its own token, like the reading pane's divider: the drag handle
     * posts a form body, not JSON under the shared `ajax` header.
     *
     * The width is clamped here as well as in the browser — the client's
     * bounds are a convenience for the person dragging, and a stored 40000
     * would wedge the mailbox for whoever opened it next.
     *
     * The peek answers with the sidebar re-rendered, so the sidebar beside the
     * switch starts (or stops) peeking at once: the setting is rendered onto
     * the aside, which the stream replaces.
     */
    #[Route('/sidebar/state', name: 'sidebar_state', methods: ['POST'])]
    public function sidebarState(Request $request, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $this->assertCsrf($request, 'sidebar_state');

        /** @var User $user */
        $user = $this->getUser();

        $peek = false;

        if (true === $request->request->has('width')) {
            $user->sidebarWidth = $request->request->getInt('width');
        }

        if (true === $request->request->has('key')) {
            // An unknown key is a bug in our own page, not something to store.
            // The account dots (#673) are the peek's neighbour in the Sidebar
            // card and answer the same way: with the sidebar redrawn.
            $key     = $request->request->getString('key');
            $enabled = $request->request->getBoolean('enabled');

            if ('peek' === $key) {
                $user->sidebarPeek = $enabled;
            } elseif ('accountDots' === $key) {
                $user->sidebarAccountDots = $enabled;
            } else {
                return $this->json(['ok' => false], Response::HTTP_BAD_REQUEST);
            }

            $peek = true;
        }

        $em->flush();

        if (true === $peek) {
            return new Response(
                $this->renderView('_partials/_sidebar.stream.html.twig'),
                headers: ['Content-Type' => 'text/vnd.turbo-stream.html'],
            );
        }

        return $this->json(['width' => $user->sidebarWidth, 'peek' => $user->sidebarPeek]);
    }

    /**
     * Both sidebars, as the turbo-stream that replaces them (#1142).
     *
     * For a tab whose counts answer said the sidebar's shape changed — the
     * first snooze, a label made on the phone, a mailbox shared with the
     * reader. Read-only, and answered to the asking tab alone: every tab
     * heard the same nudge and asks for itself, so publishing the markup from
     * here would redraw every tab once per tab (see LabelController::lists()).
     */
    #[Route('/sidebar/stream', name: 'sidebar_stream', methods: ['GET'])]
    public function sidebarStream(): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        return new Response(
            $this->renderView('_partials/_sidebar.stream.html.twig'),
            headers: ['Content-Type' => 'text/vnd.turbo-stream.html'],
        );
    }

    /**
     * Unread badge counts for the sidebar, keyed the same way the badges are
     * (see the unread_badge macro in _partials/_sidebar.html.twig).
     *
     * The sidebar controller polls this after a Mercure sync and patches the
     * badges in place rather than re-rendering the nav, which would drop the
     * scroll position and any collapsed tree mid-sync.
     */
    #[Route('/sidebar/counts', name: 'sidebar_counts', methods: ['GET'])]
    public function sidebarCounts(Request $request, SidebarCounts $counts, NewMailMarkers $newMail, TabIconCount $tabIconCount, LabelKinds $labelKinds, LabelGroups $labelGroups, LabelGroupCounts $groupCounts): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        // Let the browser's other requests run while this one counts. PHP
        // locks the session file for as long as a request has it open, and
        // this is the request every change sets off in every open tab: on a
        // large mailbox each click waited for a count to finish first.
        // Nothing below needs the session. Not done for whole pages, whose
        // templates open it again for flashes and CSRF tokens.
        if (true === $request->hasSession(true)) {
            $session = $request->getSession();

            // Only a session the browser already has, with somebody signed in.
            // A sign-in made in this very request (remember me) still has to
            // be stored and its cookie sent.
            if (true === $session->isStarted()
                && $session->getId() === $request->cookies->get($session->getName())
                && true === $session->has('_security_main')) {
                $session->save();
                // PHP queued this request's own session cookie when it opened
                // the session. Symfony takes it back when it closes one, which
                // it now will not: sent late, it would undo a sign-in made
                // meanwhile.
                SessionUtils::popSessionCookie($session->getName(), $session->getId());
                // Without this, Symfony's ContextListener opens the session
                // again for the response and stores the token this request
                // read at its start. Had the reader signed out meanwhile, that
                // would sign them back in.
                $request->attributes->remove('_security_firewall_run');
            }
        }

        // How far along this user's mail was when these numbers were read. A
        // tab keeps it and ignores a `mail.changed` nudge that is not newer.
        // First in the payload because it has to be read first — see
        // SidebarCounts::changeSequence().
        $payload = [
            self::COUNTS_SEQUENCE_KEY     => $counts->changeSequence(),
            // Which rows the sidebar has (#1142). A tab whose sidebar was drawn
            // with another shape asks for the sidebar again rather than
            // patching numbers onto rows that are not there.
            self::COUNTS_SHAPE_KEY        => $counts->shape(),
            'starred'                     => $counts->forStarred(),
            'unread'                      => $counts->forUnread(),
            NewMailMarkers::STARRED_KEY   => $newMail->forStarred(),
        ];

        // The collapsed LABELS heading's roll-up. Emitted whether or not the
        // section is currently collapsed, because the badge is rendered either
        // way — hidden by the disclosure rather than omitted, which is the
        // same rule every other badge here follows and the reason a collapsed
        // section's numbers do not go stale. This one while labels are listed
        // by account (#690); merged, the heading counts the rows of the
        // merged list instead, further down (#1347).
        $reader = $this->getUser();

        if (false === ($reader instanceof User && false === $reader->labelsByAccount)) {
            $payload['labels:unread'] = $counts->unreadInLabels();
        }

        // The new-mail marks ride on this same payload rather than on an
        // endpoint of their own. They are patched by the same controller on the
        // same sync event, and two requests answering one question would let
        // the badge and the mark beside it disagree for a moment about the same
        // mail. The keys are namespaced "new:" so nothing here can collide with
        // an unread key — the mark means something different and must never be
        // fed to a badge that would print it as a number.
        //
        // A category tab makes three statements, so three families go out per
        // category: its new-arrivals count ("new:category:"), the senders of
        // those arrivals ("senders:category:" — the one whose values are
        // strings, which is exactly why it has a namespace of its own), and its
        // unread count ("category:", the unprefixed namespace every other
        // unread number here already uses — "role:", "label:").
        //
        // The unread one feeds two things on the tab: the icon tint, and the
        // number printed beside the tab's name (data-tab-unread). It used to
        // feed only the tint, and the number was kept off the tabs on the
        // argument that the sidebar badge and the bold rows already say unread.
        // That held until the badge read 1 and the open tab showed nothing
        // unread: the badge could not say WHERE, and a colour nobody has had
        // explained points at nothing. The figure is the badge's own unit —
        // conversations holding unread mail — so the tabs add up to it.
        //
        // The "new:" pill stays a different statement and a different number:
        // what arrived that the reader has never been shown, not what is unread.
        //
        // None of the three for somebody with the tabs switched off: there is
        // no element on their page carrying any of these keys, and each family
        // is a grouped read of the inbox made on every sync.
        $countsUser = $this->getUser();
        $tabbed     = $countsUser instanceof User && true === $countsUser->categorySorting->tabs;

        // The tab families are counted within the unified inbox whose strip
        // is on screen (#265), which the page names in `?inbox=` — the strip
        // of "Work" must not light up for mail that arrived in "Personal".
        // None named, or one that is not the reader's: every account, which
        // is also what an account's own inbox page has always been given.
        $stripInbox    = $countsUser instanceof User && $request->query->getInt('inbox') > 0
            ? $this->unifiedInboxes->find($countsUser, $request->query->getInt('inbox'))
            : null;
        $stripAccounts = $countsUser instanceof User && null !== $stripInbox
            ? $this->unifiedInboxes->scopeOf($countsUser, $stripInbox)
            : null;

        $newMail->scopeTabsTo($stripInbox);

        // And within the workspace's accounts (#783): the strip on screen is
        // the scoped inbox's, so its numbers are too.
        if ($countsUser instanceof User) {
            $stripAccounts = $this->workspaceScope->narrow($countsUser, $stripAccounts);
        }

        $tabUnread  = $tabbed ? $this->lists()->countUnreadByCategoryForUnifiedInbox($countsUser, $stripAccounts) : [];

        // One badge and one dot per unified inbox in the sidebar, keyed by
        // its id. `role:inbox` stays below as well: the browser title counts
        // the reader's whole Inbox, whichever list it is filed in.
        // One per mailbox shared with the reader (#597): its row under Shared
        // mailboxes. Nothing is read for somebody with none.
        foreach ($countsUser instanceof User ? $this->mailboxAccess->sharedWith($countsUser) : [] as $shared) {
            $payload['shared:' . $shared['account']->id] = $counts->forSharedInbox($shared['account']);
        }

        foreach ($countsUser instanceof User ? $this->unifiedInboxes->shown($countsUser) : [] as $unified) {
            $payload['inbox:' . $unified->id]               = $counts->forInbox($unified);
            $payload[NewMailMarkers::inboxKey($unified)]    = $newMail->forInbox($unified);
        }

        // The reader's own tabs ride on the same payload as the five, under the
        // same three keys: the strip patches itself by key, and a tab drawn with
        // no matching key here is one whose dot and number never update.
        foreach ($tabbed && $countsUser instanceof User ? $this->inboxTabs->allFor($countsUser) : [] as $tab) {
            $payload[NewMailMarkers::categoryKey($tab)]        = $newMail->forTab($tab);
            $payload[NewMailMarkers::categorySendersKey($tab)] = implode(', ', $newMail->sendersForTab($tab));
            $payload['category:' . $tab->value]                = $tabUnread[$tab->value] ?? 0;
        }

        // forRoleBadge(), not forRole(): Trash and Drafts show a total rather
        // than an unread count, and this endpoint has to say the same thing the
        // server-rendered badge did or the first sync would silently change the
        // number under the user. See SidebarCounts::TOTAL_ROLES.
        foreach (LabelRole::cases() as $role) {
            $payload['role:' . $role->value]      = $counts->forRoleBadge($role);
            $payload[NewMailMarkers::roleKey($role)] = $newMail->forRole($role);
        }

        // The warning on Drafts while any draft's send has finally failed
        // (#125). Its own "unsent:" family, so a number meant for it cannot
        // be read as a badge's, nor a badge's as it. See _unsent_mark.html.twig.
        $payload['unsent:role:drafts'] = $counts->unsentDrafts();

        // The number on the browser tab icon (#662), for somebody who has it
        // on: its own key, because it need not be any badge's number. See
        // TabIconCount. Absent while it is off, which leaves the icon plain.
        if ($countsUser instanceof User && null !== ($icon = $tabIconCount->for($countsUser))) {
            $payload[TabIconCount::KEY] = $icon;
        }

        // One key per label now that the sidebar renders labels directly —
        // this used to also emit "node:<path>" keys for the merged tree.
        $labels = $counts->visibleLabels();

        foreach ($labels as $label) {
            $payload['label:' . $label->id]            = $counts->forLabel($label);
            $payload[NewMailMarkers::labelKey($label)] = $newMail->forLabel($label);
        }

        // A parent label's number while its tree is collapsed (#807): its own
        // and everything under it. Only for labels with something under them
        // in LABELS — the only ones drawn as a tree that can be collapsed.
        if ($countsUser instanceof User) {
            foreach ($labels as $label) {
                if ([] === $counts->visibleChildrenOf($label)) {
                    continue;
                }

                $treeIds = $labelKinds->treeIds($label, $countsUser);

                if (count($treeIds) > 1) {
                    $payload['labeltree:' . $label->id] = $counts->forLabelTree($label, $treeIds);
                }
            }
        }

        // The rows of the merged label list (#1347), keyed by row as the
        // sidebar draws them, and the LABELS heading over them. By account
        // (#690) there are none, and the heading keeps the number above.
        if ($countsUser instanceof User && false === $countsUser->labelsByAccount) {
            foreach ($labelGroups->flattened($countsUser) as $group) {
                $payload['labelgroup:' . $group->key] = $groupCounts->unread($countsUser, $group);

                if ([] !== $groupCounts->listedChildren($countsUser, $group)) {
                    $payload['labelgrouptree:' . $group->key] = $groupCounts->treeUnread($countsUser, $group);
                }
            }

            $payload['labels:unread'] = $groupCounts->allUnread($countsUser);
        }

        // The expanded accounts' folder rows count within their account and
        // are keyed accordingly, so they need their own entries — patched with
        // the user-wide number they would claim mail the list beside them does
        // not show. Only the expanded accounts: they are the ones on screen,
        // and each costs one grouped count.
        /** @var User $user */
        $user = $this->getUser();

        // Nobody expanded: no read at all, rather than one that asks for
        // `id IN ()` and is rendered `1=0` (#1142).
        $expanded = [] === $user->expandedAccountIds
            ? []
            : $this->accountRepository->findBy(['id' => $user->expandedAccountIds, 'usr' => $user]);

        foreach ($expanded as $account) {
            foreach ($labels as $label) {
                $payload['label:' . $label->id . ':account:' . $account->id]
                    = $counts->forLabelInAccount($label, $account);
            }
        }

        return $this->json($payload);
    }

    #[Route('/message/{id}', name: 'message', requirements: ['id' => '\d+'])]
    public function message(Message $message, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $thread = $message->thread;
        $account = $thread->account;

        $this->denyAccessUnlessGranted(MailboxVoter::READ, $account);

        // From the email list (#615): the conversation's pane over this one
        // email, with the toolbar, the reply and the way to the rest of the
        // conversation that the email deserves when it is what a row opens.
        $user = $this->getUser();

        if ($user instanceof User && false === $user->conversationView) {
            return $this->renderConversation($request, $thread, $this->messageRepository->forThreadViewOf($message), $message);
        }

        // The conversation's insight cards, drawn above the body — one indexed
        // read by thread, empty for almost every thread and cheap when it is.
        $insights = $this->insightCards($thread);

        if ($request->headers->get('X-Requested-With') === 'fetch') {
            // JS fetch — return just the message content fragment
            return $this->render('mail/_message_content.html.twig', [
                'message'  => $message,
                'insights' => $insights,
            ]);
        }

        // Direct load / refresh / bookmark — render the full mailbox page
        // with the reading pane already open
        return $this->render('mail/mailbox.html.twig', [
            'thread' => $thread,
            'account' => $account,
            'selectedMessage' => $message,
            'insights' => $insights,
        ]);
    }


    /**
     * `{id}` is constrained to digits so a non-numeric id fails to MATCH the
     * route and becomes a 404. Without it the id reaches the entity resolver,
     * which asks Postgres for a MessageThread whose bigint id is 'abc' and gets
     * back a driver-level type error — a 500 for what is only a bad link.
     */
    #[Route('/thread/{id}', name: 'thread', requirements: ['id' => '\d+'])]
    public function thread(MessageThread $thread, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_USER');

        $account = $thread->account;
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $account);

        // In conversation order — received by arrival, sent by send time — not
        // the association's receivedAt-only order, which drops this account's
        // own replies to the bottom of the thread (they have no receivedAt).
        // The last entry is then genuinely the newest message, which is what
        // the reply zone quotes and what opens expanded.
        // forThreadView(): the same list with each message's labels and parts
        // loaded alongside, so the pane does not lazy-load them one by one.
        $messages = $this->side($this->messageRepository->forThreadView($thread));

        return $this->renderConversation($request, $thread, $messages);
    }

    /**
     * The reading pane over some emails of a conversation: all of it on its
     * side of the bin (thread()), or one email opened from the email list
     * (#615), whose toolbar then acts on that email alone.
     *
     * @param list<Message> $messages
     */
    private function renderConversation(Request $request, MessageThread $thread, array $messages, ?Message $email = null): Response
    {
        // Reactions (#1151) are drawn on the message they react to, not as
        // messages of their own — and so are not the newest message either,
        // which the reply zone would otherwise quote. A reaction whose
        // message is not on screen stays an ordinary message — and so does a
        // reaction opened on its own from the email list (#615).
        $shown    = $this->reactions->of($messages)->withoutReactions($messages);
        $messages = [] === $shown ? $messages : $shown;

        $latest = [] === $messages ? null : $messages[array_key_last($messages)];

        // The allowlist and correspondent checks every message's render asks,
        // answered for the whole conversation in two reads.
        $user = $this->getUser();

        if ($user instanceof User) {
            $this->senderFacts->prime($user, $messages);
        }

        // And every sender's picture (#639), in one read per source rather
        // than a few per message header.
        $this->senderPictures->preload(array_map(static fn (Message $message): ?string => $message->fromAddress, $messages));

        // Same read as message() above, for the same card in the same place.
        $insights = $this->insightCards($thread);

        $summary = $this->storedSummary($thread, $messages);

        if ($request->headers->get('X-Requested-With') === 'fetch') {
            return $this->render('mail/_thread_content.html.twig', [
                'thread'   => $thread,
                'messages' => $messages,
                'latest'   => $latest,
                'insights' => $insights,
                'summary'  => $summary,
                'email'    => $email,
            ]);
        }

        return $this->render('mail/thread.html.twig', [
            'thread'   => $thread,
            'account'  => $thread->account,
            'messages' => $messages,
            'latest'   => $latest,
            'insights' => $insights,
            'summary'  => $summary,
            'email'    => $email,
        ]);
    }

    /**
     * The side of the conversation being looked at: its deleted messages when
     * it was opened from Trash, the others from anywhere else.
     *
     * A message moved to Trash stays in its conversation, and the conversation
     * in its other lists until all of it is deleted (#268). Opened from the
     * Inbox it showed the deleted drafts among the live mail; opened from
     * Trash, the live mail it was not listed there for. Each list now opens
     * what it listed, as the Android app does. A side with nothing on it is a
     * conversation wholly on the other — reached by a link or a search hit —
     * and is shown whole rather than empty.
     *
     * @param list<Message> $messages
     *
     * @return list<Message>
     */
    private function side(array $messages): array
    {
        $inBin = $this->bin->isOpen();
        $kept  = array_values(array_filter(
            $messages,
            fn (Message $message): bool => (MailPlacement::TRASH === $this->placement->of($message)) === $inBin,
        ));

        return [] === $kept ? $messages : $kept;
    }

    /**
     * The summary this conversation already carries, if any, and whether it
     * still describes it.
     *
     * FRESHNESS IS DERIVED HERE AND MAINTAINED NOWHERE
     * ────────────────────────────────────────────────
     * Nothing invalidates a stored summary when mail arrives, is deleted or is
     * re-threaded — there is no ingest hook, no Messenger job and no cron, and
     * that is the design rather than an omission. The transcript is rebuilt from
     * the very messages this method is about to render, hashed, and compared
     * with what the row was written from. A thread that has changed does not
     * match; a thread that was merely READ does, because marking read never
     * appears in a transcript.
     *
     * The alternative was a second copy of the freshness rule living in
     * PostIngestPipeline — which its own interface forbids ("Steps dispatch,
     * they do not work") — and two copies of one fact is what
     * Version20260828000000 refuses outright: "they would disagree exactly when
     * somebody was watching."
     *
     * THE COST, AND WHY IT IS AFFORDABLE ON EVERY THREAD OPEN
     * ──────────────────────────────────────────────────────
     * The transcript is in-memory string work over $messages, which the render
     * has already hydrated, plus one primary-key lookup. Both are skipped
     * entirely when the feature is off for this person, so an installation that
     * has never switched the AI on pays nothing at all — which is the same
     * posture AiSettings takes about being a complete mail client with none of
     * this configured.
     *
     * @param list<Message> $messages in conversation order, as rendered
     */
    private function storedSummary(MessageThread $thread, array $messages): ?StoredThreadSummary
    {
        $user = $this->getUser();

        if (false === $user instanceof User || false === $this->summariser->isAvailableFor($user)) {
            return null;
        }

        if (false === ThreadSummariser::hasEnoughToSummarise($thread)) {
            // The card refuses this thread anyway, so the lookup would be a
            // query whose answer nothing could use.
            return null;
        }

        // Built once and asked two questions. It was inlined into the hash
        // call; the card now also needs to know whether it is trimmed, and
        // building it a second time for that would be the same string computed
        // twice with nothing keeping the two in step.
        $transcript = $this->transcript->forMessages($messages);

        return $this->summaries->forThread(
            (int) $thread->id,
            $this->summariser->model(),
            $this->summariser->promptFingerprint(),
            ThreadTranscript::hash($transcript),
            ThreadTranscript::isPartial($transcript),
        );
    }
}
