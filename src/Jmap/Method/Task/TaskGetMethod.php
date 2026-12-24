<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\DTO\Task\TaskQueryFilter;
use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Mapper\TaskMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Task\TaskJmapRepository;
use App\Security\Policy\RequiresFeature;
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
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskGetMethod implements JmapMethod
{
    /** core's maxObjectsInGet. */
    private const int MAX_OBJECTS = 500;

    public function __construct(
        private JmapAccounts            $accounts,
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
        $owner      = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);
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
        $state = $this->changes->taskState((int) $owner->actingUser($context->user)->id);
        $zone  = $this->time->zoneFor($owner->actingUser($context->user));

        $wanted = [];

        if (null === $ids) {
            $wanted = array_map('strval', $this->tasks->queryIds(
                $owner->actingUser($context->user),
                new TaskQueryFilter()->inLists($this->accounts->taskListIdsOf($owner->actingUser($context->user), $owner)),
                [],
            ));
        } else {
            foreach ($ids as $id) {
                $wanted[] = $context->resolveId((string) $id) ?? (string) $id;
            }
        }

        $found = $this->tasks->findOwnedByIds(
            $owner->actingUser($context->user),
            array_values(array_map('intval', array_filter($wanted, ctype_digit(...)))),
        );

        $list     = [];
        $notFound = [];

        foreach ($wanted as $id) {
            $task = true === ctype_digit($id) ? ($found[(int) $id] ?? null) : null;

            // A task on another account's list is not in this account.
            if (null === $task || false === $owner->owns($task->taskList)) {
                $notFound[] = $id;

                continue;
            }

            $list[] = $this->mapper->toJmap($task, $zone, $properties);
        }

        return [
            'accountId' => $owner->id(),
            'state'     => $state,
            'list'      => $list,
            'notFound'  => $notFound,
        ];
    }
}
