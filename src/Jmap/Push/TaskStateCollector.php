<?php

declare(strict_types=1);

namespace App\Jmap\Push;

use App\Entity\User\User;
use App\Jmap\Account\CalendarAccountResolver;
use App\Repository\User\User\UserRepository;
use App\Service\Task\Change\TaskChangeReader;

/**
 * The task states to push since the last drain, shaped as StateManager's drain
 * is, so PushDispatcher can send them beside the mail ones (#870).
 *
 * Tasks are served from the account calendars are (CalendarAccountResolver), so
 * that is the account the StateChange names. A user with no mail account has
 * nowhere to be told from, and is skipped, as the Session advertises nothing
 * for them either.
 *
 * Handed the users rather than draining TaskChangeTracker itself: the same drain
 * also tells the open tabs (TaskNotifier), per user and including the users this
 * skips, so JmapPushSubscriber drains once and gives both the same list.
 */
final readonly class TaskStateCollector
{
    public function __construct(
        private TaskChangeReader        $reader,
        private CalendarAccountResolver $accounts,
        private UserRepository          $users,
    ) {}

    /**
     * @param list<int> $userIds as TaskChangeTracker::drain() gives them
     *
     * @return array<int, array<string, string>> accountId => type => state
     */
    public function statesFor(array $userIds): array
    {
        $changed = [];

        foreach ($userIds as $userId) {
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
