<?php

declare(strict_types=1);

namespace App\Repository\Mail\SharedMailboxPreference;

use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\System\InstanceFeatures;
use App\Entity\User\GroupMember;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SharedMailboxPreference>
 */
class SharedMailboxPreferenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SharedMailboxPreference::class);
    }

    /**
     * The mailboxes shared with `:user` that they put in one of their unified
     * inboxes (#1000), as a DQL subquery on account ids — for the inbox's
     * list and counts, which take them beside the reader's own accounts in the
     * statement they already run rather than reading them first.
     *
     * The share is asked again here, not trusted from the row: a mailbox whose
     * share was taken away, or paused with team features, drops out of the
     * inbox in the same statement that would have listed it.
     */
    /**
     * @param string $alias prefix for the subquery's own aliases, so it can be
     *                      used twice in one statement: DQL wants every alias
     *                      unique across the whole query (#1096)
     * @param bool   $labels only those whose labels the member shows in their
     *                      merged label list (showLabels, #1347)
     */
    public static function placedDql(string $alias = 's', bool $labels = false): string
    {
        return strtr(sprintf(
            'SELECT IDENTITY(_p.account) FROM %s _p WHERE _p.usr = :user AND _p.inbox IS NOT NULL AND _p.hidden = false'
            . ($labels ? ' AND _p.showLabels = true' : '')
            . ' AND (EXISTS (SELECT _f.id FROM %s _f WHERE _f.teamFeatures = true)'
            . ' OR EXISTS (SELECT _a.id FROM App\\Entity\\Mail\\Account _a WHERE _a.id = IDENTITY(_p.account) AND _a.managed = false))'
            . ' AND EXISTS (SELECT _x.id FROM %s _x WHERE _x.account = _p.account'
            . ' AND (_x.usr = :user OR EXISTS (SELECT _m.id FROM %s _m WHERE _m.group = _x.grp AND _m.usr = :user)))',
            SharedMailboxPreference::class,
            InstanceFeatures::class,
            AccountAccess::class,
            GroupMember::class,
        ), ['_p' => $alias . 'p', '_f' => $alias . 'f', '_a' => $alias . 'a', '_x' => $alias . 'x', '_m' => $alias . 'm']);
    }

    /**
     * Every row with its mailbox, the mailbox's owner and the member, for the
     * config backup.
     *
     * @return list<SharedMailboxPreference>
     */
    public function findAllWithOwners(): array
    {
        /** @var list<SharedMailboxPreference> */
        return $this->createQueryBuilder('p')
            ->join('p.account', 'a')->addSelect('a')
            ->join('a.usr', 'o')->addSelect('o')
            ->join('p.usr', 'u')->addSelect('u')
            ->leftJoin('p.inbox', 'i')->addSelect('i')
            ->orderBy('p.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * One person's rows, by mailbox id.
     *
     * @return array<int, SharedMailboxPreference>
     */
    public function findForUser(User $user): array
    {
        /** @var list<SharedMailboxPreference> $rows */
        $rows = $this->createQueryBuilder('p')
            ->leftJoin('p.inbox', 'i')->addSelect('i')
            ->where('p.usr = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();

        $byAccount = [];

        foreach ($rows as $row) {
            $byAccount[(int) $row->account->id] = $row;
        }

        return $byAccount;
    }

    /**
     * Who put which of these mailboxes away (#1068): mailbox id => member
     * ids, for push to leave them out.
     *
     * @param list<int> $accountIds
     *
     * @return array<int, list<int>>
     */
    public function findHiddenMemberIds(array $accountIds): array
    {
        if ([] === $accountIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('p')
            ->select('IDENTITY(p.account) AS account', 'IDENTITY(p.usr) AS member')
            ->where('p.hidden = true')
            ->andWhere('p.account IN (:accounts)')
            ->setParameter('accounts', $accountIds)
            ->getQuery()
            ->getArrayResult();

        $hidden = [];

        foreach ($rows as $row) {
            $hidden[(int) $row['account']][] = (int) $row['member'];
        }

        return $hidden;
    }
}
