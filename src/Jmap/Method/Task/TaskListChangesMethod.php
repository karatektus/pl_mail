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
use App\Security\Policy\RequiresFeature;
use App\Service\Task\Change\TaskChangeReader;

/**
 * "TaskList/changes" (#870), from task_change_log.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskListChangesMethod implements JmapMethod
{
    public function __construct(
        private JmapAccounts            $accounts,
        private TaskChangeReader        $changes,
    ) {}

    public function name(): string
    {
        return 'TaskList/changes';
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
            $delta = $this->changes->listChanges((int) $owner->actingUser($context->user)->id, $sinceState, $maxChanges);
        } catch (CalendarStateTokenException $e) {
            throw new MethodException('cannotCalculateChanges', $e->getMessage());
        }

        $ownerOf = $this->accounts->taskListOwners($owner->actingUser($context->user));

        return [
            'accountId'      => $owner->id(),
            'oldState'       => $delta->oldState,
            'newState'       => $delta->newState,
            'hasMoreChanges' => $delta->hasMoreChanges,
        ] + OwnedChanges::for($owner, $delta->created, $delta->updated, $delta->destroyed, $ownerOf);
    }
}
