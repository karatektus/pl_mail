<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\DTO\Task\TaskQueryFilter;
use App\Jmap\Account\CalendarAccountResolver;
use App\Jmap\Mapper\TaskMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Task\TaskJmapRepository;
use App\Service\Calendar\CalendarTimeResolver;
use App\Service\Task\Change\TaskChangeReader;

/**
 * "Task/get" (draft-ietf-jmap-tasks §5.1, #870).
 *
 * ids = null is every task the user has, steps and finished entries included,
 * which is what a phone's first sync wants. A plMail repeating task is one row,
 * so there are no overrides to cut down and `recurrenceOverridesBefore`/`After`
 * change nothing; nor does `timeZone`, since every date goes out in the zone it
 * was set in (TaskMapper).
 */
final readonly class TaskGetMethod implements JmapMethod
{
    /** core's maxObjectsInGet. */
    private const int MAX_OBJECTS = 500;

    public function __construct(
        private CalendarAccountResolver $accountResolver,
        private TaskJmapRepository      $tasks,
        private TaskMapper              $mapper,
        private TaskChangeReader        $changes,
        private CalendarTimeResolver    $time,
    ) {}

    public function name(): string
    {
        return 'Task/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account    = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null);
        $properties = $arguments['properties'] ?? null;
        $ids        = $arguments['ids'] ?? null;

        if (null !== $properties && false === is_array($properties)) {
            throw new MethodException('invalidArguments', '"properties" must be an array or null.');
        }

        if (null !== $ids && false === is_array($ids)) {
            throw new MethodException('invalidArguments', '"ids" must be an array or null.');
        }

        if (null !== $ids && count($ids) > self::MAX_OBJECTS) {
            throw new MethodException('requestTooLarge', sprintf('At most %d ids at once.', self::MAX_OBJECTS));
        }

        // Read before the rows, so a change between the two is fetched again
        // next time rather than missed.
        $state = $this->changes->taskState((int) $context->user->id);
        $zone  = $this->time->zoneFor($context->user);

        $wanted = [];

        if (null === $ids) {
            $wanted = array_map('strval', $this->tasks->queryIds($context->user, new TaskQueryFilter(), []));
        } else {
            foreach ($ids as $id) {
                $wanted[] = $context->resolveId((string) $id) ?? (string) $id;
            }
        }

        $found = $this->tasks->findOwnedByIds(
            $context->user,
            array_values(array_map('intval', array_filter($wanted, ctype_digit(...)))),
        );

        $list     = [];
        $notFound = [];

        foreach ($wanted as $id) {
            $task = true === ctype_digit($id) ? ($found[(int) $id] ?? null) : null;

            if (null === $task) {
                $notFound[] = $id;

                continue;
            }

            $list[] = $this->mapper->toJmap($task, $zone, $properties);
        }

        return [
            'accountId' => (string) $account->id,
            'state'     => $state,
            'list'      => $list,
            'notFound'  => $notFound,
        ];
    }
}
