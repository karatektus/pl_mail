<?php

declare(strict_types=1);

namespace App\Repository\Rule\MailRule;

use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<MailRule>
 */
class MailRuleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MailRule::class);
    }

    /**
     * @return list<MailRule>
     */
    public function findForUserOrdered(UserInterface $user): array
    {
        return $this->findBy(['usr' => $user], ['sortOrder' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * The enabled rules that run on one account's mail, in execution order:
     * a shared mailbox's own once it owns its labels (#1016), where neither
     * its owner's personal rules nor any member's apply; otherwise its
     * owner's. Rules still check appliesTo() for the account they are
     * limited to.
     *
     * @return list<MailRule>
     */
    public function findEnabledRunningOn(Account $account): array
    {
        if (true === $account->ownsLabels) {
            return $this->findEnabledForMailboxOrdered($account);
        }

        return null === $account->usr ? [] : $this->findEnabledForUserOrdered($account->usr);
    }

    /**
     * The mailboxes' copies of person's filters (#1347), with their mailboxes,
     * for the filter list to say where each runs and for FilterCopies to
     * keep them in step. One read for all of them.
     *
     * @param list<MailRule> $templates
     *
     * @return list<MailRule>
     */
    public function findCopiesOf(array $templates): array
    {
        if ([] === $templates) {
            return [];
        }

        /** @var list<MailRule> $copies */
        $copies = $this->createQueryBuilder('rule')
            ->addSelect('account')
            ->join('rule.account', 'account')
            ->where('rule.template IN (:templates)')
            ->andWhere('rule.usr IS NULL')
            ->setParameter('templates', $templates)
            ->orderBy('account.sortOrder', SortDirection::Ascending)
            ->addOrderBy('account.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $copies;
    }

    /**
     * A shared mailbox's own rules (#1016), in execution order.
     *
     * @return list<MailRule>
     */
    public function findForMailboxOrdered(Account $account): array
    {
        return $this->findBy(['account' => $account, 'usr' => null], ['sortOrder' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * A shared mailbox's enabled rules, in execution order; the engine's read
     * for a mailbox that owns its labels.
     *
     * @return list<MailRule>
     */
    public function findEnabledForMailboxOrdered(Account $account): array
    {
        return $this->createQueryBuilder('rule')
            ->addSelect('account')
            ->join('rule.account', 'account')
            ->where('rule.account = :account')
            ->andWhere('rule.usr IS NULL')
            ->andWhere('rule.isEnabled = :enabled')
            ->setParameter('account', $account)
            ->setParameter('enabled', true)
            ->orderBy('rule.sortOrder', SortDirection::Ascending)
            ->addOrderBy('rule.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Enabled rules for a user, in execution order.
     *
     * QueryBuilder for the fetch-join alone: findBy() honours the mapped fetch
     * mode, so the engine's appliesTo() check would lazy-load each rule's
     * account — a query per rule per message, on the hot path of every sync.
     *
     * @return list<MailRule>
     */
    public function findEnabledForUserOrdered(UserInterface $user): array
    {
        return $this->createQueryBuilder('rule')
            ->addSelect('account')
            ->leftJoin('rule.account', 'account')
            ->where('rule.usr = :usr')
            ->andWhere('rule.isEnabled = :enabled')
            ->setParameter('usr', $user)
            ->setParameter('enabled', true)
            ->orderBy('rule.sortOrder', SortDirection::Ascending)
            ->addOrderBy('rule.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Rewrite execution order from a list of ids.
     *
     * Takes the whole order rather than "move rule X to position N": the client
     * already knows the arrangement it is showing, and sending it entire makes
     * the write idempotent — a retried or duplicated request lands on the same
     * result instead of shifting things twice.
     *
     * Ids that are not the user's are ignored rather than rejected, and rules
     * the caller omitted keep their relative order at the end, so a stale page
     * cannot silently drop a rule out of the sequence.
     *
     * @param list<int> $orderedIds
     */
    public function applyOrder(UserInterface|Account $owner, array $orderedIds): void
    {
        $rules = $owner instanceof Account ? $this->findForMailboxOrdered($owner) : $this->findForUserOrdered($owner);

        /** @var array<int, MailRule> $byId */
        $byId = [];

        foreach ($rules as $rule) {
            $byId[(int) $rule->id] = $rule;
        }

        $position = 0;
        $placed = [];

        foreach ($orderedIds as $id) {
            $rule = $byId[$id] ?? null;

            if (null === $rule) {
                continue;
            }

            $rule->sortOrder = $position++;
            $placed[$id] = true;
        }

        foreach ($rules as $rule) {
            if (false === isset($placed[(int) $rule->id])) {
                $rule->sortOrder = $position++;
            }
        }
    }

    /**
     * MAX over one column, which Doctrine's API cannot express: the
     * alternative is loading every rule the user has to read the largest of one
     * integer field.
     */
    public function nextSortOrder(UserInterface|Account $owner): int
    {
        $max = $this->createQueryBuilder('rule')
            ->select('MAX(rule.sortOrder)')
            ->where($owner instanceof Account ? 'rule.account = :owner AND rule.usr IS NULL' : 'rule.usr = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $max ? 0 : ((int) $max) + 1;
    }
}
