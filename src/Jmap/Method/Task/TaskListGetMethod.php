<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Mapper\TaskListMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Task\TaskListRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Task\Change\TaskChangeReader;
use App\Service\Task\TaskListProvisioner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "TaskList/get" (draft-ietf-jmap-tasks §4.1, #870). ids = null is every list
 * the user has, in their order.
 *
 * Each list is in the account of its Owner: a Microsoft To Do list in its mail
 * account's, a CalDAV one in its connection's, the user's own in `local`.
 * Somebody else's list, or another account's, is notFound.
 *
 * A user who has never opened the pane has no list yet, and is given the
 * default here, as the pane gives it: a client with no list has nowhere to put
 * the first task, and the draft expects one list to be the default.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskListGetMethod implements JmapMethod
{
    public function __construct(
        private JmapAccounts            $accounts,
        private TaskListRepository      $lists,
        private TaskListProvisioner     $provisioner,
        private TaskListMapper          $mapper,
        private TaskChangeReader        $changes,
        private EntityManagerInterface  $em,
    ) {}

    public function name(): string
    {
        return 'TaskList/get';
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

        $landing = $this->provisioner->landingFor($owner->actingUser($context->user));

        if (null === $landing->id) {
            $this->em->flush();
        }

        $list     = [];
        $notFound = [];

        if (null === $ids) {
            foreach ($this->lists->findForUser($owner->actingUser($context->user)) as $taskList) {
                if (false === $owner->owns($taskList)) {
                    continue;
                }

                $list[] = $this->mapper->toJmap($taskList, $landing, $properties);
            }
        } else {
            foreach ($ids as $id) {
                $id       = $context->resolveId((string) $id) ?? (string) $id;
                $taskList = true === ctype_digit($id) ? $this->lists->findOwned($owner->actingUser($context->user), (int) $id) : null;

                if (null === $taskList || false === $owner->owns($taskList)) {
                    $notFound[] = $id;

                    continue;
                }

                $list[] = $this->mapper->toJmap($taskList, $landing, $properties);
            }
        }

        return [
            'accountId' => $owner->id(),
            'state'     => $this->changes->listState((int) $owner->actingUser($context->user)->id),
            'list'      => $list,
            'notFound'  => $notFound,
        ];
    }
}
