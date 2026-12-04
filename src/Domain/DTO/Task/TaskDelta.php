<?php

declare(strict_types=1);

namespace App\Domain\DTO\Task;

/**
 * What changed about a user's tasks, or their lists, between two state tokens:
 * the three partitions a `/changes` answer is made of.
 */
final readonly class TaskDelta
{
    /**
     * @param list<string> $created
     * @param list<string> $updated
     * @param list<string> $destroyed
     */
    public function __construct(
        public string $oldState,
        public string $newState,
        public bool   $hasMoreChanges,
        public array  $created = [],
        public array  $updated = [],
        public array  $destroyed = [],
    ) {}
}
