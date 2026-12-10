<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\Owner;
use App\Jmap\Mapper\TaskListMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Task\TaskJmapRepository;
use App\Repository\Task\TaskListRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Task\Change\TaskChangeReader;
use App\Service\Task\TaskListProvisioner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "TaskList/set" (draft-ietf-jmap-tasks §4.3, #870).
 *
 * The rules TaskController holds the web's Lists dialog to, for the same lists:
 * a synced list's name is its remote's, so a rename is refused, while its colour
 * and place are plMail's own and may change; the default list and a synced one
 * cannot be destroyed. A list that still holds tasks is destroyed only with
 * `onDestroyRemoveTasks`, the draft's `taskListHasTask` otherwise.
 *
 * `onSuccessSetIsDefault` chooses where new tasks land, the web's "add new tasks
 * here" (User::SETTING_TASKS_ADD_TO), refused for a read-only list as there.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskListSetMethod implements JmapMethod
{
    private const array WRITABLE = ['name', 'color', 'sortOrder'];

    /** The ones a client may echo back unchanged. */
    private const array READ_ONLY = [
        'id', 'description', 'isSubscribed', 'isVisible', 'isDefault', 'timeZone', 'defaultAlertsWithTime',
        'defaultAlertsWithoutTime', 'shareWith', 'myRights', 'plmail.org:isSynced',
    ];

    public function __construct(
        private JmapAccounts            $accounts,
        private TaskListRepository      $lists,
        private TaskJmapRepository      $tasks,
        private TaskListProvisioner     $provisioner,
        private TaskListMapper          $mapper,
        private TaskChangeReader        $changes,
        private EntityManagerInterface  $em,
    ) {}

    public function name(): string
    {
        return 'TaskList/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $owner     = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        // A shared mailbox's lists (#1073) are its owner's to arrange.
        if (true === $owner->isShared()) {
            throw new MethodException('forbidden', 'Task lists of a shared mailbox are arranged by its owner.');
        }
        $user      = $context->user;
        $oldState  = $this->changes->listState((int) $user->id);
        $ifInState = $arguments['ifInState'] ?? null;

        if (is_string($ifInState) && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The task lists have changed since that state.');
        }

        $created = $notCreated = $updated = $notUpdated = $destroyed = $notDestroyed = [];

        foreach ($this->objects($arguments['create'] ?? null, 'create') as $creationId => $properties) {
            $creationId = (string) $creationId;

            // A list made here is plMail's own, which is the local account's;
            // a mail account's or a connection's lists are the remote's to make.
            if (false === $owner->isLocal()) {
                $notCreated[$creationId] = ['type' => 'forbidden', 'description' => sprintf('Task lists are created in the "%s" account.', Owner::LOCAL)];

                continue;
            }

            try {
                $list = $this->create($user, $properties);
            } catch (MethodException $exception) {
                $notCreated[$creationId] = $exception->toError();

                continue;
            }

            $this->em->flush();
            $context->recordCreatedId($creationId, (string) $list->id);
            $created[$creationId] = ['id' => (string) $list->id, 'sortOrder' => $list->sortOrder, 'isDefault' => false];
        }

        foreach ($this->objects($arguments['update'] ?? null, 'update') as $id => $patch) {
            $id   = (string) $id;
            $list = $this->find($context, $owner, $id);

            if (null === $list) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such TaskList.'];

                continue;
            }

            try {
                $this->update($user, $list, $patch);
            } catch (MethodException $exception) {
                $this->em->refresh($list);
                $notUpdated[$id] = $exception->toError();

                continue;
            }

            $updated[$id] = null;
        }

        $destroy = $arguments['destroy'] ?? null;

        if (null !== $destroy && false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        foreach ($destroy ?? [] as $id) {
            $id    = (string) $id;
            $list  = $this->find($context, $owner, $id);
            $error = null === $list ? ['type' => 'notFound', 'description' => 'No such TaskList.'] : $this->refuseDestroy($list, true === ($arguments['onDestroyRemoveTasks'] ?? false));

            if (null !== $error || null === $list) {
                $notDestroyed[$id] = $error;

                continue;
            }

            $this->em->remove($list);
            $destroyed[] = $id;
        }

        $this->em->flush();

        $default = $arguments['onSuccessSetIsDefault'] ?? null;

        if (null !== $default) {
            $this->setDefault($context, $owner, (string) $default, [...array_values(array_map('strval', array_column(array_values($created), 'id'))), ...array_keys($updated)]);
        }

        return [
            'accountId'    => $owner->id(),
            'oldState'     => $oldState,
            'newState'     => $this->changes->listState((int) $user->id),
            'created'      => [] === $created ? new \stdClass() : $created,
            'notCreated'   => [] === $notCreated ? new \stdClass() : $notCreated,
            'updated'      => [] === $updated ? new \stdClass() : $updated,
            'notUpdated'   => [] === $notUpdated ? new \stdClass() : $notUpdated,
            'destroyed'    => $destroyed,
            'notDestroyed' => [] === $notDestroyed ? new \stdClass() : $notDestroyed,
        ];
    }

    /** @param array<string, mixed> $properties */
    private function create(User $user, array $properties): TaskList
    {
        $this->assertVocabulary($properties, []);

        if (false === array_key_exists('name', $properties)) {
            throw $this->invalid('name', 'A task list needs a name.');
        }

        $list            = new TaskList();
        $list->usr       = $user;
        $list->name      = $this->listName($properties['name']);
        $list->sortOrder = $this->lists->nextSortOrder($user);

        $this->applyLook($list, $properties);
        $this->em->persist($list);

        return $list;
    }

    /** @param array<string, mixed> $patch */
    private function update(User $user, TaskList $list, array $patch): void
    {
        $this->assertVocabulary($patch, $this->mapper->toJmap($list, $this->provisioner->landingFor($user)));

        if (true === array_key_exists('name', $patch)) {
            $name = $this->listName($patch['name']);

            // TaskController::listSave()'s rule: the remote owns a synced list's name.
            if ($name !== $list->name && false === $list->isManagedLocally()) {
                throw new MethodException('forbidden', 'This list mirrors a remote one, whose name is the remote\'s.', ['properties' => ['name']]);
            }

            $list->name = $name;
        }

        $this->applyLook($list, $patch);
    }

    /** @param array<string, mixed> $properties */
    private function applyLook(TaskList $list, array $properties): void
    {
        if (true === array_key_exists('color', $properties)) {
            $color = $properties['color'];

            if (false === is_string($color) || 1 !== preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                throw $this->invalid('color', '"color" is #rrggbb.');
            }

            $list->color = strtolower($color);
        }

        if (true === array_key_exists('sortOrder', $properties)) {
            if (false === is_int($properties['sortOrder']) || $properties['sortOrder'] < 0) {
                throw $this->invalid('sortOrder', '"sortOrder" is a number of 0 or more.');
            }

            $list->sortOrder = $properties['sortOrder'];
        }
    }

    /** @return array<string, string>|null */
    private function refuseDestroy(TaskList $list, bool $removeTasks): ?array
    {
        if (true === $list->isDefault || false === $list->isManagedLocally()) {
            return ['type' => 'forbidden', 'description' => 'The default list and a list that mirrors a remote one cannot be destroyed.'];
        }

        if (false === $removeTasks && true === $this->tasks->listHasTasks($list)) {
            return ['type' => 'taskListHasTask', 'description' => 'The list still holds tasks; pass onDestroyRemoveTasks to destroy them with it.'];
        }

        return null;
    }

    /** @param list<string> $written ids this call created or updated */
    private function setDefault(JmapContext $context, Owner $owner, string $id, array $written): void
    {
        $id   = $context->resolveId($id) ?? $id;
        $list = true === ctype_digit($id) ? $this->lists->findOwned($context->user, (int) $id) : null;

        // RFC 8620 §5.3's onSuccess rule: only an id this call wrote successfully.
        if (null === $list || false === $owner->owns($list) || false === in_array($id, $written, true) || true === $list->isReadOnly) {
            return;
        }

        $context->user->setSetting(User::SETTING_TASKS_ADD_TO, $list->id);
        $this->em->flush();
    }

    /** @return array<array-key, array<string, mixed>> keys as sent, which PHP turns into integers when numeric */
    private function objects(mixed $objects, string $argument): iterable
    {
        if (null === $objects) {
            return [];
        }

        if (false === is_array($objects)) {
            throw new MethodException('invalidArguments', sprintf('"%s" must be an object.', $argument));
        }

        $valid = [];

        foreach ($objects as $key => $value) {
            $valid[$key] = is_array($value) ? $value : [];
        }

        return $valid;
    }

    private function find(JmapContext $context, Owner $owner, string $id): ?TaskList
    {
        $id = $context->resolveId($id) ?? $id;

        $list = true === ctype_digit($id) ? $this->lists->findOwned($context->user, (int) $id) : null;

        return null !== $list && true === $owner->owns($list) ? $list : null;
    }

    private function listName(mixed $name): string
    {
        $name = is_string($name) ? mb_substr(trim($name), 0, 120) : '';

        if ('' === $name) {
            throw $this->invalid('name', 'A task list needs a name.');
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $current
     */
    private function assertVocabulary(array $properties, array $current): void
    {
        $refused = [];

        foreach ($properties as $property => $value) {
            $property = (string) $property;

            if (true === in_array($property, self::WRITABLE, true)) {
                continue;
            }

            if (true === in_array($property, self::READ_ONLY, true) && true === array_key_exists($property, $current) && $current[$property] === $value) {
                continue;
            }

            $refused[] = $property;
        }

        if ([] !== $refused) {
            throw new MethodException('invalidProperties', sprintf('Not settable on a TaskList: %s.', implode(', ', $refused)), ['properties' => $refused]);
        }
    }

    private function invalid(string $property, string $why): MethodException
    {
        return new MethodException('invalidProperties', $why, ['properties' => [$property]]);
    }
}
