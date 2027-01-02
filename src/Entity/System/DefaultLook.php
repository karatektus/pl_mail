<?php

declare(strict_types=1);

namespace App\Entity\System;

use App\Domain\Trait\TimestampableTrait;
use App\Repository\System\DefaultLook\DefaultLookRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Admin → Default look: what a new account starts with (#1304).
 *
 * A copy of an administrator's own look, taken when they press the button, and
 * copied again to each account as it is made. Never read while a page is
 * drawn, so changing it changes nobody who is already here; Reset to defaults
 * is how somebody asks for it.
 *
 * The two arrays are Appearance::toArray() and MessageList::toArray(), so a
 * setting added to either travels without a column here. One row, like
 * SenderPictureSettings; no row, or a null appearance, is plMail's own look.
 */
#[ORM\Entity(repositoryClass: DefaultLookRepository::class)]
#[ORM\Table(name: 'default_look')]
#[ORM\UniqueConstraint(name: 'uniq_default_look_singleton', columns: ['singleton'])]
#[ORM\HasLifecycleCallbacks]
class DefaultLook
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /** Always 1; exists so the unique index above has a column to be unique over. */
    #[ORM\Column(options: ['default' => 1])]
    public private(set) int $singleton = 1;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $appearance = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $messageList = null;

    /** An uploaded background, by its name in DefaultLooks' own directory. */
    #[ORM\Column(length: 128, nullable: true)]
    public ?string $backgroundFile = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $customCss = null;
}
