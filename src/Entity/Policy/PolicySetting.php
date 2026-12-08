<?php

declare(strict_types=1);

namespace App\Entity\Policy;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Trait\TimestampableTrait;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Policy\PolicySetting\PolicySettingRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One policy value an administrator chose (#596): for everyone, for a group,
 * or for one person.
 *
 * A row per value rather than a column per policy, so a key added later needs
 * no migration and "nothing chosen" is simply no row. Who it is for is the
 * group or the user, never both (the CHECK in the migration); neither is the
 * value for everyone.
 *
 * Three partial unique indexes instead of one over all three columns: NULLs
 * are distinct in a Postgres unique index, so (key, NULL, NULL) could exist
 * twice and the instance would have two values for one policy.
 */
#[ORM\Entity(repositoryClass: PolicySettingRepository::class)]
#[ORM\Table(name: 'policy_setting')]
#[ORM\UniqueConstraint(name: 'uniq_policy_setting_instance', columns: ['policy_key'], options: ['where' => '((grp_id IS NULL) AND (usr_id IS NULL))'])]
#[ORM\UniqueConstraint(name: 'uniq_policy_setting_group', columns: ['policy_key', 'grp_id'], options: ['where' => '(grp_id IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_policy_setting_user', columns: ['policy_key', 'usr_id'], options: ['where' => '(usr_id IS NOT NULL)'])]
#[ORM\Index(name: 'idx_policy_setting_group', columns: ['grp_id'])]
#[ORM\Index(name: 'idx_policy_setting_user', columns: ['usr_id'])]
#[ORM\HasLifecycleCallbacks]
class PolicySetting
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(name: 'policy_key', length: 40, enumType: PolicyKey::class)]
    public private(set) PolicyKey $key;

    #[ORM\Column(length: 255)]
    public string $value;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'grp_id', nullable: true, onDelete: 'CASCADE')]
    public private(set) ?Group $group = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', nullable: true, onDelete: 'CASCADE')]
    public private(set) ?User $usr = null;

    private function __construct(PolicyKey $key, string $value)
    {
        $this->key   = $key;
        $this->value = $value;
    }

    public static function forEveryone(PolicyKey $key, string $value): self
    {
        return new self($key, $value);
    }

    public static function forGroup(PolicyKey $key, string $value, Group $group): self
    {
        $setting        = new self($key, $value);
        $setting->group = $group;

        return $setting;
    }

    public static function forUser(PolicyKey $key, string $value, User $user): self
    {
        $setting      = new self($key, $value);
        $setting->usr = $user;

        return $setting;
    }

    public function isForEveryone(): bool
    {
        return null === $this->group && null === $this->usr;
    }
}
