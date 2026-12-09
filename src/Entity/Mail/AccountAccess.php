<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\DTO\Mail\MailboxRights;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Trait\TimestampableTrait;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One person's or one group's access to a shared mailbox (#597).
 *
 * Exactly one of $usr and $grp is set; the migration's CHECK holds it. An
 * account without rows is reached only by its owner, as every account always
 * was. Rows are only read while team features are on (MailboxAccess), so
 * switching them off pauses every share without deleting it.
 */
#[ORM\Entity(repositoryClass: AccountAccessRepository::class)]
#[ORM\Table(name: 'account_access')]
#[ORM\UniqueConstraint(name: 'uniq_account_access_user', columns: ['account_id', 'usr_id'], options: ['where' => '(usr_id IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_account_access_group', columns: ['account_id', 'grp_id'], options: ['where' => '(grp_id IS NOT NULL)'])]
#[ORM\Index(name: 'idx_account_access_account', columns: ['account_id'])]
#[ORM\Index(name: 'idx_account_access_user', columns: ['usr_id'])]
#[ORM\Index(name: 'idx_account_access_group', columns: ['grp_id'])]
#[ORM\HasLifecycleCallbacks]
class AccountAccess
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public private(set) Account $account;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', nullable: true, onDelete: 'CASCADE')]
    public private(set) ?User $usr = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'grp_id', nullable: true, onDelete: 'CASCADE')]
    public private(set) ?Group $grp = null;

    #[ORM\Column(length: 16, enumType: MailRight::class)]
    public MailRight $mailRight = MailRight::Read;

    #[ORM\Column(length: 16, enumType: SendRight::class)]
    public SendRight $sendRight = SendRight::None;

    /** The mailbox's settings and addresses, and others' access; includes everything. */
    #[ORM\Column(options: ['default' => false])]
    public bool $manage = false;

    /** The member can't hide it. */
    #[ORM\Column(options: ['default' => false])]
    public bool $alwaysVisible = false;

    /**
     * The mailbox's addresses this member may send from; empty is all of them.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    public array $allowedAddresses = [];

    private function __construct(Account $account)
    {
        $this->account = $account;
    }

    public static function forUser(Account $account, User $user): self
    {
        $access      = new self($account);
        $access->usr = $user;

        return $access;
    }

    public static function forGroup(Account $account, Group $group): self
    {
        $access      = new self($account);
        $access->grp = $group;

        return $access;
    }

    public function rights(): MailboxRights
    {
        $addresses = true === $this->manage || [] === $this->allowedAddresses
            ? null
            : array_values(array_unique(array_map(static fn (string $address): string => strtolower(trim($address)), $this->allowedAddresses)));

        return new MailboxRights($this->mailRight, $this->sendRight, $this->manage, $this->alwaysVisible, addresses: $addresses);
    }
}
