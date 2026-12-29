<?php

declare(strict_types=1);

namespace App\Service\System;

use App\Entity\System\InstanceFeatures;
use App\Repository\System\InstanceFeatures\InstanceFeaturesRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Is this install working as a team, and does the Administration tree list the
 * developer tools? (#595)
 *
 * The one place that answers. Everything team features gate — groups, shared
 * mailboxes, policies, and the checks that let somebody into a mailbox that is
 * not theirs — asks teamFeatures() here rather than reading the row, so
 * "paused" has one meaning everywhere: off is treated as though nothing had
 * ever been shared. See InstanceFeatures for why off pauses rather than
 * deletes.
 *
 * Read on every call, not kept: a worker lives for hours, and a share an
 * administrator paused has to stop working in the worker that is about to
 * send through it, not after its next restart. It is one row by primary key.
 */
final readonly class InstanceSwitches
{
    public function __construct(
        private InstanceFeaturesRepository $features,
        private EntityManagerInterface     $entityManager,
    ) {
    }

    public function teamFeatures(): bool
    {
        return true === $this->features->current()?->teamFeatures;
    }

    public function developerTools(): bool
    {
        return true === $this->features->current()?->developerTools;
    }

    public function setTeamFeatures(bool $on): void
    {
        $this->write(static fn (InstanceFeatures $row): bool => $row->teamFeatures = $on);
    }

    public function setDeveloperTools(bool $on): void
    {
        $this->write(static fn (InstanceFeatures $row): bool => $row->developerTools = $on);
    }

    /**
     * @param callable(InstanceFeatures): mixed $change
     */
    private function write(callable $change): void
    {
        $row = $this->features->currentOrNew();
        $change($row);

        $this->entityManager->persist($row);
        $this->entityManager->flush();
    }
}
