<?php

declare(strict_types=1);

namespace App\Entity\Template;

use App\Domain\Trait\TimestampableTrait;
use App\Entity\User\Group;
use App\Repository\Template\SignaturePreset\SignaturePresetRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An organisation's signature (#1060), written once on Admin → Team →
 * Templates & signatures for one group or, with no group, for everyone, and
 * filled in from each person's profile — see SignaturePresets.
 *
 * The body is signature HTML as SignatureImporter stores it, with the
 * placeholders `{name}`, `{email}`, `{title}` and `{phone}` in it as plain
 * text. Plain text survives the sanitiser, which drops every attribute a
 * marked element would need.
 *
 * At most one per group (uniq_signature_preset_group) and one for everyone,
 * the second kept by SignaturePresets::save(), the one writer.
 */
#[ORM\Entity(repositoryClass: SignaturePresetRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Table(name: 'signature_preset')]
#[ORM\UniqueConstraint(name: 'uniq_signature_preset_group', columns: ['grp_id'], options: ['where' => '(grp_id IS NOT NULL)'])]
class SignaturePreset
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /** Null: for everyone. Deleting the group deletes its preset. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'grp_id', nullable: true, onDelete: 'CASCADE')]
    public ?Group $group = null;

    #[ORM\Column(type: Types::TEXT)]
    public string $body = '';
}
