<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\DTO\Task\TaskQueryFilter;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Enum\Task\TaskStatus;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Mapper\TaskMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Task\TaskJmapRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Task\Change\TaskChangeReader;
use DateTimeImmutable;
use DateTimeZone;

/**
 * "Task/query" (draft-ietf-jmap-tasks §5.5, #870).
 *
 * The draft's filter conditions — inTaskList, after, before, progress, text,
 * title, description, uid — and `plmail.org:parentId`: null for top-level tasks
 * only, a task's id for its steps. A FilterOperator is refused: no client of
 * this server combines conditions yet, and an AND that half-worked would answer
 * with tasks the client did not ask for.
 *
 * `after` is against the due date and `before` against the start, falling back
 * to the due date for a task with none, which is the draft's "overlaps the
 * window" for a task. A day counts from its midnight in UTC.
 *
 * `expandRecurrences` is refused, as the Session says (maxExpandedQueryDuration
 * P0D): a plMail repeating task is one row that moves on when ticked.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskQueryMethod implements JmapMethod
{
    private const array CONDITIONS = ['inTaskList', 'after', 'before', 'progress', 'text', 'title', 'description', 'uid', 'plmail.org:parentId'];

    public function __construct(
        private JmapAccounts            $accounts,
        private TaskJmapRepository      $tasks,
        private TaskChangeReader        $changes,
    ) {}

    public function name(): string
    {
        return 'Task/query';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $owner = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        if (true === ($arguments['expandRecurrences'] ?? false)) {
            throw new MethodException('invalidArguments', 'Repeating tasks are not expanded on this server; a repeating task is one task that moves on when completed.');
        }

        $state = $this->changes->taskState((int) $owner->actingUser($context->user)->id);
        $ids   = $this->tasks->queryIds(
            $owner->actingUser($context->user),
            $this->filter($arguments['filter'] ?? null, $context)
                ->inLists($this->accounts->taskListIdsOf($owner->actingUser($context->user), $owner)),
            $this->sort($arguments['sort'] ?? null),
        );

        $total    = count($ids);
        $position = $this->position($arguments, $ids);
        $limit    = $arguments['limit'] ?? null;

        if (null !== $limit && (false === is_int($limit) || $limit < 0)) {
            throw new MethodException('invalidArguments', '"limit" must be a number of 0 or more.');
        }

        $page = array_slice($ids, $position, $limit);

        $result = [
            'accountId'           => $owner->id(),
            'queryState'          => $state,
            'canCalculateChanges' => false,
            'position'            => $position,
            'ids'                 => array_map('strval', $page),
        ];

        if (true === ($arguments['calculateTotal'] ?? false)) {
            $result['total'] = $total;
        }

        return $result;
    }

    private function filter(mixed $filter, JmapContext $context): TaskQueryFilter
    {
        if (null === $filter) {
            return new TaskQueryFilter();
        }

        if (false === is_array($filter)) {
            throw new MethodException('invalidArguments', '"filter" must be an object or null.');
        }

        if (true === array_key_exists('operator', $filter)) {
            throw new MethodException('unsupportedFilter', 'Combining conditions is not supported; send one FilterCondition.');
        }

        $unknown = array_diff(array_map('strval', array_keys($filter)), self::CONDITIONS);

        if ([] !== $unknown) {
            throw new MethodException('unsupportedFilter', sprintf('Not a condition this server knows: %s.', implode(', ', $unknown)));
        }

        $list = $filter['inTaskList'] ?? null;

        if (null !== $list) {
            $list = $context->resolveId((string) $list) ?? (string) $list;
        }

        $progress = $filter['progress'] ?? null;

        if (null !== $progress) {
            $progress = is_array($progress) ? $progress : [$progress];

            foreach ($progress as $value) {
                if (false === is_string($value) || null === TaskStatus::tryFrom($value)) {
                    throw new MethodException('unsupportedFilter', '"progress" is needs-action, in-process, completed or cancelled.');
                }
            }
        }

        $parent = $filter['plmail.org:parentId'] ?? null;

        if (null !== $parent) {
            $parent = $context->resolveId((string) $parent) ?? (string) $parent;
        }

        return new TaskQueryFilter(
            // An id that is not a number names no list, so it matches nothing.
            taskListId: null === $list ? null : (true === ctype_digit($list) ? (int) $list : 0),
            after: $this->utcDate($filter['after'] ?? null, 'after'),
            before: $this->utcDate($filter['before'] ?? null, 'before'),
            progress: null === $progress ? null : array_values($progress),
            text: $this->text($filter['text'] ?? null, 'text'),
            title: $this->text($filter['title'] ?? null, 'title'),
            description: $this->text($filter['description'] ?? null, 'description'),
            uid: $this->text($filter['uid'] ?? null, 'uid'),
            filtersParent: true === array_key_exists('plmail.org:parentId', $filter),
            parentId: null === $parent ? null : (true === ctype_digit($parent) ? (int) $parent : 0),
        );
    }

    /** @return list<array{0: string, 1: bool}> */
    private function sort(mixed $sort): array
    {
        if (null === $sort) {
            return [];
        }

        if (false === is_array($sort)) {
            throw new MethodException('invalidArguments', '"sort" must be an array or null.');
        }

        $comparators = [];

        foreach ($sort as $comparator) {
            $property = is_array($comparator) ? ($comparator['property'] ?? null) : null;

            if (false === is_string($property) || false === array_key_exists($property, TaskJmapRepository::SORTS)) {
                throw new MethodException('unsupportedSort', sprintf('Tasks sort by %s.', implode(', ', array_keys(TaskJmapRepository::SORTS))));
            }

            $comparators[] = [$property, false !== ($comparator['isAscending'] ?? true)];
        }

        return $comparators;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<int>            $ids
     */
    private function position(array $arguments, array $ids): int
    {
        $anchor = $arguments['anchor'] ?? null;

        if (null !== $anchor) {
            $at = array_search((int) $anchor, $ids, true);

            if (false === $at) {
                throw new MethodException('anchorNotFound', 'The anchor is not in the results.');
            }

            $offset = $arguments['anchorOffset'] ?? 0;

            return max(0, $at + (is_int($offset) ? $offset : 0));
        }

        $position = $arguments['position'] ?? 0;

        if (false === is_int($position)) {
            throw new MethodException('invalidArguments', '"position" must be a number.');
        }

        // RFC 8620 §5.5: a negative position counts from the end.
        return $position < 0 ? max(0, count($ids) + $position) : min($position, count($ids));
    }

    private function utcDate(mixed $value, string $condition): ?DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        $parsed = is_string($value)
            ? DateTimeImmutable::createFromFormat('!'.TaskMapper::UTC_DATE_TIME, $value, new DateTimeZone('UTC'))
            : false;

        if (false === $parsed) {
            throw new MethodException('unsupportedFilter', sprintf('"%s" is a UTCDateTime, such as 2026-12-02T00:00:00Z.', $condition));
        }

        return $parsed;
    }

    private function text(mixed $value, string $condition): ?string
    {
        if (null === $value) {
            return null;
        }

        if (false === is_string($value)) {
            throw new MethodException('unsupportedFilter', sprintf('"%s" is a string.', $condition));
        }

        return $value;
    }
}
