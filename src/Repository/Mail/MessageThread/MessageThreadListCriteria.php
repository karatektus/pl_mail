<?php

declare(strict_types=1);

namespace App\Repository\Mail\MessageThread;

use App\Entity\Mail\InboxCategory;
use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Mail\Account;
use App\Entity\Mail\MessageThread;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The conditions a thread list and the badges counting it share: which threads
 * an account or a set of accounts holds, what is in the bin, and which tab a
 * thread belongs to.
 *
 * One place, because a badge that counts by a different rule than the list it
 * sits beside shows a number the list does not have.
 */
final class MessageThreadListCriteria
{
    /**
     * The built-in categories this reader switched off, as stored values.
     *
     * @return list<string>
     */
    public static function switchedOffBy(UserInterface $user): array
    {
        if (false === $user instanceof \App\Entity\User\User) {
            return [];
        }

        return array_map(
            static fn (MessageCategory $category): string => $category->value,
            $user->categorySorting->switchedOff(),
        );
    }

    /**
     * Which tab a grouped row belongs to: the reader's own when the thread is
     * filed in one, else the built-in category.
     *
     * One definition, because the three grouped counts and the sender hint must
     * key a tab identically or the strip's numbers and its dots describe
     * different tabs. The key is InboxTab's, which for a built-in is the value
     * it always was.
     *
     * @param list<string>     $absorbed   switched-off built-ins, counted as Primary
     * @param string|null      $providerKey the key of the row $userCategoryId
     *                                      names, when it stands for a built-in —
     *                                      read in the same query as the count,
     *                                      so no caller has to fetch it
     */
    public static function tabKeyOf(mixed $category, mixed $userCategoryId, array $absorbed = [], ?string $providerKey = null): string
    {
        $value = $category instanceof MessageCategory ? $category->value : (string) $category;

        if (null !== $userCategoryId) {
            // A ROW THAT STANDS FOR A BUILT-IN IS THAT BUILT-IN. The strip and
            // JMAP name it by its enum word, so a conversation filed through
            // the row must be counted under the same key — otherwise it lands
            // in a tab nobody draws and the strip's totals stop adding up.
            // $providerKey comes from the grouped query's own join; a row
            // without one is the reader's own tab and keys as `c<id>`.
            // AND A ROW WHOSE TAB IS SWITCHED OFF IS PRIMARY, exactly as the
            // enum branch below falls to Primary and as narrowToCategory()
            // already lists it — the list and the count have to agree, or the
            // strip says four and the tab opens five.
            if (null !== $providerKey) {
                return true === in_array($providerKey, $absorbed, true)
                    ? MessageCategory::Primary->value
                    : $providerKey;
            }

            return InboxTab::CUSTOM_PREFIX . (int) $userCategoryId;
        }

        return true === in_array($value, $absorbed, true) ? MessageCategory::Primary->value : $value;
    }

    /**
     * Fold grouped rows into tab => count.
     *
     * Added up rather than assigned: the query groups by the built-in category
     * AND the reader's tab, so one of the reader's tabs arrives as several rows
     * — one per built-in category its threads happen to have — and keeping the
     * last of them would report a fraction of the tab.
     *
     * @param iterable<array<string,mixed>> $rows
     * @param list<string>                  $absorbed switched-off built-ins, counted as Primary
     *
     * @return array<string,int>
     */
    public static function foldByTab(iterable $rows, string $countField, array $absorbed = []): array
    {
        $counts = [];

        foreach ($rows as $row) {
            // The row's own provider key, selected beside the count by every
            // grouped query, and by MailCountRepository::foldTabs().
            $key = self::tabKeyOf($row['category'], self::tabCategoryOf($row), $absorbed, $row['userProvider'] ?? null);

            $counts[$key] = ($counts[$key] ?? 0) + (int) $row[$countField];
        }

        return $counts;
    }

    /**
     * The reader's tab for a conversation filed in somebody else's custom tab
     * (#1096): mail of a shared mailbox in the reader's unified inbox wears
     * its owner's category. Under the reader's own tab of the same name when
     * they have one, else under the lowest-numbered same-named category of
     * the owners of the mailboxes they placed in an inbox — the tab
     * InboxTabs draws for it. Selected beside IDENTITY(t.userCategory) as
     * `ownCategory` and `sharedCategory`; tabCategoryOf() picks.
     *
     * Only where the query names its reader (`:user`); a query about one
     * account keeps the category as it is.
     */
    public static function selectTabCategory(QueryBuilder $qb, string $thread = 't', bool $grouped = true): void
    {
        if (null === $qb->getParameter('user')) {
            return;
        }

        $qb->leftJoin($thread . '.userCategory', 'tuc')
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
            ));

        if (true === $grouped) {
            $qb->addGroupBy('tuc.id');
        }
    }

    /** @param array<string, mixed> $row */
    public static function tabCategoryOf(array $row): mixed
    {
        return $row['ownCategory'] ?? $row['sharedCategory'] ?? $row['userCategory'] ?? null;
    }

    /** No-op when no account was asked for, so callers need no branch. */
    /**
     * The mailboxes a unified inbox reads, as a condition on the account
     * joined as $alias, with `:user` the reader: their own accounts that are
     * switched on and not hidden, and the mailboxes shared with them that they
     * put in one of their inboxes (#1000). Narrowed to one inbox's by
     * narrowToAccounts() afterwards, as before.
     *
     * One condition in the statement the inbox runs anyway, so somebody who
     * placed nothing pays a subquery over an empty table and no query.
     */
    public static function inboxReaders(string $alias = 'a'): string
    {
        return sprintf(
            '%1$s.mailEnabled = true AND ((%1$s.usr = :user AND %1$s.hidden = false) OR %1$s.id IN (%2$s))',
            $alias,
            SharedMailboxPreferenceRepository::placedDql(),
        );
    }

    /**
     * Narrow an inbox query to the accounts of one unified inbox (#265).
     *
     * Null is no narrowing — every account of the reader's, as the single
     * unified inbox always was. An empty list is an inbox with no accounts in
     * it, which lists nothing: `IN ()` is not SQL, so it is said as a
     * condition that is never true rather than left out, which would have
     * shown an empty inbox everything.
     *
     * @param list<int>|null $accountIds
     */
    public static function narrowToAccounts(QueryBuilder $qb, ?array $accountIds): void
    {
        if (null === $accountIds) {
            return;
        }

        if ([] === $accountIds) {
            $qb->andWhere('1 = 0');

            return;
        }

        $qb->andWhere('a.id IN (:inboxAccounts)')
            ->setParameter('inboxAccounts', $accountIds, ArrayParameterType::INTEGER);
    }

    public static function narrowToAccount(QueryBuilder $qb, ?Account $account): void
    {
        if (null === $account) {
            return;
        }

        $qb->andWhere('t.account = :account')->setParameter('account', $account);
    }

    /**
     * "…and it is not in the bin."
     *
     * Gmail's rule, and the one users expect: a trashed conversation shows in
     * Trash and nowhere else. plMail could not express that before, because
     * every list here filters on thread_label and a thread's labels are the
     * union of its messages' labels (ThreadLabelSynchronizer). Trashing keeps
     * whatever custom labels a message already carried — ThreadStatusUpdater
     * removes Inbox and nothing else — so a thread labelled "Receipts" and
     * then deleted still matched `findForLabel(Receipts)` and sat in the list
     * looking live. Opening it from there is how someone edits a conversation
     * they believe they threw away a month ago.
     *
     * "In the bin" means EVERY message of it is (#268). The rule used to be
     * "carries the Trash label", and the thread's labels are the union of its
     * messages' — so one deleted message took the whole conversation out of
     * the Inbox, its tab and every label list, and with it whatever arrived
     * in it afterwards. Replies arrive in such threads all the time: through
     * References/In-Reply-To onto a parent that was deleted, and through the
     * subject fallback onto a conversation binned weeks ago. That mail was in
     * the Inbox, unread, shown by the phone app and nowhere on the web.
     * A conversation deleted as a whole has every message in the bin and
     * still leaves its Receipts list, which is what the rule above is for.
     *
     * Read off MessageThread::$binned, which the database keeps (#223). It
     * used to be worked out here from the messages, a sub-query that took
     * about 170 ms on every list and badge of a 67k-thread mailbox.
     *
     * Deliberately not applied to the Trash view itself, nor to the per-account
     * Trash folder row — see the callers, each of which decides. Applying it
     * everywhere would empty the one list that is supposed to be full.
     */
    public static function excludeTrashed(QueryBuilder $qb): void
    {
        $qb->andWhere('t.binned = false');
    }
}
