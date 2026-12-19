<?php

declare(strict_types=1);

namespace App\Service\Task;

use App\Entity\Mail\Account;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Repository\Task\TaskListRepository;
use App\Service\Mail\MailboxAccess;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The task lists a person reaches through mailboxes shared with them (#1023),
 * as SharedCalendars does for calendars: a shared mailbox's lists are those
 * whose account is the mailbox and whose owner is its owner. Read opens them;
 * Organize changes their tasks. Nothing while team features are off.
 *
 * Per request, like MailboxAccess.
 */
final class SharedTaskLists implements ResetInterface
{
    /** @var array<int, list<SharedTaskList>> */
    private array $byUser = [];

    public function __construct(
        private readonly MailboxAccess      $access,
        private readonly TaskListRepository $lists,
    ) {
    }

    public function reset(): void
    {
        $this->byUser = [];
    }

    /** @return list<SharedTaskList> */
    public function all(User $user): array
    {
        if (null === $user->id) {
            return [];
        }

        if (isset($this->byUser[$user->id])) {
            return $this->byUser[$user->id];
        }

        $rights = [];

        foreach ($this->access->sharedWith($user) as $entry) {
            $rights[(int) $entry['account']->id] = $entry['rights'];
        }

        $shared = [];

        foreach ($this->lists->findForSharedAccounts(array_keys($rights)) as $list) {
            /** @var Account $account findForSharedAccounts() joins it */
            $account  = $list->account;
            $shared[] = new SharedTaskList(
                $list,
                $account,
                $rights[(int) $account->id]->mayOrganize() && false === $list->isReadOnly,
            );
        }

        return $this->byUser[$user->id] = $shared;
    }

    public function find(User $user, int $listId): ?SharedTaskList
    {
        foreach ($this->all($user) as $shared) {
            if ((int) $shared->list->id === $listId) {
                return $shared;
            }
        }

        return null;
    }

    public function mayRead(User $user, TaskList $list): bool
    {
        return null !== $list->id && null !== $this->find($user, $list->id);
    }

    public function mayEdit(User $user, TaskList $list): bool
    {
        return null !== $list->id && true === $this->find($user, $list->id)?->editable;
    }
}
