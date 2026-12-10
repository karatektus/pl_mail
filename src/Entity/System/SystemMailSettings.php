<?php

declare(strict_types=1);

namespace App\Entity\System;

use App\Domain\Trait\TimestampableTrait;
use App\Entity\Mail\Account;
use App\Repository\System\SystemMailSettings\SystemMailSettingsRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where plMail's own mail comes from: invitations and password resets (#97).
 *
 * A mailbox already on the instance and one of its addresses, an alias as much
 * as the main one, picked under Admin → System mail. plMail has no outbound
 * relay of its own (MAILER_DSN stays unused), so this is mail that mailbox
 * sends, through its own transport, with a copy in its Sent folder.
 *
 * One row, kept by the unique index as InstanceFeatures keeps its own. No row,
 * or a row whose mailbox is gone, is no sender: links are then only copied.
 */
#[ORM\Entity(repositoryClass: SystemMailSettingsRepository::class)]
#[ORM\Table(name: 'system_mail_settings')]
#[ORM\UniqueConstraint(name: 'uniq_system_mail_settings_singleton', columns: ['singleton'])]
#[ORM\HasLifecycleCallbacks]
class SystemMailSettings
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /** Always 1; exists so the unique index above has a column to be unique over. */
    #[ORM\Column(options: ['default' => 1])]
    public private(set) int $singleton = 1;

    /** The mailbox that sends. Gone with it, so a deleted mailbox is no sender rather than an error. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Account $account = null;

    /** The From address: the mailbox's own or one of its aliases. */
    #[ORM\Column(length: 320, nullable: true)]
    public ?string $address = null;
}
