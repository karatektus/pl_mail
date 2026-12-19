<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\CalendarStateTokenException;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\OwnedChanges;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Task\TaskRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Task\Change\TaskChangeReader;

/**
 * "Task/changes" (#870), from task_change_log.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskChangesMethod implements JmapMethod
{
    public function __construct(
        private JmapAccounts            $accounts,
        private TaskChangeReader        $changes,
        private TaskRepository          $tasks,
    ) {}

    public function name(): string
    {
        return 'Task/changes';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $owner      = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);
        $sinceState = $arguments['sinceState'] ?? null;
        $maxChanges = $arguments['maxChanges'] ?? null;

        if (false === is_string($sinceState)) {
            throw new MethodException('invalidArguments', '"sinceState" is required.');
        }

        if (null !== $maxChanges && false === is_int($maxChanges)) {
            throw new MethodException('invalidArguments', '"maxChanges" must be a number.');
        }

        try {
            $delta = $this->changes->taskChanges((int) $owner->actingUser($context->user)->id, $sinceState, $maxChanges);
        } catch (CalendarStateTokenException $e) {
            throw new MethodException('cannotCalculateChanges', $e->getMessage());
        }

        $ownerOf = $this->tasks->ownerAccountIdsOf($owner->actingUser($context->user), OwnedChanges::idsToPlace($delta->created, $delta->updated));

        return [
            'accountId'      => $owner->id(),
            'oldState'       => $delta->oldState,
            'newState'       => $delta->newState,
            'hasMoreChanges' => $delta->hasMoreChanges,
        ] + OwnedChanges::for($owner, $delta->created, $delta->updated, $delta->destroyed, $ownerOf);
    }
}
