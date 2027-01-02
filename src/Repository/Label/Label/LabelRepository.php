<?php

declare(strict_types=1);

namespace App\Repository\Label\Label;

use App\Repository\Label\LabelBinding\LabelBindingRepository;

use App\Domain\Enum\Mail\LabelRole;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Entity\Mail\Account;
use App\Entity\Label\Label;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Labels are user-scoped. Queries that used to narrow by account either
 * narrow by user instead, or go through LabelBinding when the caller really
 * does mean "on this account" — see LabelBindingRepository.
 *
 * @extends ServiceEntityRepository<Label>
 */
class LabelRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Label::class);
    }

    public function findOneByRoleForUser(LabelRole $role, UserInterface $user): ?Label
    {
        return $this->findOneBy(['usr' => $user, 'role' => $role]);
    }

    /**
     * Every system label this user has, in one read.
     *
     * findOneByRoleForUser() above answers for ONE role and costs a
     * `role = ? LIMIT 1` to do it, which is right for the callers that know
     * which role they mean and ask once — ThreadStatusUpdater moving a
     * conversation, MessageSendService filing a draft. It is wrong for the
     * sidebar, which asks for Inbox, Archive, Spam and Trash while rendering a
     * single page and paid one round trip per question: three of them on every
     * mail list, measured, because Spam's row is usually not drawn.
     *
     * A user has at most one label per role and there are a handful of roles,
     * so the batched form reads the same rows the single-row form would have
     * read across all those calls — the whole set is smaller than one page of
     * mail. SidebarCounts fans it out into its per-role memo, so the second
     * and third questions cost nothing.
     *
     * Ordered by id so a user who somehow carries two labels for one role gets
     * a STABLE answer out of the fan-out. findOneBy() emits no ORDER BY and
     * would hand back whichever row Postgres reached first, which is not a
     * property worth preserving.
     *
     * @return list<Label>
     */
    public function findRoleLabelsForUser(UserInterface $user): array
    {
        // `role => LabelRole::cases()` is Doctrine's own IN() — the criterion
        // is a list, so findBy renders `role IN (?, ?, …)`. Spelled this way
        // rather than as a hand-written `role IS NOT NULL` because it needs no
        // QueryBuilder and cannot drift from the enum: a role added to
        // LabelRole is in this read the day it is added.
        return $this->findBy(
            ['usr' => $user, 'role' => LabelRole::cases()],
            ['id' => 'ASC'],
        );
    }

    /**
     * Find a label by leaf name under a given parent (null parent = root
     * level). This is the uniqueness check for find-or-create.
     *
     * A null $parent needs no branch: Doctrine renders a null criterion as
     * IS NULL, which is exactly the root-level test the hand-written version
     * spelled out.
     *
     * Among a person's labels, or a shared mailbox's when $owner is the
     * mailbox (#1014): names are unique per owner and parent.
     */
    public function findOneChildByName(UserInterface|Account $owner, ?Label $parent, string $name): ?Label
    {
        return $this->findOneBy([
            self::ownerField($owner) => $owner,
            'name'                   => $name,
            'parent'                 => $parent,
        ]);
    }

    /**
     * The sibling a name would collide with — capitals ignored — or null when
     * the name is free. THE rule for a name somebody is typing, and the only
     * copy of it: Mailbox/set and the browser's label form both ask here, for
     * a new label and for a rename, and differ only in how they word the
     * refusal.
     *
     * Not the same question findOneChildByName() answers, and the two must not
     * be merged. That one is find-or-create for mail arriving from a provider,
     * where an exact match is the only safe one: a case-sensitive IMAP server
     * may really hold `work` and `Work` as two folders, and folding them would
     * file two folders' mail under one label. This one is the check in front
     * of a person, and there the rule is the strictest provider's — Gmail
     * treats `work` and `Work` as one label and answers a second with "409:
     * Label name exists or conflicts".
     *
     * That refusal arrives in ApplyGmailLabelsHandler, in a worker, long after
     * the request that made the label has answered "created" — so the label
     * existed here, could be put on mail here, and never reached Gmail, with
     * nothing on any screen to say so. Refusing at the door is the only place
     * the person who typed it can be told.
     *
     * $itself is the label being renamed, which is never in its own way: it
     * may keep its name, and it may change nothing but its capitals. Left out
     * in the query rather than compared afterwards, so a second label that IS
     * in the way is still found when the first match was the label itself.
     *
     * Roles are included on purpose: a custom "inbox" beside the Inbox is the
     * same collision with a name the provider reserves.
     *
     * LOWER() on both sides rather than ILIKE, so `%` and `_` in a name are
     * characters and not wildcards. An exact match sorts first, so a caller
     * that says which label is in the way names the one that matches character
     * for character where there is one.
     */
    public function findNameConflict(UserInterface|Account $owner, ?Label $parent, string $name, ?Label $itself = null): ?Label
    {
        $builder = $this->createQueryBuilder('label')
            ->addSelect('CASE WHEN label.name = :exact THEN 0 ELSE 1 END AS HIDDEN distance')
            ->where(sprintf('label.%s = :owner', self::ownerField($owner)))
            ->andWhere('LOWER(label.name) = :name')
            ->setParameter('owner', $owner)
            ->setParameter('name', mb_strtolower($name))
            ->setParameter('exact', $name)
            ->orderBy('distance', SortDirection::Ascending)
            ->addOrderBy('label.id', SortDirection::Ascending)
            ->setMaxResults(1);

        if (null === $parent) {
            $builder->andWhere('label.parent IS NULL');
        } else {
            $builder->andWhere('label.parent = :parent')->setParameter('parent', $parent);
        }

        // A label not yet persisted has no id and cannot be in the table.
        if (null !== $itself?->id) {
            $builder->andWhere('label.id != :itself')->setParameter('itself', $itself->id);
        }

        return $builder->getQuery()->getOneOrNullResult();
    }

    /**
     * The labels a label may be nested under, for the parent picker.
     *
     * Returns the builder rather than the results because Symfony's EntityType
     * takes a QueryBuilder — it needs to run the query itself, after the form
     * has had a chance to constrain it. The query is still written here, which
     * is the part that matters.
     *
     * Roles are excluded: a system label is not somewhere a user gets to file
     * things. Whether a candidate would create a cycle is decided in the form,
     * against the loaded objects, since the answer depends on the whole parent
     * chain and not on any one row.
     */
    public function createParentChoiceQueryBuilder(UserInterface|Account $owner): QueryBuilder
    {
        return $this->createQueryBuilder('label')
            ->where(sprintf('label.%s = :owner', self::ownerField($owner)))
            ->andWhere('label.role IS NULL')
            ->setParameter('owner', $owner)
            ->orderBy('label.name', SortDirection::Ascending);
    }

    /**
     * All labels of a user: system block first (fixed sortOrder), custom
     * labels after, alphabetically.
     *
     * QueryBuilder because the ordering is on LOWER(name), which findBy()
     * cannot express — it orders by fields, and this deliberately orders by an
     * expression so the database collation cannot produce byte-wise ordering
     * (uppercase before '[' before lowercase).
     *
     * @return Label[]
     */
    public function findForUser(UserInterface $user): array
    {
        return $this->createQueryBuilder('label')
            ->addSelect('LOWER(label.name) AS HIDDEN sortName')
            ->where('label.usr = :usr')
            ->setParameter('usr', $user)
            ->orderBy('label.sortOrder', SortDirection::Ascending)
            ->addOrderBy('sortName', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Labels in settings display order: system labels first by sortOrder,
     * then the custom label tree depth-first with each level sorted
     * case-insensitively.
     *
     * @return Label[]
     */
    public function findForUserTreeOrdered(UserInterface $user): array
    {
        return $this->treeOrder($this->findForUser($user));
    }

    /**
     * A shared mailbox's own labels (#1014), the custom tree depth-first —
     * what its members file into and what its label settings list.
     *
     * @return list<Label>
     */
    public function findForAccountTreeOrdered(Account $account): array
    {
        /** @var list<Label> $labels */
        $labels = $this->findBy(['account' => $account]);

        return array_values($this->treeOrder($labels));
    }

    /**
     * The owner's custom labels that are on this account — what becomes the
     * mailbox's when it is shared (MailboxLabels::adopt()). Parents first, so
     * a label's parent has moved before the label is looked at.
     *
     * @return list<Label>
     */
    public function findPersonalBoundToAccount(Account $account): array
    {
        /** @var list<Label> $labels */
        $labels = $this->createQueryBuilder('label')
            ->innerJoin('label.bindings', 'binding')
            ->where('binding.account = :account')
            ->andWhere('label.usr IS NOT NULL')
            ->andWhere('label.role IS NULL')
            ->setParameter('account', $account)
            ->orderBy('label.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        usort($labels, static fn (Label $a, Label $b): int => $a->depth <=> $b->depth);

        return $labels;
    }

    /**
     * The visible labels, and the system labels whether visible or not, in
     * findVisibleForUser()'s order — the one read the sidebar needs for both
     * its rows and its system rows (#1142, SidebarCounts::loadLabels()).
     *
     * @return list<Label>
     */
    public function findSidebarLabelsForUser(UserInterface $user): array
    {
        return $this->createQueryBuilder('label')
            ->addSelect('LOWER(label.name) AS HIDDEN sortName')
            ->where('label.usr = :usr')
            ->andWhere('label.isVisible = :isVisible OR label.role IS NOT NULL')
            ->setParameter('usr', $user)
            ->setParameter('isVisible', true)
            ->orderBy('label.sortOrder', SortDirection::Ascending)
            ->addOrderBy('sortName', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The custom labels one owner has — a mailbox's, or a person's that are on
     * no mailbox of their own — with their parents, so a full path needs no
     * more reads. What LabelForMailbox looks a path up in (#1347).
     *
     * @return list<Label>
     */
    public function findCustomOfOwner(User|Account $owner): array
    {
        $qb = $this->createQueryBuilder('label')
            ->addSelect('parent')
            ->leftJoin('label.parent', 'parent')
            ->where('label.role IS NULL');

        if ($owner instanceof Account) {
            $qb->andWhere('label.account = :owner');
        } else {
            $qb->andWhere('label.usr = :owner');
        }

        /** @var list<Label> $labels */
        $labels = $qb->setParameter('owner', $owner)->getQuery()->getResult();

        return $labels;
    }

    /**
     * The visible custom labels a person's merged label list is made of
     * (#1347): their own, and those of the mailboxes whose mail is in their
     * inbox — the inbox's own condition (MessageThreadListCriteria::
     * inboxReaders()), less the shared mailboxes whose labels the reader
     * switched off (SharedMailboxPreference::$showLabels). LabelGroups groups
     * them by path.
     *
     * One statement: the mailboxes are a join here rather than a list read
     * first, because the sidebar asks this on every page and the budget in
     * ThreadListQueryBudgetTest counts each read.
     *
     * Custom only: system labels are one per person and drawn as the system
     * rows. Parents are loaded with the rows, because LabelGroups reads every
     * label's full path and a lazy parent is a query per label.
     *
     * @return list<Label>
     */
    public function findCustomForLabelList(UserInterface $user): array
    {
        /** @var list<Label> $labels */
        $labels = $this->createQueryBuilder('label')
            ->addSelect('parent')
            ->leftJoin('label.parent', 'parent')
            ->leftJoin('label.account', 'a')
            ->where('label.role IS NULL')
            ->andWhere('label.isVisible = true')
            ->andWhere(sprintf(
                'label.usr = :user OR (a.mailEnabled = true AND ((a.usr = :user AND a.hidden = false) OR a.id IN (%s)))',
                SharedMailboxPreferenceRepository::placedDql('s', labels: true),
            ))
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();

        return $labels;
    }

    /**
     * Visible labels of a user — the sidebar query.
     *
     * QueryBuilder for the same reason as findForUser(): the case-insensitive
     * tiebreak is an expression, not a field.
     *
     * @return Label[]
     */
    public function findVisibleForUser(UserInterface $user): array
    {
        return $this->createQueryBuilder('label')
            ->addSelect('LOWER(label.name) AS HIDDEN sortName')
            ->where('label.usr = :usr')
            ->andWhere('label.isVisible = :isVisible')
            ->setParameter('usr', $user)
            ->setParameter('isVisible', true)
            ->orderBy('label.sortOrder', SortDirection::Ascending)
            ->addOrderBy('sortName', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Resolve a sidebar path ("Work/Invoices") to the user's custom Label at
     * that path. Candidates are narrowed by leaf name in SQL, the full parent
     * chain is verified in PHP via Label::$fullName.
     *
     * Returns at most one label now that labels are user-scoped — previously
     * this returned one per account and callers had to fan out.
     *
     * QueryBuilder because the leaf-name match is case-insensitive:
     * `LOWER(name) = :name` is an expression on the left-hand side, and
     * findBy() only ever compares a field to a value.
     */
    public function findOneByPathForUser(UserInterface $user, string $path): ?Label
    {
        $segments = array_values(array_filter(
            explode('/', $path),
            function (string $segment): bool {
                return '' !== trim($segment);
            },
        ));

        if (count($segments) === 0) {
            return null;
        }

        $leafName = end($segments);
        $fullName = implode('/', $segments);

        $candidates = $this->createQueryBuilder('label')
            ->where('label.usr = :usr')
            ->andWhere('label.isVisible = :isVisible')
            ->andWhere('label.role IS NULL')
            ->andWhere('LOWER(label.name) = :name')
            ->setParameter('usr', $user)
            ->setParameter('isVisible', true)
            ->setParameter('name', mb_strtolower($leafName))
            ->getQuery()
            ->getResult();

        foreach ($candidates as $candidate) {
            if (mb_strtolower((string) $candidate->fullName) === mb_strtolower($fullName)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The label a Gmail label id maps to on an account, via its binding.
     *
     * QueryBuilder because the criteria live on LabelBinding, not on Label:
     * findOneBy() can only filter on the entity's own fields, and there is no
     * way to state "has a binding on this account carrying this remote id"
     * without the join.
     */
    public function findOneByGmailLabelId(string $gmailLabelId, Account $account): ?Label
    {
        return $this->createQueryBuilder('label')
            ->innerJoin('label.bindings', 'binding')
            ->where('binding.account = :account')
            ->andWhere('binding.gmailLabelId = :gmailLabelId')
            ->setParameter('account', $account)
            ->setParameter('gmailLabelId', $gmailLabelId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Joined through the binding, for the reason findOneByGmailLabelId() gives. */
    public function findOneByGraphFolderId(string $graphFolderId, Account $account): ?Label
    {
        return $this->createQueryBuilder('label')
            ->innerJoin('label.bindings', 'binding')
            ->where('binding.account = :account')
            ->andWhere('binding.graphFolderId = :graphFolderId')
            ->setParameter('account', $account)
            ->setParameter('graphFolderId', $graphFolderId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Labels bound to an account, i.e. materialized there at least once.
     *
     * QueryBuilder on both counts: the filter is on the binding rather than on
     * the label, and the tiebreak is LOWER(name).
     *
     * @return list<Label>
     */
    public function findBoundToAccount(Account $account): array
    {
        return $this->createQueryBuilder('label')
            ->addSelect('LOWER(label.name) AS HIDDEN sortName')
            ->innerJoin('label.bindings', 'binding')
            ->where('binding.account = :account')
            ->setParameter('account', $account)
            ->orderBy('label.sortOrder', SortDirection::Ascending)
            ->addOrderBy('sortName', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function findOneByFullNameForUser(string $fullName, UserInterface $user): ?Label
    {
        return $this->findOneByPathForUser($user, $fullName);
    }

    /**
     * Take a label off every message and thread of ONE account, leaving the
     * other accounts' mail labelled.
     *
     * This is what un-materializing a Mailbox means: a Label is user-scoped and
     * may be bound to several accounts, so destroying the Mailbox that
     * represents it here must not make it vanish everywhere.
     *
     * Raw SQL because message_label and thread_label are join tables with no
     * entity of their own — there is nothing for Doctrine's API to address, and
     * hydrating every labelled message of an account to unlink it one at a time
     * would be a full mailbox load to perform two deletes.
     */
    public function unlabelAccountMessagesAndThreads(Account $account, Label $label): void
    {
        $connection = $this->getEntityManager()->getConnection();

        $connection->executeStatement(
            'DELETE FROM message_label ml
             USING message m
             WHERE ml.message_id = m.id
               AND ml.label_id = :labelId
               AND m.account_id = :accountId',
            ['labelId' => $label->id, 'accountId' => $account->id],
        );

        $connection->executeStatement(
            'DELETE FROM thread_label tl
             USING message_thread t
             WHERE tl.message_thread_id = t.id
               AND tl.label_id = :labelId
               AND t.account_id = :accountId',
            ['labelId' => $label->id, 'accountId' => $account->id],
        );
    }

    /**
     * Move ONE account's messages and threads from one label to another,
     * leaving the other accounts' mail where it is — for a label renamed on
     * that account alone (LabelSplitter, #690).
     *
     * Raw SQL for the reason unlabelAccountMessagesAndThreads() gives. Insert
     * then delete rather than an UPDATE of label_id: a row that already
     * carries the target would collide with its own primary key, and
     * `ON CONFLICT DO NOTHING` keeps the one it has.
     */
    public function moveAccountMessagesAndThreads(Account $account, Label $from, Label $to): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $parameters = ['from' => $from->id, 'to' => $to->id, 'accountId' => $account->id];

        $connection->executeStatement(
            'INSERT INTO message_label (message_id, label_id)
             SELECT ml.message_id, :to
               FROM message_label ml
               JOIN message m ON m.id = ml.message_id
              WHERE ml.label_id = :from
                AND m.account_id = :accountId
             ON CONFLICT DO NOTHING',
            $parameters,
        );

        $connection->executeStatement(
            'INSERT INTO thread_label (message_thread_id, label_id)
             SELECT tl.message_thread_id, :to
               FROM thread_label tl
               JOIN message_thread t ON t.id = tl.message_thread_id
              WHERE tl.label_id = :from
                AND t.account_id = :accountId
             ON CONFLICT DO NOTHING',
            $parameters,
        );

        $this->unlabelAccountMessagesAndThreads($account, $from);
    }

    /** The field a label's owner is in: a shared mailbox's, or a person's. */
    private static function ownerField(UserInterface|Account $owner): string
    {
        return $owner instanceof Account ? 'account' : 'usr';
    }

    /**
     * System labels first by sortOrder, then the custom tree depth-first with
     * each level sorted case-insensitively.
     *
     * @param Label[] $labels
     *
     * @return Label[]
     */
    private function treeOrder(array $labels): array
    {
        $system         = [];
        $customByParent = [];
        $known          = [];

        foreach ($labels as $label) {
            $known[(int) $label->id] = true;
        }

        foreach ($labels as $label) {
            if (true === $label->isSystem) {
                $system[] = $label;
                continue;
            }

            $parent = $label->parent;

            // A child whose parent was filtered out (hidden, say) would
            // otherwise vanish — hang it off the root instead.
            if (null !== $parent && false === isset($known[(int) $parent->id])) {
                $parent = null;
            }

            $parentId = null !== $parent ? (int) $parent->id : 0;

            $customByParent[$parentId][] = $label;
        }

        usort($system, function (Label $a, Label $b): int {
            return ($a->sortOrder ?? 0) <=> ($b->sortOrder ?? 0);
        });

        $ordered = $system;

        $walk = function (int $parentId) use (&$walk, &$ordered, $customByParent): void {
            $children = $customByParent[$parentId] ?? [];

            usort($children, function (Label $a, Label $b): int {
                return mb_strtolower((string) $a->name) <=> mb_strtolower((string) $b->name);
            });

            foreach ($children as $child) {
                $ordered[] = $child;
                $walk((int) $child->id);
            }
        };

        $walk(0);

        return $ordered;
    }
}
