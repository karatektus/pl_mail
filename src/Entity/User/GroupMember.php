<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Domain\Trait\TimestampableTrait;
use App\Repository\User\GroupMember\GroupMemberRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One person in one group (#979).
 *
 * An entity of its own rather than a bare join table, so that a membership has
 * a date and has room for what the later phases put on it without a second
 * migration of the same table. Both sides cascade in the database: a group
 * that is deleted takes its rows with it, and so does a user row — though
 * users are soft-deleted, and the admin delete action removes their
 * memberships itself (GroupMemberRepository::deleteAllForUser()).
 */
#[ORM\Entity(repositoryClass: GroupMemberRepository::class)]
#[ORM\Table(name: 'user_group_member')]
#[ORM\UniqueConstraint(name: 'uniq_user_group_member', columns: ['grp_id', 'usr_id'])]
#[ORM\Index(name: 'idx_user_group_member_user', columns: ['usr_id'])]
#[ORM\HasLifecycleCallbacks]
class GroupMember
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'members')]
    #[ORM\JoinColumn(name: 'grp_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) Group $group;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) User $usr;

    public function __construct(Group $group, User $usr)
    {
        $this->group = $group;
        $this->usr   = $usr;
    }
}
