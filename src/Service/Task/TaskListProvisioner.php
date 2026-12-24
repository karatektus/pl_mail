<?php

declare(strict_types=1);

namespace App\Service\Task;

use App\Entity\Calendar\Calendar;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Repository\Task\TaskListRepository;
use App\Service\User\OncePerUser;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Makes sure a user has a list for a task to land in.
 *
 * On first need rather than on user creation or in a migration. Nobody who never
 * opens the pane needs a row, and "every user has one" kept true by a backfill
 * would have to be kept true again by every path that creates a user.
 *
 * Two requests can both be that first need. A unique index already refuses a
 * second default, which was an error for whoever came second (#1273), so it is
 * created through OncePerUser. Creating it flushes.
 */
final readonly class TaskListProvisioner
{
    public function __construct(
        private TaskListRepository  $lists,
        private OncePerUser         $once,
        private TranslatorInterface $translator,
    ) {}

    /**
     * Where a new task goes when nothing else was picked: the list the user chose
     * for it (User::SETTING_TASKS_ADD_TO) while it is theirs and writable, and the
     * default list otherwise, which is always both.
     */
    public function landingFor(User $user): TaskList
    {
        $id     = $user->tasksAddToListId;
        $chosen = null === $id ? null : $this->lists->findOwned($user, $id);

        return null !== $chosen && false === $chosen->isReadOnly ? $chosen : $this->defaultFor($user);
    }

    /**
     * The name is seed data, written once in the user's own locale and theirs to
     * rename from then on — CalendarProvisioner's reasoning.
     */
    public function defaultFor(User $user): TaskList
    {
        return $this->once->findOrCreate(
            $user,
            fn (): ?TaskList => $this->lists->findDefaultForUser($user),
            fn (): TaskList => $this->newDefault($user),
        )[0];
    }

    private function newDefault(User $user): TaskList
    {
        $list            = new TaskList();
        $list->usr       = $user;
        $list->name      = $this->translator->trans('tasks.default_list', [], null, $user->locale);
        $list->isDefault = true;
        $list->color     = Calendar::COLORS[0];

        return $list;
    }
}
