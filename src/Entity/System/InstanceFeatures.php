<?php

declare(strict_types=1);

namespace App\Entity\System;

use App\Domain\Trait\TimestampableTrait;
use App\Repository\System\InstanceFeatures\InstanceFeaturesRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The two switches in the headings of the Administration tree (#595): whether
 * this install works as a team, and whether the developer tools are listed.
 *
 * ── Why the two are so different underneath ─────────────────────────────────
 * Team features is a real switch. Off, plMail is what it always was: people
 * who each have their own mail and nothing in common but the server. Groups,
 * shared mailboxes and policies exist only while it is on, and turning it off
 * PAUSES them rather than deleting them — every check on the server treats a
 * paused share as absent, so access is actually gone and not merely hidden,
 * and turning it back on brings back what was there. Read it through
 * InstanceSwitches, the one place that answers the question.
 *
 * Developer tools only decides what the tree lists. The pages behind it stay
 * reachable by address, because what they show is for whoever runs the
 * server, and hiding a page is not the same as forbidding it.
 *
 * ── Why no row means both off ───────────────────────────────────────────────
 * A new install should open on the short tree. An existing one had every
 * developer page in its navigation already, and losing them on an upgrade
 * would read as a bug, so the migration that made this table writes a row
 * with developer tools on wherever there were users to have seen them.
 */
#[ORM\Entity(repositoryClass: InstanceFeaturesRepository::class)]
#[ORM\Table(name: 'instance_features')]
// The singleton guarantee LogSettings and WorkerSettings use: the only check
// that can hold against two concurrent first inserts is the index.
#[ORM\UniqueConstraint(name: 'uniq_instance_features_singleton', columns: ['singleton'])]
#[ORM\HasLifecycleCallbacks]
class InstanceFeatures
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    /** Always 1; exists so the unique index above has a column to be unique over. */
    #[ORM\Column(options: ['default' => 1])]
    public private(set) int $singleton = 1;

    #[ORM\Column(options: ['default' => false])]
    public bool $teamFeatures = false;

    #[ORM\Column(options: ['default' => false])]
    public bool $developerTools = false;
}
