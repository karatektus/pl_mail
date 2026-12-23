<?php

declare(strict_types=1);

namespace App\Repository\Mail\AccountAccess;

use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\Group;
use App\Entity\User\GroupMember;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<AccountAccess>
 */
class AccountAccessRepository extends ServiceEntityRepository
{
    /**
     * The ids of the mailboxes shared with `:userId` (#597), as SQL for a
     * statement written in SQL — the search's. The same rows findAllReachingOrOwned()
     * reads: their own or their groups', never their own mailbox, and while
     * team features are off only a person's own shares (#1094). A subquery rather than ids read first, so
     * searching costs no query more for having shares.
     *
     * Without the ones the person hid (#1000), unless an administrator made
     * the mailbox always visible to them: SharedMailboxPreferences' reading.
     */
    public const string SHARED_ACCOUNT_IDS_SQL = 'SELECT x.account_id FROM account_access x'
        . ' JOIN account o ON o.id = x.account_id'
        . ' WHERE o.usr_id <> :userId'
        . ' AND (o.managed = false OR EXISTS (SELECT 1 FROM instance_features f WHERE f.team_features = true))'
        . ' AND (x.usr_id = :userId OR EXISTS (SELECT 1 FROM user_group_member gm WHERE gm.grp_id = x.grp_id AND gm.usr_id = :userId))'
        . ' AND (NOT EXISTS (SELECT 1 FROM shared_mailbox_preference hp WHERE hp.account_id = x.account_id AND hp.usr_id = :userId AND hp.hidden = true)'
        . ' OR EXISTS (SELECT 1 FROM account_access v WHERE v.account_id = x.account_id AND v.always_visible = true'
        . ' AND (v.usr_id = :userId OR EXISTS (SELECT 1 FROM user_group_member vm WHERE vm.grp_id = v.grp_id AND vm.usr_id = :userId))))';

    /**
     * Whether row `x` counts: every row while team features are on, and
     * while they are off only those on a mailbox that is its owner's own
     * (#1094). An administrator shares managed mailboxes and a person shares
     * their own, so the account's flag says which kind of share a row is:
     * team features pause the administrators' and never a person's.
     */
    private const string LIVE = '(EXISTS (SELECT f.id FROM App\\Entity\\System\\InstanceFeatures f WHERE f.teamFeatures = true)'
        . ' OR EXISTS (SELECT la.id FROM App\\Entity\\Mail\\Account la WHERE la.id = IDENTITY(x.account) AND la.managed = false))';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountAccess::class);
    }

    /**
     * Every row of one mailbox, people first, then groups, each by name.
     *
     * @return list<AccountAccess>
     */
    public function findForAccount(Account $account): array
    {
        /** @var list<AccountAccess> $rows */
        $rows = $this->createQueryBuilder('x')
            ->leftJoin('x.usr', 'u')->addSelect('u')
            ->leftJoin('x.grp', 'g')->addSelect('g')
            ->where('x.account = :account')
            ->setParameter('account', $account)
            ->getQuery()
            ->getResult();

        usort($rows, static fn (AccountAccess $a, AccountAccess $b): int => [null === $a->usr, mb_strtolower($a->usr->email ?? $a->grp->name ?? '')]
            <=> [null === $b->usr, mb_strtolower($b->usr->email ?? $b->grp->name ?? '')]);

        return $rows;
    }

    /**
     * Every row of one mailbox with the person each reaches — a person's own
     * row once, a group's once per member — while team features are on. Who
     * may send from it is added up from these (#1051), in one read however
     * many groups there are.
     *
     * @return list<array{row: AccountAccess, member: int}>
     */
    public function findWithMembers(Account $account): array
    {
        $direct = $this->createQueryBuilder('x')
            ->addSelect('IDENTITY(x.usr) AS member')
            ->where('x.usr IS NOT NULL');

        $grouped = $this->createQueryBuilder('x')
            ->addSelect('IDENTITY(m.usr) AS member')
            ->join(GroupMember::class, 'm', 'ON', 'm.group = x.grp');

        $rows = [];

        foreach ([$direct, $grouped] as $qb) {
            $qb->andWhere('x.account = :account')
                ->andWhere(self::LIVE)
                ->setParameter('account', $account);

            /** @var list<array{0: AccountAccess, member: int|string}> $result */
            $result = $qb->getQuery()->getResult();

            foreach ($result as $entry) {
                $rows[] = ['row' => $entry[0], 'member' => (int) $entry['member']];
            }
        }

        return $rows;
    }

    /**
     * The rows that reach one person on one mailbox: their own and their
     * groups'. None while team features are off, but for a person's own shares (#1094).
     *
     * @return list<AccountAccess>
     */
    public function findReaching(Account $account, User $user): array
    {
        $qb = $this->createQueryBuilder('x')
            ->where('x.account = :account')
            ->setParameter('account', $account);

        $this->reaching($qb, $user);

        /** @var list<AccountAccess> */
        return $qb->getQuery()->getResult();
    }

    /**
     * The rows that reach one person on any mailbox other than their own, with
     * the account, for the list of what is shared with them — and every row on
     * the mailboxes they own, which say which of those are shared (#980). The
     * caller tells the two apart by the account's owner. None while team
     * features are off, but for a person's own shares (#1094).
     *
     * One statement whatever the person's groups: the sidebar asks on every
     * page, so the team switch and the group membership are folded in rather
     * than read first, and the owner's rows ride along rather than costing a
     * read of their own.
     *
     * @return list<AccountAccess>
     */
    public function findAllReachingOrOwned(User $user): array
    {
        /** @var list<AccountAccess> */
        return $this->createQueryBuilder('x')
            ->join('x.account', 'a')->addSelect('a')
            ->where(self::LIVE)
            ->andWhere(sprintf(
                'a.usr = :user OR x.usr = :user OR EXISTS (SELECT m.id FROM %s m WHERE m.group = x.grp AND m.usr = :user)',
                GroupMember::class,
            ))
            ->setParameter('user', $user)
            ->orderBy('a.sortOrder', SortDirection::Ascending)
            ->addOrderBy('a.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Every row with its mailbox, owner, person and group, for the config
     * backup.
     *
     * @return list<AccountAccess>
     */
    public function findAllWithOwners(): array
    {
        /** @var list<AccountAccess> */
        return $this->createQueryBuilder('x')
            ->join('x.account', 'a')->addSelect('a')
            ->join('a.usr', 'o')->addSelect('o')
            ->leftJoin('x.usr', 'u')->addSelect('u')
            ->leftJoin('x.grp', 'g')->addSelect('g')
            ->orderBy('x.id')
            ->getQuery()
            ->getResult();
    }

    /** One person's own row on a mailbox, if there is one. */
    public function findOneForUser(Account $account, User $user): ?AccountAccess
    {
        return $this->findOneBy(['account' => $account, 'usr' => $user]);
    }

    /** One group's row on a mailbox, if there is one. */
    public function findOneForGroup(Account $account, Group $group): ?AccountAccess
    {
        return $this->findOneBy(['account' => $account, 'grp' => $group]);
    }

    /**
     * How many rows each mailbox has, for the admin list.
     *
     * @param list<Account> $accounts
     *
     * @return array<int, int> account id => rows
     */
    public function countByAccount(array $accounts): array
    {
        if ([] === $accounts) {
            return [];
        }

        $rows = $this->createQueryBuilder('x')
            ->select('IDENTITY(x.account) AS account', 'COUNT(x.id) AS n')
            ->where('x.account IN (:accounts)')
            ->setParameter('accounts', $accounts)
            ->groupBy('x.account')
            ->getQuery()
            ->getArrayResult();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['account']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Take a removed person's own rows away. Users are soft-deleted, so the
     * database cascade never fires for them.
     */
    public function deleteAllForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('x')
            ->delete()
            ->where('x.usr = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }

    /**
     * Who a share reaches, by mailbox (#1004): the people with a row of their
     * own and the members of groups with one — while team features are on,
     * as every other read here. For live updates to every member, and for
     * telling the ones an admin change left out that the mailbox is gone.
     *
     * @param list<int>|null $accountIds only these mailboxes; null is every one
     *
     * @return array<int, list<int>> account id => user ids
     */
    public function findMemberIds(?array $accountIds = null): array
    {
        if ([] === $accountIds) {
            return [];
        }

        $direct = $this->createQueryBuilder('x')
            ->select('IDENTITY(x.account) AS account', 'IDENTITY(x.usr) AS member')
            ->where('x.usr IS NOT NULL');

        $grouped = $this->createQueryBuilder('x')
            ->select('IDENTITY(x.account) AS account', 'IDENTITY(m.usr) AS member')
            ->join(GroupMember::class, 'm', 'ON', 'm.group = x.grp');

        $members = [];

        foreach ([$direct, $grouped] as $qb) {
            $qb->andWhere(self::LIVE);

            if (null !== $accountIds) {
                $qb->andWhere('x.account IN (:accounts)')->setParameter('accounts', $accountIds);
            }

            foreach ($qb->getQuery()->getArrayResult() as $row) {
                $members[(int) $row['account']][(int) $row['member']] = (int) $row['member'];
            }
        }

        return array_map(array_values(...), $members);
    }

    /**
     * Which of these accounts are shared right now: at least one access row,
     * with team features on (#1010). The activity log records only those.
     *
     * @param list<int> $accountIds
     *
     * @return list<int>
     */
    public function findSharedAmong(array $accountIds): array
    {
        if ([] === $accountIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('x')
            ->select('DISTINCT IDENTITY(x.account) AS account')
            ->where('x.account IN (:accounts)')
            ->andWhere(self::LIVE)
            ->setParameter('accounts', $accountIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $rows);
    }

    private function reaching(QueryBuilder $qb, User $user): void
    {
        $qb->andWhere(self::LIVE)
            ->andWhere(sprintf(
                'x.usr = :user OR EXISTS (SELECT m.id FROM %s m WHERE m.group = x.grp AND m.usr = :user)',
                GroupMember::class,
            ))
            ->setParameter('user', $user);
    }
}
