<?php

declare(strict_types=1);

namespace App\Jmap\Push;

use App\Entity\User\User;
use App\Jmap\Account\JmapAccounts;
use App\Repository\User\User\UserRepository;
use App\Service\Task\Change\TaskChangeReader;

/**
 * The task states to push since the last drain, per user and per account, so
 * PushDispatcher can send them beside the mail ones (#870).
 *
 * Tasks are in the account of their list (pl_mail#923), so the StateChange
 * names every account that holds lists: the local one always, and each mail
 * account or connection with lists of its own. The state is the user's, the
 * same in each; a client told about an account it has nothing new in reads
 * an empty Task/changes.
 *
 * Handed the users rather than draining TaskChangeTracker itself: the same drain
 * also tells the open tabs (TaskNotifier), per user, so JmapPushSubscriber
 * drains once and gives both the same list.
 */
final readonly class TaskStateCollector
{
    public function __construct(
        private TaskChangeReader $reader,
        private JmapAccounts     $accounts,
        private UserRepository   $users,
    ) {}

    /**
     * @param list<int> $userIds as TaskChangeTracker::drain() gives them
     *
     * @return array<int, array<string, array<string, string>>> userId => accountId => type => state
     */
    public function statesFor(array $userIds): array
    {
        $changed = [];

        foreach ($userIds as $userId) {
            $user = $this->users->find($userId);

            if (false === $user instanceof User) {
                continue;
            }

            $states = $this->states($userId);

            foreach ($this->accounts->holdings($user) as $accountId => $held) {
                // A mailbox shared with them is reported from its owner's
                // changes, which PushDispatcher passes on to its members.
                if (true === $held->tasks && false === $held->owner->isShared()) {
                    $changed[$userId][$accountId] = $states;
                }
            }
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
