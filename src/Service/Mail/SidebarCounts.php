<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Service\Layout\WorkspaceScope;

use App\Repository\Jmap\ChangeLog\ChangeLogRepository;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\SidebarRow;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\Mail\Mailbox;
use App\Entity\User\User;
use App\Repository\Label\LabelBinding\LabelBindingRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Message\MessageSendRepository;
use App\Repository\Mail\MessageThread\MessageThreadSnoozeRepository;
use App\Repository\Mail\Message\MessageListBadgeRepository;
use App\Repository\Mail\MessageThread\MessageThreadBadgeRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Per-request cache of sidebar counts and the user label tree.
 *
 * Labels are user-scoped, so the tree is read straight from the repository.
 * This class used to merge same-named labels across accounts into a
 * LabelTreeNode per path — reconstructing at render time the unified label the
 * data model did not have. LabelBinding made that entity real, so the merge,
 * the node DTO and the id-summing counters are gone.
 */
class SidebarCounts implements ResetInterface
{
    private ?array $roleCounts = null;
    /** @var array<string,int> role value => total, filled on demand */
    private array $roleTotals = [];
    private ?array $labelCounts = null;
    private ?int $starredCount = null;
    private ?int $unreadCount = null;
    private ?int $snoozedCount = null;
    private ?int $unsentDrafts = null;
    private ?int $labelsUnread = null;
    /** @var array<int, int> label id => unread in it and the labels under it */
    private array $treeUnread = [];
    /** @var array<string, int> a set of label ids => unread in any of them, see forLabels() */
    private array $setUnread = [];
    private ?array $userLabelTree = null;
    private ?array $visibleLabels = null;
    /** @var list<Label> the system labels, hidden ones included — see loadLabels() */
    private array $roleLabels = [];
    /** @var array<int, list<Label>> account id => its visible labels */
    private array $accountLabels = [];
    /** @var array<int, array<int,int>> account id => (label id => unread) */
    private array $accountLabelCounts = [];
    /**
     * role value => that role's label id, or null when the user has none.
     *
     * Null is a cached ANSWER, not an empty slot, which is why every read goes
     * through array_key_exists rather than ??=: a fresh install has no Archive
     * label, the sidebar asks on every render, and `??=` would re-query for it
     * each time to be told the same thing.
     *
     * Filled for EVERY role at once, in one read — see roleLabelId(). The slots
     * were filled one at a time before, which memoised correctly and still cost
     * a query per role the sidebar asked about.
     *
     * @var array<string, int|null>
     */
    private array $roleLabelIds = [];

    /**
     * role value => true when that role's label is switched off in label
     * settings. Filled by the same read as roleLabelIds.
     *
     * @var array<string, bool>
     */
    private array $hiddenRoles = [];

    /** Whether roleLabelIds has been filled — see roleLabelId(). */
    private bool $roleLabelIdsLoaded = false;

    /** See changeSequence(). */
    private ?int $changeSequence = null;

    /** @var array<int, list<Account>>|null label id => the IMAP accounts it is a folder on */
    private ?array $folderAccounts = null;

    /** @var array<int, array<int, Mailbox>> account id => (label id => its folder there) */
    private array $folders = [];

    /** @var array<int, array<int, true>> label id => (account id => it is a folder there, IMAP or Outlook) */
    private array $folderOn = [];

    /** @var array<int, array<int, true>> label id => (account id => it has a binding there that is not a folder) */
    private array $tagInUseOn = [];

    /** @var array<int, array<int, Account>> label id => (account id => the account, for every binding it has) */
    private array $boundOn = [];

    /**
     * Worker-mode hygiene - see LogAlertGlobal::reset(), the sibling whose
     * staleness was actually caught in the wild.
     */
    public function reset(): void
    {
        $this->roleCounts         = null;
        $this->roleTotals         = [];
        $this->labelCounts        = null;
        $this->starredCount       = null;
        $this->unreadCount        = null;
        $this->snoozedCount       = null;
        $this->unsentDrafts       = null;
        $this->labelsUnread       = null;
        $this->treeUnread         = [];
        $this->setUnread          = [];
        $this->userLabelTree      = null;
        $this->visibleLabels      = null;
        $this->roleLabels         = [];
        $this->accountLabels      = [];
        $this->accountLabelCounts = [];
        $this->roleLabelIds       = [];
        $this->hiddenRoles        = [];

        $this->roleLabelIdsLoaded = false;
        $this->changeSequence     = null;
        $this->folderAccounts     = null;
        $this->folders            = [];
        $this->folderOn           = [];
        $this->tagInUseOn         = [];
        $this->boundOn            = [];
        $this->inboxUnread        = null;
        $this->sharedUnread       = null;
    }

    public function __construct(
        private readonly MessageThreadBadgeRepository $messageThreadBadgeRepository,
        private readonly MessageThreadSnoozeRepository $messageThreadSnoozeRepository,
        private readonly LabelRepository         $labelRepository,
        private readonly Security                $security,
        private readonly ChangeLogRepository     $changeLog,
        private readonly MessageSendRepository $messageSendRepository,
        private readonly LabelBindingRepository  $bindings,
        private readonly UnifiedInboxes          $inboxes,
        private readonly MailLists               $lists,
        private readonly MessageListBadgeRepository $emailBadges,
        private readonly WorkspaceScope          $workspaceScope,
        private readonly MailboxAccess           $mailboxAccess,
        private readonly BadgeTallies            $tallies,
    ) {}

    /**
     * The workspace's accounts (#783): every count that spans accounts is
     * narrowed to them, so a badge agrees with the list it opens.
     *
     * @return list<int>|null
     */
    private function scope(UserInterface $user): ?array
    {
        return $user instanceof User ? $this->workspaceScope->accountIds($user) : null;
    }

    /**
     * Where the unread badges are counted: in conversations, or in emails
     * for somebody with conversation view off (#615) — the unit of the list
     * each badge opens.
     */
    private function badgeCounts(UserInterface $user): MessageThreadBadgeRepository|MessageListBadgeRepository
    {
        return $user instanceof User && false === $user->conversationView ? $this->emailBadges : $this->messageThreadBadgeRepository;
    }

    /** @var array<int, int>|null account id => conversations holding unread mail in its Inbox */
    private ?array $inboxUnread = null;

    /** @var array<int, int>|null the same for the mailboxes shared with the reader (#597) */
    private ?array $sharedUnread = null;

    /**
     * The unified inboxes the sidebar draws, in the reader's order (#265) —
     * where the one Inbox row used to be.
     *
     * @return list<UnifiedInbox>
     */
    public function inboxes(): array
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return [];
        }

        // In a workspace of some groups (#783), those groups' rows only.
        $groups = $this->workspaceScope->groupIds($user);

        return array_values(array_filter(
            $this->inboxes->shown($user),
            static fn (UnifiedInbox $inbox): bool => null === $groups || in_array((int) $inbox->id, $groups, true),
        ));
    }

    /**
     * Whether the workspace shows exactly one account group (#783): then the
     * group IS the inbox, and the sidebar draws one plain Inbox row rather
     * than a row named after the group.
     */
    public function isSingleGroup(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && 1 === \count($this->workspaceScope->groupIds($user) ?? []);
    }

    /**
     * The inbox the bare /mail/inbox opens — the reader's first that is not
     * Other, which is not always the first row drawn: Other can be moved to
     * the top.
     */
    public function firstInboxId(): ?int
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->inboxes->first($user)->id : null;
    }

    /**
     * The badge on one unified inbox: conversations holding unread mail in
     * its accounts' Inbox. The badges of every inbox add up to forRole(Inbox),
     * the number the one Inbox row showed, since a conversation belongs to
     * one account and an account to one inbox.
     */
    public function forInbox(UnifiedInbox $inbox): int
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return 0;
        }

        // Every account in it — one inbox over everything, as before #265:
        // the Inbox badge's own number, from the grouped read the other rows'
        // badges come from anyway.
        if (null === $this->inboxes->scopeOf($user, $inbox) && null === $this->scope($user)) {
            return $this->forRole(LabelRole::Inbox);
        }

        $this->inboxUnread ??= $this->badgeCounts($user)->countUnreadInboxPerAccount($user);

        $count = 0;

        $scope = $this->scope($user);

        foreach ($this->inboxes->listedIdsOf($user, $inbox) as $accountId) {
            if (null !== $scope && false === in_array($accountId, $scope, true)) {
                continue;
            }

            $count += $this->inboxUnread[$accountId] ?? 0;
        }

        return $count;
    }

    /**
     * Conversations holding unread mail in the Inbox of a mailbox shared with
     * the reader (#597), for its row under Shared mailboxes. One grouped read
     * for all of them, made only by somebody who has a shared mailbox to draw;
     * 0 for one that is not shared with them.
     */
    public function forSharedInbox(Account $account): int
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return 0;
        }

        $this->sharedUnread ??= $this->messageThreadBadgeRepository->countUnreadInboxOfAccounts(
            $this->mailboxAccess->sharedIdsFor($user),
        );

        return $this->sharedUnread[(int) $account->id] ?? 0;
    }

    /**
     * Conversations holding unread mail in the Inbox of the given accounts,
     * null for every account — NOT narrowed to the workspace on screen. For
     * the tab icon (#662, TabIconCount), which decides its own scope; the
     * per-account read forInbox() makes, so a page asking both reads once.
     *
     * @param list<int>|null $accountIds
     */
    public function unreadInInboxOf(?array $accountIds): int
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return 0;
        }

        $this->inboxUnread ??= $this->badgeCounts($user)->countUnreadInboxPerAccount($user);

        return null === $accountIds
            ? array_sum($this->inboxUnread)
            : array_sum(array_intersect_key($this->inboxUnread, array_flip($accountIds)));
    }

    /**
     * How far along this user's mail was when these counts were read: the
     * highest change sequence across their accounts.
     *
     * The sidebar carries it into the browser, with the rendered badges and
     * with every /mail/sidebar/counts answer, and a tab ignores a
     * `mail.changed` nudge that is not newer — which is what keeps the tab
     * that made a change from counting it twice. See MailChangeNotifier.
     *
     * READ BEFORE THE COUNTS IT GOES OUT WITH. The sidebar asks for it in its
     * opening tag, above every badge, and the counts endpoint puts it first in
     * its payload. Read after, a change landing between the two would be in
     * the sequence and not in the counts, and the nudge for it would be
     * ignored as already shown.
     *
     * Not asked for by the count methods themselves, which would make that
     * ordering a guarantee: they are also called where no sidebar is drawn — a
     * list-frame navigation counts the inbox tabs — and there the read would
     * be a query per navigation for a number nothing uses. What is left
     * unguarded is a page whose counts were memoised before its sidebar began
     * and a change committing in those few milliseconds; the next sync, poll
     * or write puts it right.
     */
    public function changeSequence(): int
    {
        if (null !== $this->changeSequence) {
            return $this->changeSequence;
        }

        $user = $this->security->getUser();

        return $this->changeSequence = null === $user ? 0 : $this->changeLog->latestSequenceForUser($user);
    }

    /**
     * The visible labels materialised on one account, for the folder list the
     * sidebar renders inline when that account is expanded.
     *
     * The same read MailController::accountFolders does, which still serves
     * the list when another account is expanded by hand. This exists so the
     * account that was *already* expanded is in the first paint instead of
     * being fetched after it — which is the difference between a sidebar and a
     * sidebar that blinks on every navigation.
     *
     * @return list<Label>
     */
    public function labelsForAccount(Account $account): array
    {
        return $this->accountLabels[(int) $account->id] ??= array_values(array_filter(
            $this->labelRepository->findBoundToAccount($account),
            static fn (Label $label): bool => true === $label->isVisible,
        ));
    }

    /**
     * The plain IMAP accounts on which this label is a folder — empty when it
     * is a tag only.
     *
     * For the sidebar's LABELS section, where a folder and a label otherwise
     * look exactly alike (#221): a folder is marked as one and says on which
     * account. Plain IMAP only; a Gmail label is a label, and an Exchange
     * folder is not in step 1's scope. One read for the whole tree, not one
     * per label: the bindings are a lazy collection.
     *
     * @return list<Account>
     */
    public function folderAccountsOf(Label $label): array
    {
        $this->loadFolders();

        return $this->folderAccounts[(int) $label->id] ?? [];
    }

    /**
     * The IMAP folder this label is on one plain IMAP account, or null — for
     * the rename shortcut on the account's folder rows.
     */
    public function folderOf(Label $label, Account $account): ?Mailbox
    {
        $this->loadFolders();

        return $this->folders[(int) $account->id][(int) $label->id] ?? null;
    }

    /**
     * Whether this label is a folder on this account — an IMAP folder, or an
     * Outlook folder — for the "Move to" and "Label as" pickers (LabelKinds).
     * Out of the same read as the folder marks.
     */
    public function isFolderOn(Label $label, Account $account): bool
    {
        $this->loadFolders();

        return isset($this->folderOn[(int) $label->id][(int) $account->id]);
    }

    /**
     * Whether this label is a folder on at least one of the user's accounts.
     */
    public function isFolderAnywhere(Label $label): bool
    {
        $this->loadFolders();

        return isset($this->folderOn[(int) $label->id]);
    }

    /**
     * Whether this label has been put on this account's mail as a tag: it has
     * a binding there that is not a folder (LabelResolver::usedAsTagOn(), a
     * Gmail label, an Outlook category, a JMAP mailbox).
     *
     * Not the same as LabelKinds::isTagOn(), which answers whether the label
     * COULD be used as a tag there and is what the pickers offer. This is
     * whether it IS, which is what LABELS lists for a label that is a folder
     * somewhere else (#221).
     */
    public function isTagInUseOn(Label $label, Account $account): bool
    {
        $this->loadFolders();

        return isset($this->tagInUseOn[(int) $label->id][(int) $account->id]);
    }

    /**
     * Every account this label is on — has a binding on, folder or tag — in
     * the order the bindings were read.
     *
     * For labels listed by account (#690): a label on more than one account is
     * marked as shared under each of them, because renaming or deleting it
     * there reaches the others too unless it is renamed for that account
     * alone. Out of the same one read as the folder marks.
     *
     * @return list<Account>
     */
    public function accountsOf(Label $label): array
    {
        $this->loadFolders();

        return array_values($this->boundOn[(int) $label->id] ?? []);
    }

    /**
     * Whether this label is on any account at all. A label made in plMail and
     * never used is on none, and with labels listed by account the LABELS
     * section keeps those, or they would be nowhere (LabelKinds::inLabels()).
     */
    public function isOnAnyAccount(Label $label): bool
    {
        $this->loadFolders();

        return isset($this->boundOn[(int) $label->id]);
    }

    private function loadFolders(): void
    {
        if (null !== $this->folderAccounts) {
            return;
        }

        $this->folderAccounts = [];
        $this->folders        = [];
        $this->folderOn       = [];
        $this->tagInUseOn     = [];
        $this->boundOn        = [];
        $user                 = $this->security->getUser();

        foreach (null === $user ? [] : $this->bindings->findForUser($user) as $binding) {
            $account = $binding->account;
            $label   = $binding->label;

            if (null === $account || null === $label) {
                continue;
            }

            $this->boundOn[(int) $label->id][(int) $account->id] = $account;

            if (null === $binding->mailbox && null === $binding->graphFolderId) {
                $this->tagInUseOn[(int) $label->id][(int) $account->id] = true;

                continue;
            }

            $this->folderOn[(int) $label->id][(int) $account->id] = true;

            if (null === $binding->mailbox || false === $account->isPlainImap()) {
                continue;
            }

            $this->folderAccounts[(int) $label->id][]              = $account;
            $this->folders[(int) $account->id][(int) $label->id] = $binding->mailbox;
        }
    }

    /**
     * The unread count for a label *within one account*, for the folder list
     * under that account.
     *
     * forLabel() answers across every account, which is right for the sidebar's
     * own label section — there a label means "everywhere" — and wrong under an
     * account, where clicking the row lists that account's threads alone and
     * the badge promised more than the list then showed.
     */
    public function forLabelInAccount(Label $label, Account $account): int
    {
        $accountId = (int) $account->id;

        if (false === array_key_exists($accountId, $this->accountLabelCounts)) {
            $user = $this->security->getUser();

            $this->accountLabelCounts[$accountId] = null === $user
                ? []
                : $this->badgeCounts($user)->countUnreadPerUserLabel($user, $account);
        }

        return $this->accountLabelCounts[$accountId][(int) $label->id] ?? 0;
    }

    /**
     * The roles whose badge counts everything in them rather than the unread
     * part of it.
     *
     * The badges used to mean "unread" everywhere, which reads wrong in exactly
     * two places. A bin and a drafts folder are not things you work through —
     * nobody triages Trash — so the unread number there answers a question
     * nobody asked, while looking identical to the one on Inbox that means
     * "these want you". It also made the Trash badge disagree with the list
     * under it: 188 unread against a list that said 193, two different true
     * answers to what looked like one question.
     *
     * So: everywhere else the badge is unread and wears the accent; here it is
     * the total and is styled neutrally, so the shape of it says which kind of
     * number it is before the number is read. The total is taken from the same
     * countForRole() the list header paginates with, so the two now agree by
     * construction rather than by coincidence.
     *
     * @var list<LabelRole>
     */
    public const array TOTAL_ROLES = [LabelRole::Trash, LabelRole::Drafts];

    public static function countsTotal(LabelRole $role): bool
    {
        return in_array($role, self::TOTAL_ROLES, true);
    }

    /**
     * The roles that carry no badge at all.
     *
     * Sent, and the reason is arithmetic rather than taste. countUnreadPerRole()
     * counts a THREAD towards every role the thread carries, and a thread's
     * labels are the union of its messages' (see ThreadLabelSynchronizer) — so
     * the moment you answer a conversation, the thread gains Sent while the
     * unread message in it is still the incoming one, sitting in the Inbox.
     * "Gesendet 1" was counting a mail that is not in Sent and never will be.
     * Reported as exactly that: mark one inbox thread unread, and Sent grows a
     * badge.
     *
     * Sent is the only role this can happen to. Trash and Drafts are totals
     * (below) and so are not summed this way; Archive and Spam are MOVES — the
     * message leaves Inbox to get there, so no thread holds both.
     *
     * Fixed by dropping the badge rather than by re-attributing the count,
     * because there is no number that would be right. Counting unread MESSAGES
     * carrying the Sent label would be worse, not better: nothing marks an
     * outgoing message as seen (MessageSendService sets sentAt, never seenAt),
     * so every mail you have ever sent would count as unread. And the honest
     * answer is that an unread count on Sent asks a question nobody has —
     * you have read everything you wrote, by construction. Same reasoning as
     * TOTAL_ROLES, one step further: there the badge means something else, here
     * it means nothing.
     *
     * @var list<LabelRole>
     */
    public const array SILENT_ROLES = [LabelRole::Sent];

    public static function badges(LabelRole $role): bool
    {
        return false === in_array($role, self::SILENT_ROLES, true);
    }

    /**
     * The number the badge for a role should show, whichever kind it is.
     *
     * The one place that decides, so the sidebar, the counts endpoint and the
     * browser title cannot drift apart — which is how the tab came to be stuck
     * at (4) while the sidebar said 3.
     */
    public function forRoleBadge(LabelRole $role): int
    {
        if (false === self::badges($role)) {
            return 0;
        }

        return true === self::countsTotal($role)
            ? $this->totalForRole($role)
            : $this->forRole($role);
    }

    /**
     * Everything filed under a role, unread or not — the list header's number.
     */
    public function totalForRole(LabelRole $role): int
    {
        $key = $role->value;

        if (false === array_key_exists($key, $this->roleTotals)) {
            $user = $this->security->getUser();

            $this->roleTotals[$key] = null === $user
                ? 0
                : $this->lists->for($user, $this->scope($user))->countForRole($user, $role);
        }

        return $this->roleTotals[$key];
    }

    public function forRole(LabelRole $role): int
    {
        if (null === $this->roleCounts) {
            $user = $this->security->getUser();

            if (null === $user) {
                $this->roleCounts = [];
            } else {
                // In conversations, out of the read the new-mail dots share
                // (#1142); in emails (#615), the email repository's own.
                $this->roleCounts = $this->badgeCounts($user) instanceof MessageThreadBadgeRepository
                    ? $this->tallies->roles($user)['unread']
                    : $this->emailBadges->countUnreadPerRole($user, $this->scope($user));
            }
        }

        return $this->roleCounts[$role->value] ?? 0;
    }

    public function forLabel(Label $label): int
    {
        $this->loadLabelCounts();

        return $this->labelCounts[(int) $label->id] ?? 0;
    }

    /**
     * A parent label's number while its tree is collapsed (#807): its own
     * unread mail and that of every label under it, each conversation once.
     *
     * Which labels are "under it" is the caller's to say — LabelKinds::treeIds(),
     * the same children the sidebar draws under it — because which of them
     * are listed in LABELS depends on LabelKinds, and LabelKinds depends on
     * this class.
     *
     * One query per parent label, and only for parents: a label with nothing
     * under it has no tree to collapse and keeps forLabel().
     *
     * @param non-empty-list<int> $labelIds the label and its descendants
     */
    public function forLabelTree(Label $label, array $labelIds): int
    {
        $id = (int) $label->id;

        if (false === array_key_exists($id, $this->treeUnread)) {
            $user = $this->security->getUser();

            $this->treeUnread[$id] = null === $user
                ? 0
                : $this->badgeCounts($user)->countUnreadInLabels($user, $labelIds, $this->scope($user));
        }

        return $this->treeUnread[$id];
    }

    /**
     * Unread mail wearing any of these labels, each conversation once: a
     * collapsed row of the merged label list and the rows under it, or the
     * LABELS heading over all of them (#1347). Kept per set of ids, as
     * forLabelTree() keeps its answer per label.
     *
     * Of the reader's own mailboxes, as countUnreadInLabels() has always
     * counted: a shared mailbox's mail in a merged row is in the row's own
     * number, which adds up the members' stored counts, and not in these.
     *
     * @param non-empty-list<int> $labelIds
     */
    public function forLabels(array $labelIds): int
    {
        sort($labelIds);
        $key = 'ids:' . implode(',', $labelIds);

        if (false === array_key_exists($key, $this->setUnread)) {
            $user = $this->security->getUser();

            $this->setUnread[$key] = null === $user
                ? 0
                : $this->badgeCounts($user)->countUnreadInLabels($user, $labelIds, $this->scope($user));
        }

        return $this->setUnread[$key];
    }

    /**
     * Whether the user has this sidebar section or label tree collapsed.
     *
     * Here rather than reached through `app.user` in the template because the
     * label tree is rendered by a Twig MACRO, and a macro sees only globals —
     * which is already why the counts arrive this way. It also makes the
     * anonymous case a plain `false` instead of a null dereference.
     */
    public function isCollapsed(string $key): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && $user->isSidebarSectionCollapsed($key);
    }

    /**
     * The LABELS heading's own number, shown only while that section is
     * collapsed — see MessageThreadBadgeRepository::countUnreadInUserLabels() for
     * why it is not the sum of the rows it stands in for.
     *
     * Zero, without asking, while labels are listed by account (#690). LABELS
     * then holds only labels that are on no account, and no mail carries one
     * of those: putting a label on mail binds it to that mail's account
     * (LabelResolver::usedAsTagOn()), and Version20261105170000 wrote the
     * bindings for mail tagged before that. Counted as before, the collapsed
     * heading showed every labelled unread conversation of every account
     * while the section under it held none of them.
     */
    public function unreadInLabels(): int
    {
        if (null === $this->labelsUnread) {
            $user = $this->security->getUser();

            $this->labelsUnread = null === $user || ($user instanceof User && true === $user->labelsByAccount)
                ? 0
                : $this->badgeCounts($user)->countUnreadInUserLabels($user, $this->scope($user));
        }

        return $this->labelsUnread;
    }

    /**
     * Drafts whose send finally failed — the warning on the Drafts entry
     * (#125). A count rather than a flag because the counts payload carries
     * numbers, and zero is what hides it.
     */
    public function unsentDrafts(): int
    {
        if (null === $this->unsentDrafts) {
            $user = $this->security->getUser();

            $this->unsentDrafts = $user instanceof User
                ? $this->messageSendRepository->countUnsentDraftsForUser($user)
                : 0;
        }

        return $this->unsentDrafts;
    }

    public function forStarred(): int
    {
        if (null === $this->starredCount) {
            $user = $this->security->getUser();

            if (null === $user) {
                $this->starredCount = 0;
            } else {
                $this->starredCount = $this->badgeCounts($user) instanceof MessageThreadBadgeRepository
                    ? $this->tallies->starred($user)['unread']
                    : $this->emailBadges->countUnreadForStarred($user, $this->scope($user));
            }
        }

        return $this->starredCount;
    }

    /**
     * Conversations in the Unread view — the whole list, since every row in it
     * is unread, so the badge and the pager beneath it count the same thing.
     */
    public function forUnread(): int
    {
        if (null === $this->unreadCount) {
            $user = $this->security->getUser();

            $this->unreadCount = null === $user
                ? 0
                : $this->lists->for($user, $this->scope($user))->countForUnread($user);
        }

        return $this->unreadCount;
    }

    /**
     * Visible custom labels as a root-level list; children hang off
     * Label::$children and the template recurses.
     *
     * @return Label[]
     */
    public function userLabelTree(): array
    {
        if (null === $this->userLabelTree) {
            $roots = [];

            foreach ($this->getVisibleLabels() as $label) {
                if (true === $label->isSystem || null !== $label->parent) {
                    continue;
                }

                $roots[] = $label;
            }

            usort($roots, function (Label $a, Label $b): int {
                return mb_strtolower((string) $a->name) <=> mb_strtolower((string) $b->name);
            });

            $this->userLabelTree = $roots;
        }

        return $this->userLabelTree;
    }

    /**
     * Visible children of a label, alphabetically — the template's recursion
     * step. Keeps the "hidden labels stay hidden" rule in one place.
     *
     * @return Label[]
     */
    public function visibleChildrenOf(Label $label): array
    {
        $children = [];

        // Read out of the set findVisibleForUser() already returned rather
        // than through $label->children, which is a lazy collection and
        // therefore one `SELECT … FROM label WHERE parent_id = ?` per label in
        // the tree, every page load. Not the fifty-per-page N+1 the list rows
        // had — it is per LABEL, so it grows with how organised the user is
        // rather than with how much mail they have — but it is the same shape,
        // and the answer is already in memory: the visible labels are
        // user-scoped and all of them were loaded up front. A child that is
        // not in that set is invisible, which is exactly what the filter used
        // to drop.
        foreach ($this->getVisibleLabels() as $child) {
            if ($child->parent === $label) {
                $children[] = $child;
            }
        }

        usort($children, function (Label $a, Label $b): int {
            return mb_strtolower((string) $a->name) <=> mb_strtolower((string) $b->name);
        });

        return $children;
    }

    /**
     * True when anything is currently snoozed — controls the Snoozed entry in
     * the system nav block.
     *
     * Gated rather than always shown: the label is created lazily the first
     * time something is snoozed, so on an install that has never used the
     * feature there is nothing to link to.
     */
    public function hasSnoozed(): bool
    {
        if (null === $this->snoozedCount) {
            $user = $this->security->getUser();

            $this->snoozedCount = null === $user
                ? 0
                : $this->messageThreadSnoozeRepository->countSnoozedForUser($user);
        }

        return $this->snoozedCount > 0;
    }

    /**
     * The system rows drawn directly in the nav, in the sidebar's order.
     *
     * Every row that EXISTS for this person — see isRowShown() — and is not
     * one they keep behind "More". Which side a row is on is the user's choice
     * (User::$sidebarMoreRows); whether it is there at all is not, and the two
     * are kept apart on purpose so that moving a row can never conjure one the
     * eye toggle has hidden.
     *
     * @return list<SidebarRow>
     */
    public function topRows(): array
    {
        return $this->shownRows(false);
    }

    /**
     * The rows behind the "More" disclosure — empty when there is nothing to
     * show, which is the template's cue not to draw the disclosure at all.
     *
     * @return list<SidebarRow>
     */
    public function moreRows(): array
    {
        return $this->shownRows(true);
    }

    /** @return list<SidebarRow> */
    private function shownRows(bool $behindMore): array
    {
        $user   = $this->security->getUser();
        $behind = $user instanceof User ? $user->sidebarMoreRows : SidebarRow::defaultBehindMore();

        return array_values(array_filter(
            SidebarRow::cases(),
            fn (SidebarRow $row): bool => $behindMore === in_array($row, $behind, true) && true === $this->isRowShown($row),
        ));
    }

    /**
     * Whether a system row exists for this person, wherever it is placed.
     *
     * The rules the sidebar followed row by row before the rows became a loop,
     * and deliberately the SAME for both groups: a rule that changed with the
     * placement would make "move it to the top" mean "and show it too".
     *
     *   - Starred is always there.
     *   - Spam and Unread are absent until their label is switched on.
     *   - Snoozed is absent until something is snoozed (and off if switched off).
     *   - Everything else is there until its label is switched off.
     */
    public function isRowShown(SidebarRow $row): bool
    {
        $role = $row->role();

        // Starred, the one row with no label behind it, so nothing to switch off.
        if (null === $role) {
            return true;
        }

        return match ($row) {
            SidebarRow::Unread, SidebarRow::Spam => $this->hasVisibleRole($role),
            SidebarRow::Snoozed => $this->hasSnoozed() && false === $this->isRoleHidden($role),
            default => false === $this->isRoleHidden($role),
        };
    }

    /**
     * A short fingerprint of which rows the sidebar has, as opposed to the
     * numbers on them (#1142).
     *
     * ── The gap this closes ─────────────────────────────────────────────────
     * Every change reaches every open tab as `mail.changed`, and the tab
     * re-reads /mail/sidebar/counts and patches the badges by key. That only
     * moves numbers on rows that are already drawn. Whether a row is there at
     * all was decided once, when the page was rendered, so the first snooze
     * sent `role:snoozed = 1` to a Snoozed row that did not exist, and the
     * number went nowhere until a reload. The same held for a label made on
     * the phone or found by a sync, and for a mailbox shared with the reader:
     * LabelNotifier redraws the sidebar, but only from the four places that
     * remember to call it, and a list of places is never complete — the
     * lesson MailChangeNotifier already learnt for the numbers.
     *
     * So the counts answer carries this, the sidebar is rendered with it, and
     * a tab whose copy differs asks for the sidebar again (ui--sidebar). Any
     * change to the shape, by whatever route, reaches every tab through the
     * nudge that already exists, and an ordinary change costs nothing but the
     * hash.
     *
     * ── What goes in ────────────────────────────────────────────────────────
     * What decides which rows _sidebar.html.twig draws, read from what the
     * counts request loads anyway: the system rows on top and behind More
     * (Snoozed included), All mail, the visible labels with what their rows
     * show of them, the unified inboxes and the shared mailboxes. Not the
     * folder rows of an expanded account: those are a frame of their own,
     * and a folder that appears is a new label, which is in here already.
     * A label that ends up under its account rather than in LABELS still
     * changes the hash; that costs one redraw that draws the same rows,
     * which is cheaper than reading the bindings on every counts request to
     * tell the two apart.
     *
     * Not a security boundary and not stored: twelve hex characters keep a
     * collision between two shapes of one person's sidebar out of reach.
     */
    public function shape(): string
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return '';
        }

        $labels = array_map(
            static fn (Label $label): array => [$label->id, $label->name, $label->parent?->id, $label->color, $label->sortOrder],
            $this->getVisibleLabels(),
        );

        return substr(sha1(json_encode([
            array_map(static fn (SidebarRow $row): string => $row->value, $this->topRows()),
            array_map(static fn (SidebarRow $row): string => $row->value, $this->moreRows()),
            $this->hasVisibleRole(LabelRole::AllMail),
            $labels,
            array_map(static fn (UnifiedInbox $inbox): array => [$inbox->id, $inbox->name], $this->inboxes()),
            $this->mailboxAccess->sharedIdsFor($user),
        ], JSON_THROW_ON_ERROR)), 0, 12);
    }

    /**
     * Whether the user switched this system row off in label settings — asked
     * by every row that is there by default: Inbox, Sent, Drafts, Snoozed,
     * Archive, Trash.
     *
     * Only Spam asked before, so the eye toggle hid Spam and nothing else: it
     * saved the flag for Inbox or Trash, the settings list greyed the row out,
     * and the sidebar went on drawing it.
     *
     * Deliberately not the same question as hasVisibleRole(). A role with no
     * label yet is not hidden: system labels are created lazily, so a fresh
     * install has no Inbox label to be visible, and it must not lose its Inbox
     * row for that. Only a label that exists and is switched off hides a row.
     */
    public function isRoleHidden(LabelRole $role): bool
    {
        if (false === $this->roleLabelIdsLoaded) {
            $this->loadRoleLabelIds();
        }

        return $this->hiddenRoles[$role->value] ?? false;
    }

    /**
     * Whether a system label is switched visible in the label settings — the
     * test for Spam, the one row that is absent until it is switched on.
     *
     * Written for Archive, when Archive still had that rule, and generalised
     * because Spam needed the same question asked, and the answer was that
     * nothing asked it: the eye toggle in label settings happily switched Spam
     * on — the toggle route allows system labels precisely so it can — and no
     * sidebar entry was ever looking, because the system nav is a hand-written
     * sequence of anchors rather than a loop and had no Spam arm at all. A user
     * could turn the setting on and off all day and nothing would appear.
     */
    public function hasVisibleRole(LabelRole $role): bool
    {
        foreach ($this->getVisibleLabels() as $label) {
            if ($role === $label->role) {
                return true;
            }
        }

        return false;
    }

    /**
     * The id of the user's label for a system role, or null if they have none
     * yet.
     *
     * The sidebar's system rows are hand-written anchors to routes —
     * app_mail_inbox, app_mail_archive — and a route is not a thing a
     * conversation can be moved into. Dropping a row on "Archive" has to name
     * the Archive LABEL, because that is what /status/{type}/{id}/move takes
     * and what ThreadStatusUpdater::move() dispatches on.
     *
     * Null is a real answer and the templates treat it as one: system labels
     * are created lazily, the first time something is archived or snoozed or
     * synced from a folder, so a fresh install genuinely has no Archive row to
     * point at. A row with no id renders as a plain link and takes no drops,
     * which is better than a drop that posts a zero and comes back 403.
     *
     * Not filtered by visibility, unlike hasVisibleRole() above: whether a row
     * is SHOWN is the template's question — isRoleHidden() — and it has
     * already answered it by the time it asks this one.
     *
     * ── One read for every role, not one per role ────────────────────────────
     * The memo above was already per-role and already cached its nulls, and the
     * sidebar still spent three `label … role = ? LIMIT 1` statements on every
     * mail list render — because it asks four separate questions (Inbox,
     * Archive, Spam, Trash) and a per-role memo can only spare the SECOND
     * asking of the same one. Three rather than four is simply Spam's row not
     * being drawn on most installs.
     *
     * So the first question loads all of them, and the rest are answered from
     * memory. What makes the two forms equivalent is that findRoleLabelsForUser()
     * selects exactly the union of what the N single-row reads selected: same
     * user, same column, the full set of LabelRole cases rather than one of
     * them. Roles the user has no label for are written in as explicit nulls,
     * which is the same answer `findOneByRoleForUser() ?-> id` gave and keeps
     * array_key_exists() below meaning "asked", not "found".
     */
    public function roleLabelId(LabelRole $role): ?int
    {
        if (false === $this->roleLabelIdsLoaded) {
            $this->loadRoleLabelIds();
        }

        return $this->roleLabelIds[$role->value] ?? null;
    }

    /**
     * Depth-first flattening of the visible custom label tree, for the
     * "Label as" dropdown. Indentation in the template derives from
     * label.depth.
     *
     * @return Label[]
     */
    public function flattenedUserLabels(): array
    {
        $flat = [];

        foreach ($this->userLabelTree() as $label) {
            $this->flattenInto($flat, $label);
        }

        return $flat;
    }

    // ── Private ───────────────────────────────────────────────────────────

    /**
     * Every role's label id in one read — see roleLabelId() for why.
     *
     * Every case is seeded with null BEFORE the rows are folded in, so a role
     * the user has no label for is a stored answer rather than a miss. Without
     * that seeding the `?? null` in roleLabelId() would still return the right
     * value, but nothing would record that the question had been asked — which
     * is the distinction the original per-role memo was written around, and it
     * matters again the moment somebody reintroduces a per-role fallback here.
     */
    private function loadRoleLabelIds(): void
    {
        $this->roleLabelIdsLoaded = true;

        foreach (LabelRole::cases() as $case) {
            $this->roleLabelIds[$case->value] = null;
        }

        $user = $this->security->getUser();

        if (null === $user) {
            return;
        }

        $this->loadLabels();

        $roleLabels = $this->roleLabels;

        // By id, as findRoleLabelsForUser() ordered them, for the rule below.
        usort($roleLabels, static fn (Label $a, Label $b): int => $a->id <=> $b->id);

        foreach ($roleLabels as $label) {
            $role = $label->role;

            if (null === $role) {
                continue;
            }

            // First row wins, and the read is ordered by id so "first" is a
            // fixed thing. A user with two labels for one role is not supposed
            // to exist; if one does, the sidebar should at least point at the
            // same label on every render rather than alternating.
            if (null !== $this->roleLabelIds[$role->value]) {
                continue;
            }

            $this->roleLabelIds[$role->value] = $label->id;
            $this->hiddenRoles[$role->value]  = false === $label->isVisible;
        }
    }

    private function loadLabelCounts(): void
    {
        if (null !== $this->labelCounts) {
            return;
        }

        $user = $this->security->getUser();

        if (null === $user) {
            $this->labelCounts = [];
        } else {
            $this->labelCounts = $this->badgeCounts($user) instanceof MessageThreadBadgeRepository
                ? $this->tallies->labels($user)['unread']
                : $this->emailBadges->countUnreadPerUserLabel($user, null, $this->scope($user));
        }
    }

    /**
     * @return Label[]
     */
    private function getVisibleLabels(): array
    {
        $this->loadLabels();

        return $this->visibleLabels ?? [];
    }

    /**
     * The visible labels, for the counts endpoint's label keys — the read the
     * sidebar made already rather than the same one again (#1142).
     *
     * @return Label[]
     */
    public function visibleLabels(): array
    {
        return $this->getVisibleLabels();
    }

    /**
     * The visible labels and the system ones in one read (#1142).
     *
     * They were two: findVisibleForUser() for the rows and the counts, and
     * findRoleLabelsForUser() for which system row links where and which the
     * reader switched off. The second is mostly a subset of the first — every
     * system label that is not hidden is visible — and the rest is the hidden
     * system labels, which is what LabelRepository::findSidebarLabelsForUser()
     * adds. In the visible labels' order; the system labels are re-sorted by
     * id where that order matters (loadRoleLabelIds()).
     */
    private function loadLabels(): void
    {
        if (null !== $this->visibleLabels) {
            return;
        }

        $user = $this->security->getUser();

        $labels = null === $user ? [] : $this->labelRepository->findSidebarLabelsForUser($user);

        $this->visibleLabels = array_values(array_filter($labels, static fn (Label $label): bool => true === $label->isVisible));
        $this->roleLabels    = array_values(array_filter($labels, static fn (Label $label): bool => null !== $label->role));
    }

    /**
     * @param Label[] $flat
     */
    private function flattenInto(array &$flat, Label $label): void
    {
        $flat[] = $label;

        foreach ($this->visibleChildrenOf($label) as $child) {
            $this->flattenInto($flat, $child);
        }
    }
}
