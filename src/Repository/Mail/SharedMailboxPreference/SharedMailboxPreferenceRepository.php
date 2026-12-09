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
    public static function placedDql(): string
    {
        return sprintf(
            'SELECT IDENTITY(sp.account) FROM %s sp WHERE sp.usr = :user AND sp.inbox IS NOT NULL AND sp.hidden = false'
            . ' AND EXISTS (SELECT sf.id FROM %s sf WHERE sf.teamFeatures = true)'
            . ' AND EXISTS (SELECT sx.id FROM %s sx WHERE sx.account = sp.account'
            . ' AND (sx.usr = :user OR EXISTS (SELECT sm.id FROM %s sm WHERE sm.group = sx.grp AND sm.usr = :user)))',
            SharedMailboxPreference::class,
            InstanceFeatures::class,
            AccountAccess::class,
            GroupMember::class,
        );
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
}
