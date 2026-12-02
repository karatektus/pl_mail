<?php

declare(strict_types=1);

namespace App\Service\Task\Change;

/**
 * The users whose tasks changed since the last drain, for push (#870).
 *
 * StateManager's dirty set, for the log StateManager does not keep: filled by
 * TaskChangeLogListener once a flush has written its rows, emptied by
 * JmapPushSubscriber at the end of the request or message, which then reads the
 * tokens — after the flush, so a push never names a state that does not exist
 * yet.
 */
final class TaskChangeTracker
{
    /** @var array<int, true> */
    private array $users = [];

    public function touch(int $userId): void
    {
        $this->users[$userId] = true;
    }

    /** @return list<int> */
    public function drain(): array
    {
        $users       = array_keys($this->users);
        $this->users = [];

        return $users;
    }
}
