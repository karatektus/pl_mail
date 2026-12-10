<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Task\Task;
use App\Entity\Task\TaskAttachment;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Service\Task\SharedTaskLists;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may look at or change a task list's tasks (#1023), as CalendarVoter
 * does for calendars: the owner both, a member of a shared mailbox with Read
 * the first and with Organize the second. EDIT is about the tasks; the list
 * itself — renaming, ordering, deleting, transferring — stays on OWN. A
 * read-only list is refused to everybody's writes in TaskWriter.
 */
final class TaskVoter extends Voter
{
    public const string READ = 'TASK_READ';
    public const string EDIT = 'TASK_EDIT';

    public function __construct(private readonly SharedTaskLists $shared)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::READ, self::EDIT], true)
            && ($subject instanceof TaskList || $subject instanceof Task || $subject instanceof TaskAttachment);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (false === $user instanceof User) {
            $vote?->addReason('The request is not authenticated as a user.');

            return false;
        }

        $list = match (true) {
            $subject instanceof Task           => $subject->taskList,
            $subject instanceof TaskAttachment => $subject->task->taskList,
            default                            => $subject,
        };

        // A task or attachment is its list owner's, whoever wrote it; one that
        // is not is a row this check has no answer for.
        $owner = match (true) {
            $subject instanceof Task           => $subject->usr,
            $subject instanceof TaskAttachment => $subject->usr,
            default                            => $list->usr,
        };

        if ($owner !== $list->usr) {
            return false;
        }

        if ($list->usr === $user) {
            return true;
        }

        return self::READ === $attribute
            ? $this->shared->mayRead($user, $list)
            : $this->shared->mayEdit($user, $list);
    }
}
