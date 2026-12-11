<?php

declare(strict_types=1);

namespace App\Repository\Mail\InboxCategory;

use App\Entity\Mail\Account;
use App\Entity\Mail\InboxCategory;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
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
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
