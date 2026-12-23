<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Domain\Interface\UpgradeTaskInterface;
use App\Repository\User\User\UserRepository;
use App\Service\Calendar\FloatingEventAnchor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Puts events with a time and no zone on their calendar's clock (#1133).
 *
 * They were stored with that time as though it were UTC, so one an app created
 * at 09:00 was drawn at 10:00 in Berlin. FloatingEventAnchor reads a row that
 * names no clock the way it was written, as UTC, and places it.
 *
 * Not in the migration: the zone may be the install's default, which is
 * configuration, and the series have to be expanded again.
 *
 * Idempotent: a placed event names its clock and is left alone.
 */
final readonly class FloatingEventUpgradeTask implements UpgradeTaskInterface
{
    public function __construct(
        private UserRepository         $users,
        private FloatingEventAnchor    $anchor,
        private EntityManagerInterface $em,
    ) {
    }

    public function getName(): string
    {
        return 'floating_events';
    }

    public function getDescription(): string
    {
        return 'Show calendar events that have a time and no time zone at the time they say.';
    }

    public function run(SymfonyStyle $io): int
    {
        $moved = 0;

        foreach ($this->users->findAll() as $user) {
            $moved += $this->anchor->follow($user);
            $this->em->flush();
        }

        $io->success(sprintf('%d event(s) put on their calendar\'s clock.', $moved));

        return Command::SUCCESS;
    }
}
