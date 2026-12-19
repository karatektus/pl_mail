<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\TaskListReadOnlyException;
use App\Entity\Task\Task;
use App\Entity\Task\TaskList;
use App\Infrastructure\Messaging\Message\SyncTaskListMessage;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\Owner;
use App\Jmap\Mapper\TaskMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\Task\JmapTaskWriter;
use App\Repository\Task\TaskJmapRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Calendar\CalendarTimeResolver;
use App\Service\Task\Change\TaskChangeReader;
use App\Service\Task\TaskWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Task/set" (draft-ietf-jmap-tasks §5.3, #870).
 *
 * Every write goes through TaskWriter, by way of JmapTaskWriter, so a task
 * changed on a phone is marked as owed to its remote exactly as one changed in
 * the browser is, and a sync is asked for straight after, as TaskController
 * asks: at most one message per synced list, after the flush.
 *
 * Each create is flushed on its own, so a later create in the same call can name
 * it as its parent by creation id — a task and its steps, made in one request.
 *
 * Destroying a task takes its steps with it, as it does in the browser; one the
 * remote still holds stays as a row until the remote has heard, and is gone to
 * every reader at once.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskSetMethod implements JmapMethod
{
    /** What a create answers with: what the server set, and what a client may not have said. */
    private const array CREATED_PROPERTIES = ['uid', 'taskListIds', 'sortOrder', 'progress', 'created', 'updated'];

    public function __construct(
        private JmapAccounts            $accounts,
        private TaskJmapRepository      $tasks,
        private JmapTaskWriter          $jmapWriter,
        private TaskWriter              $writer,
        private TaskMapper              $mapper,
        private TaskChangeReader        $changes,
        private CalendarTimeResolver    $time,
        private EntityManagerInterface  $em,
        private MessageBusInterface     $bus,
    ) {}

    public function name(): string
    {
        return 'Task/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $owner    = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        // A shared mailbox's (#1073): written only by those who may organize it.
        if (false === $owner->writable) {
            throw new MethodException('forbidden', 'Your access to this shared mailbox does not allow this.');
        }
        $oldState = $this->changes->taskState((int) $owner->actingUser($context->user)->id);
        $ifInState = $arguments['ifInState'] ?? null;

        if (is_string($ifInState) && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The tasks have changed since that state.');
        }

        /** @var array<int, TaskList> $touched */
        $touched = [];

        [$created, $notCreated]     = $this->creates($context, $owner, $arguments['create'] ?? null, $touched);
        [$updated, $notUpdated]     = $this->updates($context, $owner, $arguments['update'] ?? null, $touched);
        [$destroyed, $notDestroyed] = $this->destroys($context, $owner, $arguments['destroy'] ?? null, $touched);

        $this->em->flush();

        foreach ($touched as $list) {
            if (true === $list->isSynced()) {
                $this->bus->dispatch(new SyncTaskListMessage((int) $list->id));
            }
        }

        return [
            'accountId'    => $owner->id(),
            'oldState'     => $oldState,
            'newState'     => $this->changes->taskState((int) $owner->actingUser($context->user)->id),
            'created'      => [] === $created ? new \stdClass() : $created,
            'notCreated'   => [] === $notCreated ? new \stdClass() : $notCreated,
            'updated'      => [] === $updated ? new \stdClass() : $updated,
            'notUpdated'   => [] === $notUpdated ? new \stdClass() : $notUpdated,
            'destroyed'    => $destroyed,
            'notDestroyed' => [] === $notDestroyed ? new \stdClass() : $notDestroyed,
        ];
    }

    /**
     * @param array<int, TaskList> $touched
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function creates(JmapContext $context, Owner $owner, mixed $create, array &$touched): array
    {
        if (null === $create) {
            return [[], []];
        }

        if (false === is_array($create)) {
            throw new MethodException('invalidArguments', '"create" must be an object.');
        }

        $created = $notCreated = [];
        $zone    = $this->time->zoneFor($owner->actingUser($context->user));

        foreach ($create as $creationId => $properties) {
            $creationId = (string) $creationId;

            if (false === is_array($properties)) {
                $notCreated[$creationId] = ['type' => 'invalidProperties', 'description' => 'Each create must be an object.'];

                continue;
            }

            try {
                $task = $this->jmapWriter->create($owner->actingUser($context->user), $this->resolveIds($properties, $context), $owner);
            } catch (MethodException $exception) {
                $notCreated[$creationId] = $exception->toError();

                continue;
            }

            $this->em->flush();

            $touched[(int) $task->taskList->id] = $task->taskList;
            $context->recordCreatedId($creationId, (string) $task->id);

            $created[$creationId] = $this->mapper->toJmap($task, $zone, self::CREATED_PROPERTIES);
        }

        return [$created, $notCreated];
    }

    /**
     * @param array<int, TaskList> $touched
     *
     * @return array{0: array<string, null>, 1: array<string, mixed>}
     */
    private function updates(JmapContext $context, Owner $owner, mixed $update, array &$touched): array
    {
        if (null === $update) {
            return [[], []];
        }

        if (false === is_array($update)) {
            throw new MethodException('invalidArguments', '"update" must be an object.');
        }

        $updated = $notUpdated = [];

        foreach ($update as $id => $patch) {
            $id   = (string) $id;
            $task = $this->find($context, $owner, $id);

            if (null === $task) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such Task.'];

                continue;
            }

            if (false === is_array($patch)) {
                $notUpdated[$id] = ['type' => 'invalidPatch', 'description' => 'Each update must be an object.'];

                continue;
            }

            $from = $task->taskList;

            try {
                $this->jmapWriter->update($owner->actingUser($context->user), $task, $this->resolveIds($patch, $context));
            } catch (MethodException $exception) {
                $notUpdated[$id] = $exception->toError();

                continue;
            }

            // A move owes the list it left a sync too: its remote still holds the task.
            $touched[(int) $from->id]           = $from;
            $touched[(int) $task->taskList->id] = $task->taskList;

            $updated[$id] = null;
        }

        return [$updated, $notUpdated];
    }

    /**
     * @param array<int, TaskList> $touched
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function destroys(JmapContext $context, Owner $owner, mixed $destroy, array &$touched): array
    {
        if (null === $destroy) {
            return [[], []];
        }

        if (false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        $destroyed = $notDestroyed = [];

        foreach ($destroy as $id) {
            $id   = (string) $id;
            $task = $this->find($context, $owner, $id);

            if (null === $task) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such Task.'];

                continue;
            }

            try {
                $this->writer->delete($task);
            } catch (TaskListReadOnlyException) {
                $notDestroyed[$id] = ['type' => 'forbidden', 'description' => 'That task list is read-only; it mirrors somewhere that does not accept writes.'];

                continue;
            }

            $touched[(int) $task->taskList->id] = $task->taskList;
            $destroyed[]                        = $id;
        }

        return [$destroyed, $notDestroyed];
    }

    private function find(JmapContext $context, Owner $owner, string $id): ?Task
    {
        $id = $context->resolveId($id) ?? $id;

        $task = true === ctype_digit($id) ? $this->tasks->findOneOwned($owner->actingUser($context->user), (int) $id) : null;

        // Another account's task is notFound here, as on Task/get.
        return null !== $task && true === $owner->owns($task->taskList) ? $task : null;
    }

    /**
     * Creation ids a client may use for a list or a parent made earlier in the
     * same request, swapped for the ids they became.
     *
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private function resolveIds(array $properties, JmapContext $context): array
    {
        if (is_string($properties['plmail.org:parentId'] ?? null)) {
            $properties['plmail.org:parentId'] = $context->resolveId($properties['plmail.org:parentId']) ?? $properties['plmail.org:parentId'];
        }

        if (is_array($properties['taskListIds'] ?? null)) {
            $resolved = [];

            foreach ($properties['taskListIds'] as $listId => $value) {
                $resolved[$context->resolveId((string) $listId) ?? (string) $listId] = $value;
            }

            $properties['taskListIds'] = $resolved;
        }

        return $properties;
    }
}
