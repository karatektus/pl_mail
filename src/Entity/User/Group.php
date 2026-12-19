<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Domain\Trait\TimestampableTrait;
use App\Repository\User\Group\GroupRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A named set of people, so that a shared mailbox or a policy can be given to
 * twenty of them in one row instead of twenty (#979).
 *
 * ── What a group does on its own ────────────────────────────────────────────
 * Nothing. It is a name and its members; what it is worth comes from what is
 * given to it — access to a shared mailbox (#597), policy settings (#596). Rights
 * add up: a person has everything their own rows and their groups give them.
 *
 * ── Two ways to be a member ─────────────────────────────────────────────────
 * By hand, from Admin → Team → Groups or from the person's own edit form. Or
 * through single sign-on: a group with an $ssoValue follows the provider's
 * groups claim, and every sign-in through the provider adds or removes the
 * person to match it (App\Service\User\GroupSync). A group follows one or the
 * other, never both. Allowing hand-added members beside synced ones was
 * considered and rejected: the next sign-in would have to tell the two apart
 * to leave the hand-added ones alone, and an administrator looking at the list
 * could not see which members the provider will take away again.
 *
 * ── While team features are off ─────────────────────────────────────────────
 * Groups are kept and give nothing. Every reader that grants something asks
 * App\Service\User\UserGroups, which answers "no groups" while the switch is
 * off, so turning team features off pauses groups rather than deleting them.
 *
 * The table is user_group because `group` is a reserved word in SQL.
 */
#[ORM\Entity(repositoryClass: GroupRepository::class)]
#[ORM\Table(name: 'user_group')]
#[ORM\UniqueConstraint(name: 'uniq_user_group_name', columns: ['name'])]
#[ORM\HasLifecycleCallbacks]
class Group
{
    use TimestampableTrait;

    public const int NAME_MAX_LENGTH = 100;

    public const int SSO_VALUE_MAX_LENGTH = 255;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: self::NAME_MAX_LENGTH)]
    public string $name {
        set {
            $this->name = mb_substr(trim($value), 0, self::NAME_MAX_LENGTH);
        }
    }

    /**
     * The value of the provider's groups claim this group follows, or null for
     * a group whose members are chosen by hand. Compared without regard to
     * case: providers disagree on whether "Support" and "support" are one
     * group, and an administrator typing it here should not have to know.
     */
    #[ORM\Column(length: self::SSO_VALUE_MAX_LENGTH, nullable: true)]
    public ?string $ssoValue = null {
        set {
            $trimmed = null === $value ? '' : trim($value);

            $this->ssoValue = '' === $trimmed ? null : mb_substr($trimmed, 0, self::SSO_VALUE_MAX_LENGTH);
        }
    }

    /** @var Collection<int, GroupMember> */
    #[ORM\OneToMany(targetEntity: GroupMember::class, mappedBy: 'group', cascade: ['persist'], orphanRemoval: true)]
    public private(set) Collection $members;

    public function __construct(string $name)
    {
        $this->name    = $name;
        $this->members = new ArrayCollection();
    }

    public function followsSso(): bool
    {
        return null !== $this->ssoValue;
    }

    /**
     * Whether the provider's claim, as sent, names this group.
     *
     * @param list<string> $claimValues
     */
    public function matchesClaim(array $claimValues): bool
    {
        if (null === $this->ssoValue) {
            return false;
        }

        $wanted = mb_strtolower($this->ssoValue);

        foreach ($claimValues as $value) {
            if ($wanted === mb_strtolower(trim($value))) {
                return true;
            }
        }

        return false;
    }

    public function hasMember(User $user): bool
    {
        return null !== $this->memberRowOf($user);
    }

    /** @return bool whether anything changed */
    public function addMember(User $user): bool
    {
        if (true === $this->hasMember($user)) {
            return false;
        }

        $this->members->add(new GroupMember($this, $user));

        return true;
    }

    /** @return bool whether anything changed */
    public function removeMember(User $user): bool
    {
        $row = $this->memberRowOf($user);

        if (null === $row) {
            return false;
        }

        $this->members->removeElement($row);

        return true;
    }

    /**
     * The people in the group, removed accounts left out, by name.
     *
     * @return list<User>
     */
    public function users(): array
    {
        $users = [];

        foreach ($this->members as $member) {
            if (true !== $member->usr->isDeleted()) {
                $users[] = $member->usr;
            }
        }

        usort($users, static fn (User $a, User $b): int => strcasecmp($a->getName(), $b->getName()));

        return $users;
    }

    private function memberRowOf(User $user): ?GroupMember
    {
        foreach ($this->members as $member) {
            if ($member->usr === $user) {
                return $member;
            }
        }

        return null;
    }
}
