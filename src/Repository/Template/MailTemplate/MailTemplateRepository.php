<?php

declare(strict_types=1);

namespace App\Repository\Template\MailTemplate;

use App\Entity\Template\MailTemplate;
use App\Entity\Template\TemplateFolder;
use App\Entity\User\Group;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<MailTemplate>
 */
class MailTemplateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MailTemplate::class);
    }

    /**
     * Every template of one user, alphabetically — the same single read the
     * folders get, for the same reason.
     *
     * @return list<MailTemplate>
     */
    public function findForUser(UserInterface $user): array
    {
        return $this->findBy(['usr' => $user], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @param list<TemplateFolder> $folders
     *
     * @return list<MailTemplate>
     */
    public function findInFolders(array $folders): array
    {
        if ([] === $folders) {
            return [];
        }

        return $this->findBy(['folder' => $folders]);
    }

    /**
     * Every organisation template (#1059), for the admin page: for everyone
     * and for each group, with the group loaded, by name.
     *
     * @return list<MailTemplate>
     */
    public function findOrganisation(): array
    {
        return $this->createQueryBuilder('t')
            ->addSelect('g')
            ->leftJoin('t.group', 'g')
            ->where('t.usr IS NULL')
            ->orderBy('LOWER(t.name)')
            ->addOrderBy('t.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * The organisation templates for everyone and for these groups, by name.
     *
     * @param list<Group> $groups
     *
     * @return list<MailTemplate>
     */
    public function findOrganisationFor(array $groups): array
    {
        $query = $this->createQueryBuilder('t')
            ->where('t.everyone = true')
            ->orderBy('LOWER(t.name)')
            ->addOrderBy('t.id');

        if ([] !== $groups) {
            $query->orWhere('t.group IN (:groups)')->setParameter('groups', $groups);
        }

        return $query->getQuery()->getResult();
    }
}
