<?php

declare(strict_types=1);

namespace App\Jmap\Push;

use App\Entity\User\User;
use App\Jmap\Account\CalendarAccountResolver;
use App\Repository\User\User\UserRepository;
use App\Service\Task\Change\TaskChangeReader;
use App\Service\Task\Change\TaskChangeTracker;

/**
 * The task states to push since the last drain, shaped as StateManager's drain
 * is, so PushDispatcher can send them beside the mail ones (#870).
 *
 * Tasks are served from the account calendars are (CalendarAccountResolver), so
 * that is the account the StateChange names. A user with no mail account has
 * nowhere to be told from, and is skipped, as the Session advertises nothing
 * for them either.
 */
final readonly class TaskStateCollector
{
    public function __construct(
        private TaskChangeTracker       $tracker,
        private TaskChangeReader        $reader,
        private CalendarAccountResolver $accounts,
        private UserRepository          $users,
    ) {}

    /** @return array<int, array<string, string>> accountId => type => state */
    public function drain(): array
    {
        $changed = [];

        foreach ($this->tracker->drain() as $userId) {
            $user = $this->users->find($userId);

            if (false === $user instanceof User) {
                continue;
            }

            $account = $this->accounts->accountFor($user);

            if (null === $account?->id) {
                continue;
            }

            $changed[$account->id] = $this->states($userId);
        }

        return $changed;
    }

    /** @return array{Task: string, TaskList: string} */
    public function states(int $userId): array
    {
        return [
            'Task'     => $this->reader->taskState($userId),
            'TaskList' => $this->reader->listState($userId),
        ];
    }
}
