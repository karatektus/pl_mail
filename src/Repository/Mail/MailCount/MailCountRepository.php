<?php

declare(strict_types=1);

namespace App\Repository\Mail\MailCount;

use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ListLevel;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\InboxCategory;
use App\Entity\User\User;
use App\Repository\Mail\MessageThread\MessageThreadListCriteria;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The list counters, read from the numbers the database keeps (#961).
 *
 * mail_count holds, per account, how many conversations and emails each label,
 * each system role (the Inbox per tab), the custom labels together, Starred,
 * All Mail and the Unread view hold: all of them and the unread ones, with and
 * without the bin. Triggers keep it; Version20261226120000 says how, and why
 * there rather than in PHP.
 *
 * What is not stored is which accounts a reader adds up: their own accounts
 * with mail on and not hidden, the shared mailboxes they put in an inbox, a
 * workspace, one unified inbox. Those are the same conditions the lists use
 * (MessageThreadListCriteria, MailListQuery), asked of the account table, and
 * then a few rows per account are added up here. So a badge costs a read of
 * the reader's accounts and of their counter rows, whatever the size of the
 * mailbox, where it used to be a COUNT over all of it.
 *
 * Every method answers exactly what the list it stands for would count:
 * MailCountTest holds each of them to MailListQuery::count() over the same
 * list. What is left counting live, and why, is said where it is: the "new"
 * dots (they depend on the clock), a collapsed label tree (any set of labels),
 * and the conversations in Drafts (whose rule reads the drafts themselves).
 *
 * The numbers are read from mail_count_now: mail_count, plus the differences
 * written since the last fold into mail_count_delta (#1309). A change writes
 * its difference there rather than updating mail_count in place, so it holds
 * no row that another conversation's change has to wait for; fold() moves the
 * journal into mail_count every minute. The view adds both up, so a reader
 * never sees a change counted twice or not at all.
 *
 * Raw DBAL for mail_count, which has no entity: it is written by triggers
 * only, and an entity would invite a flush to write it too.
 *
 * Which accounts a reader adds up is asked once per request and kept: a page
 * asks it for every badge, and a reader's accounts do not change under the
 * page that draws them. The counter rows are never kept, because a request
 * that changes mail answers with the counts after the change.
 */
class MailCountRepository implements ResetInterface
{
    /** @var array<string, list<int>> */
    private array $accountIds = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    public function reset(): void
    {
        $this->accountIds = [];
    }

    // ── the lists' totals ────────────────────────────────────────────────

    /**
     * MailListQuery::inbox(): the Inbox of the reader's inbox mailboxes, one
     * tab of it or all of it.
     *
     * @param list<int>|null $scope      the workspace's accounts (#783)
     * @param list<int>|null $accountIds one unified inbox's accounts (#265)
     */
    public function inbox(ListLevel $level, UserInterface $user, MessageCategory|InboxTab|null $category, bool $unreadOnly, ?array $accountIds, ?array $scope): int
    {
        $rows = $this->rows($this->inboxAccountIds($user, $accountIds, $scope), 'role', LabelRole::Inbox->value);

        return $this->sumInTab($rows, $level, $category, MessageThreadListCriteria::switchedOffBy($user), $unreadOnly);
    }

    /** MailListQuery::accountInbox(): one account's Inbox, or one tab of it. */
    public function accountInbox(ListLevel $level, Account $account, MessageCategory|InboxTab|null $category, bool $unreadOnly): int
    {
        $rows     = $this->rows([(int) $account->id], 'role', LabelRole::Inbox->value);
        $absorbed = null === $account->usr ? [] : MessageThreadListCriteria::switchedOffBy($account->usr);

        return $this->sumInTab($rows, $level, $category, $absorbed, $unreadOnly);
    }

    /**
     * Every tab's total and unread count across the reader's inbox
     * mailboxes, keyed as InboxTab keys them — the tab strip.
     *
     * @param list<int>|null $accountIds one unified inbox's accounts
     * @param list<int>|null $scope      the workspace's accounts
     *
     * @return array{threads: array<string, int>, unread: array<string, int>}
     */
    public function inboxTabs(ListLevel $level, UserInterface $user, ?array $accountIds, ?array $scope): array
    {
        $rows = $this->rows($this->inboxAccountIds($user, $accountIds, $scope), 'role', LabelRole::Inbox->value);

        return $this->foldTabs($rows, $level, $user, MessageThreadListCriteria::switchedOffBy($user));
    }

    /**
     * inboxTabs() for one account. Its tab ids are its owner's, so they are
     * not mapped to a reader's (MessageThreadListCriteria::selectTabCategory()
     * does not either, for a query about one account).
     *
     * @return array{threads: array<string, int>, unread: array<string, int>}
     */
    public function accountInboxTabs(ListLevel $level, Account $account): array
    {
        $rows     = $this->rows([(int) $account->id], 'role', LabelRole::Inbox->value);
        $absorbed = null === $account->usr ? [] : MessageThreadListCriteria::switchedOffBy($account->usr);

        return $this->foldTabs($rows, $level, null, $absorbed);
    }

    /**
     * MailListQuery::role(): one system folder across the reader's accounts.
     * The bin counts what is in it; every other folder leaves that out.
     *
     * Not for conversations in Drafts, which list only a conversation whose
     * draft is still a draft (MailListQuery::onlyLiveDrafts()): that reads the
     * drafts, which no counter does, and Drafts is small enough to count.
     *
     * @param list<int>|null $scope the workspace's accounts
     */
    public function role(ListLevel $level, UserInterface $user, LabelRole $role, bool $unreadOnly, ?array $scope): int
    {
        $rows = $this->rows($this->ownedAccountIds($user, $scope), 'role', $role->value);

        return $this->sum($rows, $level, $unreadOnly, LabelRole::Trash !== $role);
    }

    /**
     * MailListQuery::label(): mail wearing a label, wherever it is bound, or
     * under one account. The bin's own label keeps what is in the bin.
     *
     * @param list<int>|null $scope the workspace's accounts; ignored when one
     *                              account is asked for, as the list does
     */
    public function label(ListLevel $level, Label $label, ?Account $account, bool $unreadOnly, ?array $scope): int
    {
        $accountIds = match (true) {
            null !== $account => [(int) $account->id],
            null !== $scope   => $scope,
            default           => null,
        };

        $rows = $this->rowsOfLabels($accountIds, [(int) $label->id]);

        return $this->sum($rows, $level, $unreadOnly, LabelRole::Trash !== $label->role);
    }

    /**
     * MailListQuery::allMail(): everything outside Spam and the bin, of one
     * account or of the reader's.
     *
     * @param list<int>|null $scope the workspace's accounts, for the reader's
     */
    public function allMail(ListLevel $level, Account|User $owner, bool $unreadOnly, ?array $scope): int
    {
        $accountIds = $owner instanceof Account ? [(int) $owner->id] : $this->ownedAccountIds($owner, $scope);

        return $this->sum($this->rows($accountIds, 'all_mail'), $level, $unreadOnly, true);
    }

    /**
     * MailListQuery::starred(): starred mail outside the bin.
     *
     * @param list<int>|null $scope the workspace's accounts
     */
    public function starred(ListLevel $level, UserInterface $user, bool $unreadOnly, ?array $scope): int
    {
        return $this->sum($this->rows($this->ownedAccountIds($user, $scope), 'starred'), $level, $unreadOnly, true);
    }

    /**
     * MailListQuery::unread(): every unread mail outside Spam, Snoozed and
     * the bin.
     *
     * @param list<int>|null $scope the workspace's accounts
     */
    public function unreadView(ListLevel $level, UserInterface $user, ?array $scope): int
    {
        return $this->sum($this->rows($this->ownedAccountIds($user, $scope), 'unread_view'), $level, true, true);
    }

    // ── the sidebar's badges ─────────────────────────────────────────────

    /**
     * Unread mail per system role, keyed by role value: conversations holding
     * unread mail or unread emails, by $level. The bin counts its own, every
     * other role leaves the bin out, and the Inbox leaves out mail held for
     * the assistant (MessageThreadBadgeRepository::excludeHeldFromInbox()).
     *
     * @param list<int>|null $accountIds the workspace's accounts
     *
     * @return array<string, int> roles with nothing unread are left out
     */
    public function unreadPerRole(ListLevel $level, UserInterface $user, ?array $accountIds): array
    {
        $counts = [];

        foreach ($this->rows($this->ownedAccountIds($user, $accountIds), 'role') as $row) {
            $role = (string) $row['role'];

            if (LabelRole::Inbox->value === $role && null === $row['category']) {
                continue;
            }

            $unread = self::value($row, $level, true, LabelRole::Trash->value !== $role);

            if (0 < $unread) {
                $counts[$role] = ($counts[$role] ?? 0) + $unread;
            }
        }

        return $counts;
    }

    /**
     * Unread mail in the Inbox of each of these accounts, held mail and the
     * bin left out: what each unified inbox's badge adds up, and each shared
     * mailbox's row.
     *
     * @param list<int> $accountIds
     *
     * @return array<int, int> account id => unread; none are left out
     */
    public function unreadInboxPerAccount(ListLevel $level, array $accountIds): array
    {
        $counts = [];

        foreach ($this->rows($accountIds, 'role', LabelRole::Inbox->value) as $row) {
            if (null === $row['category']) {
                continue;
            }

            $accountId          = (int) $row['account_id'];
            $counts[$accountId] = ($counts[$accountId] ?? 0) + self::value($row, $level, true, true);
        }

        return array_filter($counts, static fn (int $count): bool => 0 < $count);
    }

    /**
     * Unread mail per custom label outside the bin, keyed by label id, across
     * the reader's accounts or under one of them.
     *
     * @param list<int>|null $accountIds the workspace's accounts, when no
     *                                   account is named
     *
     * @return array<int, int>
     */
    public function unreadPerUserLabel(ListLevel $level, UserInterface $user, ?Account $account, ?array $accountIds): array
    {
        $ids = null === $account ? $this->ownedAccountIds($user, $accountIds) : $this->ownedAccountIds($user, [(int) $account->id]);

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.* FROM mail_count_now c JOIN label l ON l.id = c.label_id'
            . ' WHERE c.bucket = :bucket AND l.role IS NULL AND c.account_id IN (:accounts)',
            ['bucket' => 'label', 'accounts' => $ids],
            ['accounts' => ArrayParameterType::INTEGER],
        );

        $counts = [];

        foreach ($rows as $row) {
            $unread = self::value($row, $level, true, true);

            if (0 < $unread) {
                $labelId          = (int) $row['label_id'];
                $counts[$labelId] = ($counts[$labelId] ?? 0) + $unread;
            }
        }

        return $counts;
    }

    /**
     * Unread mail wearing at least one custom label, outside the bin: the
     * collapsed LABELS heading. A bucket of its own, because the labels'
     * numbers cannot be added up — one conversation may wear three.
     *
     * @param list<int>|null $accountIds the workspace's accounts
     */
    public function unreadInUserLabels(ListLevel $level, UserInterface $user, ?array $accountIds): int
    {
        return $this->sum($this->rows($this->ownedAccountIds($user, $accountIds), 'labelled'), $level, true, true);
    }

    /**
     * Unread starred mail, the bin INCLUDED: the Starred badge has always
     * counted a starred conversation in the bin, unlike the list
     * (MessageThreadBadgeRepository::countUnreadAndNewForStarred()).
     *
     * @param list<int>|null $accountIds the workspace's accounts
     */
    public function unreadStarred(ListLevel $level, UserInterface $user, ?array $accountIds): int
    {
        return $this->sum($this->rows($this->ownedAccountIds($user, $accountIds), 'starred'), $level, true, false);
    }

    // ── JMAP ─────────────────────────────────────────────────────────────

    /**
     * Mail per label of one account, for the four counts RFC 8621 puts on a
     * Mailbox: what Email/query lists in it. Every label but the bin's own
     * leaves out what is in the bin (#1329), as its web list and its
     * EmailMapper mailboxIds do.
     *
     * @param list<int>|null $labelIds null = every label
     *
     * @return array<int, array{total: int, unread: int}> label id => counts
     */
    public function perLabelOfAccount(ListLevel $level, int $accountId, ?array $labelIds): array
    {
        if ([] === $labelIds) {
            return [];
        }

        $counts = [];
        $rows   = $this->rowsOfLabels([$accountId], $labelIds);
        $bins   = $this->trashLabelIds(array_map(static fn (array $row): int => (int) $row['label_id'], $rows));

        foreach ($rows as $row) {
            $live  = false === isset($bins[(int) $row['label_id']]);
            $total = self::value($row, $level, false, $live);

            // A row holds both levels: emails of a label that are in no
            // conversation yet leave its conversation numbers at zero, which
            // is no count rather than a count of nothing.
            if (0 === $total) {
                continue;
            }

            $counts[(int) $row['label_id']] = [
                'total'  => $total,
                'unread' => self::value($row, $level, true, $live),
            ];
        }

        return $counts;
    }

    /**
     * Which of these labels are a bin.
     *
     * @param list<int> $labelIds
     *
     * @return array<int, true> label id => true
     */
    private function trashLabelIds(array $labelIds): array
    {
        if ([] === $labelIds) {
            return [];
        }

        $ids = $this->connection()->fetchFirstColumn(
            'SELECT id FROM label WHERE role = :trash AND id IN (:labels)',
            ['trash' => LabelRole::Trash->value, 'labels' => array_values(array_unique($labelIds))],
            ['labels' => ArrayParameterType::INTEGER],
        );

        return array_fill_keys(array_map(intval(...), $ids), true);
    }

    // ── repair ───────────────────────────────────────────────────────────

    /**
     * Count one account, or every one, again from nothing: forget what the
     * conversations and emails recorded, and record it anew. What
     * app:mail:recount runs, for a counter that disagrees with its list.
     * Exact whatever was there before, since a recount from an empty state
     * adds everything once.
     *
     * The conversations' own numbers first — labels, unread count, activity,
     * the bin — since the counts are taken from them, and a conversation
     * whose numbers went wrong before #1309 is only put right otherwise when
     * it next changes.
     *
     * In one transaction, so the badges never show the account half counted.
     * The account's conversations are locked first, as every change to them
     * locks them (Version20261227120000): a change still open would otherwise
     * add its difference to a count that already includes it. The journal is
     * folded at the end, so the account's numbers leave the recount as rows of
     * mail_count.
     */
    public function recount(?int $accountId): void
    {
        $connection = $this->connection();
        $where      = null === $accountId ? '' : ' WHERE account_id = :account';
        $parameters = null === $accountId ? [] : ['account' => $accountId];

        $connection->transactional(static function () use ($connection, $where, $parameters): void {
            $connection->executeQuery('SELECT plmail_lock_threads(ARRAY(SELECT id FROM message_thread' . $where . '))', $parameters);
            $connection->executeQuery('SELECT plmail_refresh_threads(ARRAY(SELECT id FROM message_thread' . $where . '))', $parameters);
            $connection->executeStatement('DELETE FROM mail_count' . $where, $parameters);
            $connection->executeStatement('DELETE FROM mail_count_delta' . $where, $parameters);
            $connection->executeStatement('DELETE FROM thread_count_state' . $where, $parameters);
            $connection->executeStatement('DELETE FROM message_count_state' . $where, $parameters);
            $connection->executeQuery('SELECT plmail_refresh_thread_counts(ARRAY(SELECT id FROM message_thread' . $where . '))', $parameters);
            $connection->executeQuery('SELECT plmail_refresh_message_counts(ARRAY(SELECT id FROM message' . $where . '))', $parameters);
            $connection->executeQuery('SELECT plmail_fold_mail_count()');
        });
    }

    /**
     * Move the committed differences of mail_count_delta into mail_count, and
     * say how many counter rows that touched. What app:mail:fold-counts runs
     * every minute.
     *
     * Only keeps the journal short: the readers add it up either way, so a
     * fold that does not run leaves every number right and the reads a little
     * slower. Two at once are safe, since each takes only the rows it can see
     * and the second waits for the first's.
     */
    public function fold(): int
    {
        return (int) $this->connection()->fetchOne('SELECT plmail_fold_mail_count()');
    }

    // ── which accounts a reader adds up ──────────────────────────────────

    /**
     * The reader's own accounts with mail on and not hidden: every unified
     * list but the Inbox (MailListQuery::ownedBy()).
     *
     * @param list<int>|null $scope narrowed to these, null = no narrowing
     *
     * @return list<int>
     */
    public function ownedAccountIds(UserInterface $user, ?array $scope): array
    {
        if ([] === $scope) {
            return [];
        }

        return $this->accountIds[self::memoKey('owned', $user, $scope)] ??= $this->findOwnedAccountIds($user, $scope);
    }

    /**
     * @param list<int>|null $scope
     *
     * @return list<int>
     */
    private function findOwnedAccountIds(UserInterface $user, ?array $scope): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('a.id')
            ->from(Account::class, 'a')
            ->where('a.usr = :user')
            ->andWhere('a.mailEnabled = true AND a.hidden = false')
            ->setParameter('user', $user);

        if (null !== $scope) {
            $qb->andWhere('a.id IN (:scope)')->setParameter('scope', $scope, ArrayParameterType::INTEGER);
        }

        return array_map('intval', $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * The mailboxes the reader's Inbox reads: their own as above, and the
     * shared ones they put in an inbox (MessageThreadListCriteria::inboxReaders()).
     *
     * @param list<int>|null $accountIds one unified inbox's accounts
     * @param list<int>|null $scope      the workspace's accounts
     *
     * @return list<int>
     */
    public function inboxAccountIds(UserInterface $user, ?array $accountIds, ?array $scope): array
    {
        if ([] === $accountIds || [] === $scope) {
            return [];
        }

        return $this->accountIds[self::memoKey('inbox', $user, $accountIds, $scope)] ??= $this->findInboxAccountIds($user, $accountIds, $scope);
    }

    /**
     * @param list<int>|null $accountIds
     * @param list<int>|null $scope
     *
     * @return list<int>
     */
    private function findInboxAccountIds(UserInterface $user, ?array $accountIds, ?array $scope): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('a.id')
            ->from(Account::class, 'a')
            ->where(MessageThreadListCriteria::inboxReaders())
            ->setParameter('user', $user);

        if (null !== $accountIds) {
            $qb->andWhere('a.id IN (:inboxAccounts)')->setParameter('inboxAccounts', $accountIds, ArrayParameterType::INTEGER);
        }

        if (null !== $scope) {
            $qb->andWhere('a.id IN (:scope)')->setParameter('scope', $scope, ArrayParameterType::INTEGER);
        }

        return array_map('intval', $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * Those of these accounts that have mail switched on, for the Inbox rows
     * of shared mailboxes, which leave a switched-off mailbox out and do not
     * ask its owner's `hidden`, which is not the reader's choice.
     *
     * @param list<int> $accountIds
     *
     * @return list<int>
     */
    public function mailEnabledAmong(array $accountIds): array
    {
        if ([] === $accountIds) {
            return [];
        }

        return array_map('intval', $this->em->createQueryBuilder()
            ->select('a.id')
            ->from(Account::class, 'a')
            ->where('a.id IN (:ids)')
            ->andWhere('a.mailEnabled = true')
            ->setParameter('ids', $accountIds, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /** @param list<int>|null ...$lists */
    private static function memoKey(string $kind, UserInterface $user, ?array ...$lists): string
    {
        return sprintf('%s|%s|%s', $kind, $user->getUserIdentifier(), json_encode($lists, JSON_THROW_ON_ERROR));
    }

    // ── private ──────────────────────────────────────────────────────────

    /**
     * The counter rows of these accounts in one bucket, or of one role.
     *
     * @param list<int> $accountIds
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $accountIds, string $bucket, ?string $role = null): array
    {
        if ([] === $accountIds) {
            return [];
        }

        $sql        = 'SELECT * FROM mail_count_now WHERE bucket = :bucket AND account_id IN (:accounts)';
        $parameters = ['bucket' => $bucket, 'accounts' => $accountIds];

        if (null !== $role) {
            $sql                .= ' AND role = :role';
            $parameters['role'] = $role;
        }

        return $this->connection()->fetchAllAssociative($sql, $parameters, ['accounts' => ArrayParameterType::INTEGER]);
    }

    /**
     * The label rows of these labels, under these accounts or all of them.
     *
     * @param list<int>|null $accountIds null = every account
     * @param list<int>|null $labelIds   null = every label
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOfLabels(?array $accountIds, ?array $labelIds): array
    {
        if ([] === $accountIds || [] === $labelIds) {
            return [];
        }

        $sql        = "SELECT * FROM mail_count_now WHERE bucket = 'label'";
        $parameters = [];
        $types      = [];

        if (null !== $accountIds) {
            $sql                    .= ' AND account_id IN (:accounts)';
            $parameters['accounts'] = $accountIds;
            $types['accounts']      = ArrayParameterType::INTEGER;
        }

        if (null !== $labelIds) {
            $sql                  .= ' AND label_id IN (:labels)';
            $parameters['labels'] = $labelIds;
            $types['labels']      = ArrayParameterType::INTEGER;
        }

        return $this->connection()->fetchAllAssociative($sql, $parameters, $types);
    }

    /** @param list<array<string, mixed>> $rows */
    private function sum(array $rows, ListLevel $level, bool $unread, bool $live): int
    {
        $total = 0;

        foreach ($rows as $row) {
            $total += self::value($row, $level, $unread, $live);
        }

        return $total;
    }

    /**
     * One number off a row: conversations or emails, all or unread, with the
     * bin or without.
     *
     * @param array<string, mixed> $row
     */
    private static function value(array $row, ListLevel $level, bool $unread, bool $live): int
    {
        $grain = ListLevel::Conversation === $level ? 'threads' : 'emails';

        return (int) $row[sprintf('%s%s%s', true === $live ? 'live_' : '', true === $unread ? 'unread_' : '', $grain)];
    }

    /**
     * The Inbox rows added up for one tab, or all of them for null —
     * MailListQuery::narrowToCategory() over rows instead of conversations.
     * A custom tab is matched by name, so a shared mailbox's mail filed in
     * its owner's tab of that name counts too (#1096); a built-in tab is the
     * rows with no custom tab and that category, Primary taking the
     * categories the reader switched off.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $absorbed
     */
    private function sumInTab(array $rows, ListLevel $level, MessageCategory|InboxTab|null $category, array $absorbed, bool $unreadOnly): int
    {
        if (null === $category) {
            return $this->sum($rows, $level, $unreadOnly, true);
        }

        $tab = $category instanceof MessageCategory ? InboxTab::builtIn($category) : $category;

        if (true === $tab->isCustom()) {
            $ids  = $this->categoryIdsNamed((string) $tab->name);
            $rows = array_filter($rows, static fn (array $row): bool => null !== $row['user_category_id'] && true === in_array((int) $row['user_category_id'], $ids, true));

            return $this->sum($rows, $level, $unreadOnly, true);
        }

        $categories = [$tab->builtIn?->value];

        if (MessageCategory::Primary === $tab->builtIn) {
            $categories = [MessageCategory::Primary->value, ...$absorbed];
        }

        // Mail filed into the row that stands for a built-in is in that
        // built-in, as MailListQuery::narrowToCategory() lists it.
        $providers = $this->providerKeysOf($rows);

        $rows = array_filter($rows, static fn (array $row): bool => null === $row['user_category_id']
            ? true === in_array($row['category'], $categories, true)
            : true === in_array($providers[(int) $row['user_category_id']] ?? null, $categories, true));

        return $this->sum($rows, $level, $unreadOnly, true);
    }

    /**
     * Fold Inbox rows into tab => count, as MessageThreadListCriteria::foldByTab()
     * folds grouped conversations: a custom tab of somebody else's under the
     * reader's tab of that name, or the shared one the strip draws for it
     * (selectTabCategory()). Held mail, which has no category, comes out
     * under the empty key, as it does from the grouped conversations.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $absorbed
     *
     * @return array{threads: array<string, int>, unread: array<string, int>}
     */
    private function foldTabs(array $rows, ListLevel $level, ?UserInterface $reader, array $absorbed): array
    {
        $mapped = null === $reader ? [] : $this->readerCategoriesOf(
            $reader,
            array_values(array_unique(array_map('intval', array_filter(array_column($rows, 'user_category_id'))))),
        );

        $providers = $this->providerKeysOf($rows);

        $folded = array_map(static fn (array $row): array => [
            'category'     => $row['category'],
            'userCategory' => null === $row['user_category_id'] ? null : ($mapped[(int) $row['user_category_id']] ?? (int) $row['user_category_id']),
            'userProvider' => null === $row['user_category_id'] ? null : ($providers[(int) $row['user_category_id']] ?? null),
            'threadCount'  => self::value($row, $level, false, true),
            'unreadCount'  => self::value($row, $level, true, true),
        ], $rows);

        return [
            'threads' => array_filter(MessageThreadListCriteria::foldByTab($folded, 'threadCount', $absorbed), static fn (int $count): bool => $count > 0),
            'unread'  => array_filter(MessageThreadListCriteria::foldByTab($folded, 'unreadCount', $absorbed), static fn (int $count): bool => $count > 0),
        ];
    }

    /**
     * Each of these custom tabs as the reader sees it: their own tab of the
     * same name, else the lowest-numbered one of that name among the owners
     * of the mailboxes they put in an inbox, else itself. The rule of
     * MessageThreadListCriteria::selectTabCategory(), per tab instead of per
     * grouped row.
     *
     * @param list<int> $categoryIds
     *
     * @return array<int, int>
     */
    private function readerCategoriesOf(UserInterface $reader, array $categoryIds): array
    {
        if ([] === $categoryIds) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select('tuc.id AS id')
            ->from(InboxCategory::class, 'tuc')
            ->where('tuc.id IN (:ids)')
            ->setParameter('ids', $categoryIds, ArrayParameterType::INTEGER)
            ->setParameter('user', $reader)
            ->addSelect(sprintf(
                '(SELECT MIN(toc.id) FROM %s toc WHERE toc.usr = :user AND LOWER(toc.name) = LOWER(tuc.name)) AS ownCategory',
                InboxCategory::class,
            ))
            ->addSelect(sprintf(
                '(SELECT MIN(tsc.id) FROM %1$s tsc WHERE LOWER(tsc.name) = LOWER(tuc.name)'
                . ' AND tsc.usr IN (SELECT IDENTITY(tpa.usr) FROM %2$s tpa WHERE tpa.id IN (%3$s))) AS sharedCategory',
                InboxCategory::class,
                Account::class,
                SharedMailboxPreferenceRepository::placedDql('tq'),
            ))
            ->getQuery()
            ->getArrayResult();

        $mapped = [];

        foreach ($rows as $row) {
            $mapped[(int) $row['id']] = (int) ($row['ownCategory'] ?? $row['sharedCategory'] ?? $row['id']);
        }

        return $mapped;
    }

    /**
     * The built-in each of these rows' tabs stands for, keyed by tab id: the
     * rows that are a built-in's own tab row (InboxCategory::$providerKey).
     * A reader's own tab has none and is left out.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, string>
     */
    private function providerKeysOf(array $rows): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter(array_column($rows, 'user_category_id')))));

        if ([] === $ids) {
            return [];
        }

        $keys = [];

        foreach ($this->em->createQueryBuilder()
            ->select('c.id AS id', 'c.providerKey AS providerKey')
            ->from(InboxCategory::class, 'c')
            ->where('c.id IN (:ids)')
            ->andWhere('c.providerKey IS NOT NULL')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->getQuery()
            ->getArrayResult() as $row) {
            $keys[(int) $row['id']] = (string) $row['providerKey'];
        }

        return $keys;
    }

    /** @return list<int> every custom tab of this name, whoever made it */
    private function categoryIdsNamed(string $name): array
    {
        return array_map('intval', $this->em->createQueryBuilder()
            ->select('c.id')
            ->from(InboxCategory::class, 'c')
            ->where('LOWER(c.name) = LOWER(:name)')
            ->setParameter('name', $name)
            ->getQuery()
            ->getSingleColumnResult());
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->em->getConnection();
    }
}
