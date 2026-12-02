<?php

declare(strict_types=1);

namespace App\Service\Task\Change;

use App\Domain\DTO\Task\TaskDelta;
use App\Domain\Enum\Calendar\CalendarChangeKind;
use App\Domain\Exception\CalendarStateTokenException;
use App\Entity\Task\TaskChangeLog;
use App\Repository\Task\TaskChangeLog\TaskChangeLogRepository;

/**
 * Reading task_change_log as JMAP state tokens and deltas (#870).
 *
 * CalendarChangeReader's rules, stated again rather than shared, for the reason
 * that class gives about StateManager: a handful of rules about integers is
 * cheaper to state twice than to abstract over two different keys. The token is
 * refused the same ways — not a number, ahead of the log, below what was kept —
 * and with the same exception, since a stale task token and a stale calendar
 * token are the same news to a client: start over.
 */
final readonly class TaskChangeReader
{
    /** Matches StateManager and CalendarChangeReader. */
    private const int DEFAULT_MAX_CHANGES = 256;

    public function __construct(
        private TaskChangeLogRepository $log,
    ) {}

    /** The state string for a user's tasks. */
    public function taskState(int $userId): string
    {
        return (string) $this->log->latestSequence($userId, lists: false);
    }

    /** The state string for a user's task lists. */
    public function listState(int $userId): string
    {
        return (string) $this->log->latestSequence($userId, lists: true);
    }

    /**
     * Where a user's tasks and lists stand together, for the web pane rather
     * than for JMAP: a client keeps the two states apart, the pane draws both.
     */
    public function latestSequence(int $userId): int
    {
        return $this->log->latestSequenceForUser($userId);
    }

    /** @throws CalendarStateTokenException */
    public function taskChanges(int $userId, ?string $sinceState, ?int $maxChanges = null): TaskDelta
    {
        return $this->delta($userId, false, $sinceState, $maxChanges);
    }

    /** @throws CalendarStateTokenException */
    public function listChanges(int $userId, ?string $sinceState, ?int $maxChanges = null): TaskDelta
    {
        return $this->delta($userId, true, $sinceState, $maxChanges);
    }

    private function delta(int $userId, bool $lists, ?string $sinceState, ?int $maxChanges): TaskDelta
    {
        if (null === $sinceState || false === ctype_digit($sinceState)) {
            throw new CalendarStateTokenException('Unrecognised state token.');
        }

        $limit  = null === $maxChanges || $maxChanges < 1 ? self::DEFAULT_MAX_CHANGES : $maxChanges;
        $since  = (int) $sinceState;
        $latest = $this->log->latestSequence($userId, $lists);

        if ($since === $latest) {
            return new TaskDelta($sinceState, $sinceState, false);
        }

        if ($since > $latest) {
            throw new CalendarStateTokenException('State token is ahead of the change log.');
        }

        // CalendarChangeReader explains why "0" is always answerable and a
        // non-zero token below the oldest row is not.
        $oldest = $this->log->oldestSequence($userId, $lists);

        if (0 !== $since && 0 !== $oldest && $since < $oldest - 1) {
            throw new CalendarStateTokenException('State token predates retained history.');
        }

        $rows    = $this->log->changesSince($userId, $lists, $since, $limit);
        $hasMore = count($rows) > $limit;

        if (true === $hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        return $this->collapse($since, $rows, $hasMore, $lists);
    }

    /**
     * Many rows about one object become one verdict, CalendarChangeReader's way:
     * created and destroyed inside the window is nothing, created is created
     * however often it was then edited, and the rest are updates.
     *
     * @param list<TaskChangeLog> $rows
     */
    private function collapse(int $since, array $rows, bool $hasMore, bool $lists): TaskDelta
    {
        $newState = $since;

        /** @var array<string, array{created: bool, destroyed: bool}> $seen */
        $seen = [];

        foreach ($rows as $row) {
            $newState = (int) $row->sequence;
            $id       = (string) (true === $lists ? $row->taskListId : $row->taskId);

            $seen[$id] ??= ['created' => false, 'destroyed' => false];

            if (CalendarChangeKind::Created === $row->changeKind) {
                $seen[$id]['created'] = true;
            }

            if (CalendarChangeKind::Destroyed === $row->changeKind) {
                $seen[$id]['destroyed'] = true;
            }
        }

        $created = $updated = $destroyed = [];

        foreach ($seen as $id => $flags) {
            $id = (string) $id;

            match (true) {
                $flags['created'] && $flags['destroyed'] => null,
                $flags['created']                        => $created[] = $id,
                $flags['destroyed']                      => $destroyed[] = $id,
                default                                  => $updated[] = $id,
            };
        }

        return new TaskDelta((string) $since, (string) $newState, $hasMore, $created, $updated, $destroyed);
    }
}
