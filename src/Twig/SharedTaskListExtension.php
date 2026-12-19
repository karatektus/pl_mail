<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Service\Task\SharedTaskList;
use App\Service\Task\SharedTaskLists;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `shared_task_list(list)`: the shared mailbox a task list reaches the reader
 * through (#1023), or null for their own. `task_list_locked(list)`: whether the
 * reader may not change its tasks — a read-only mirror, or a shared mailbox's
 * list they may only read. Drawing only; every route checks again.
 */
final class SharedTaskListExtension extends AbstractExtension
{
    public function __construct(
        private readonly SharedTaskLists $shared,
        private readonly Security        $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('shared_task_list', $this->sharedList(...)),
            new TwigFunction('task_list_locked', $this->locked(...)),
        ];
    }

    public function sharedList(?TaskList $list): ?SharedTaskList
    {
        $user = $this->security->getUser();

        if (null === $list?->id || false === $user instanceof User || $list->usr === $user) {
            return null;
        }

        return $this->shared->find($user, $list->id);
    }

    public function locked(?TaskList $list): bool
    {
        if (null === $list || true === $list->isReadOnly) {
            return true;
        }

        $shared = $this->sharedList($list);

        return null !== $shared && false === $shared->editable;
    }
}
