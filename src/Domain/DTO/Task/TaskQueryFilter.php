<?php

declare(strict_types=1);

namespace App\Domain\DTO\Task;

use DateTimeImmutable;

/**
 * One Task/query FilterCondition, read and checked (#870).
 *
 * `$parentId` is three-way, as the property it filters on: not asked about,
 * null — top-level tasks only — or one task's steps. `$filtersParent` says
 * which of the first two a null means.
 */
final readonly class TaskQueryFilter
{
    /**
     * @param list<string>|null $progress
     */
    public function __construct(
        public ?int               $taskListId = null,
        public ?DateTimeImmutable $after = null,
        public ?DateTimeImmutable $before = null,
        public ?array             $progress = null,
        public ?string            $text = null,
        public ?string            $title = null,
        public ?string            $description = null,
        public ?string            $uid = null,
        public bool               $filtersParent = false,
        public ?int               $parentId = null,
    ) {}
}
