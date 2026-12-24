<?php

declare(strict_types=1);

namespace App\Repository\Mail\InboxCategory;

use App\Entity\Mail\Account;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<InboxCategory>
 */
class InboxCategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InboxCategory::class);
    }

    /**
     * Every category the user made, oldest first. Where their tabs go among the
     * built-in ones is CategorySorting::$tabOrder, applied by InboxTabs.
     *
     * @return list<InboxCategory>
     */
    public function findForUserOrdered(UserInterface $user): array
    {
        /** @var list<InboxCategory> */
        return $this->findBy(['usr' => $user], ['id' => 'ASC']);
    }

    /**
     * The custom tabs of the owners of the shared mailboxes this person put in
     * one of their inboxes (#1096), oldest first: their mail wears them.
     *
     * @return list<InboxCategory>
     */
    public function findOfMailboxesPlacedBy(UserInterface $user): array
    {
        /** @var list<InboxCategory> */
        return $this->createQueryBuilder('c')
            ->where(sprintf('c.usr IN (SELECT IDENTITY(cpa.usr) FROM %s cpa WHERE cpa.id IN (%s))', Account::class, SharedMailboxPreferenceRepository::placedDql('cq')))
            ->andWhere('c.usr <> :user')
            ->setParameter('user', $user)
            ->orderBy('c.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The categories this mailbox's mail is filed under, whoever's they are:
     * what goes with it when it changes hands (MailboxHolders::convert()).
     *
     * @return list<InboxCategory>
     */
    public function findUsedByAccount(Account $account): array
    {
        /** @var list<InboxCategory> */
        return $this->createQueryBuilder('c')
            ->where(sprintf('c.id IN (SELECT IDENTITY(ut.userCategory) FROM %s ut WHERE ut.account = :account)', MessageThread::class))
            ->orWhere(sprintf('c.id IN (SELECT IDENTITY(um.ruleCategory) FROM %s um WHERE um.account = :account)', Message::class))
            ->setParameter('account', $account)
            ->orderBy('c.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /** This mailbox's conversations and messages filed under $from are filed under $to. */
    public function refileAccount(Account $account, InboxCategory $from, InboxCategory $to): void
    {
        $em = $this->getEntityManager();

        $em->createQuery(sprintf('UPDATE %s t SET t.userCategory = :to WHERE t.account = :account AND t.userCategory = :from', MessageThread::class))
            ->setParameters(['to' => $to, 'from' => $from, 'account' => $account])
            ->execute();

        $em->createQuery(sprintf('UPDATE %s m SET m.ruleCategory = :to WHERE m.account = :account AND m.ruleCategory = :from', Message::class))
            ->setParameters(['to' => $to, 'from' => $from, 'account' => $account])
            ->execute();
    }
}
