<?php

declare(strict_types=1);

namespace App\Entity\Task;

use App\Domain\Enum\Calendar\CalendarChangeKind;
use App\Domain\Trait\TimestampableTrait;
use App\Repository\Task\TaskChangeLog\TaskChangeLogRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Append-only log of what happened to a user's task lists and tasks, and the
 * state token `TaskList/*` and `Task/*` count from (#870).
 *
 * calendar_change_log's shape, for calendar_change_log's reasons: a task list is
 * the user's rather than a mail account's, so jmap_change_log's
 * `(account_id, object_type)` key has nowhere to put it, and the autoincrement
 * key is the token. Not a row in calendar_change_log either, though the two
 * would fit: a calendar's CalDAV readers filter that table by collection, and a
 * task row among them would be a resource in no collection they know.
 *
 * Only JMAP reads it. A task list's CalDAV mirror is plMail as the client, and
 * no CalDAV client syncs tasks from plMail, so there is no per-collection reader
 * and no uid to keep for one: the index is the user's alone.
 *
 * A row with no task is about the list itself, as on the calendar side.
 *
 * The change kinds are CalendarChangeKind's three, reused rather than copied:
 * created, updated and destroyed mean the same here, and a second enum with the
 * same cases would be one more place for them to drift.
 */
#[ORM\Entity(repositoryClass: TaskChangeLogRepository::class)]
#[ORM\Table(name: 'task_change_log')]
#[ORM\Index(name: 'idx_task_change_log_user_sequence', columns: ['user_id', 'sequence'])]
#[ORM\HasLifecycleCallbacks]
class TaskChangeLog
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public private(set) ?int $sequence = null;

    #[ORM\Column(name: 'user_id')]
    public private(set) int $userId;

    /** The list the change happened in, or the list that changed. */
    #[ORM\Column(name: 'task_list_id')]
    public private(set) int $taskListId;

    /** Null when the row is about the list itself. */
    #[ORM\Column(name: 'task_id', nullable: true)]
    public private(set) ?int $taskId;

    #[ORM\Column(name: 'change_kind', length: 16, enumType: CalendarChangeKind::class)]
    public private(set) CalendarChangeKind $changeKind;

    public function __construct(int $userId, int $taskListId, ?int $taskId, CalendarChangeKind $changeKind)
    {
        $this->userId     = $userId;
        $this->taskListId = $taskListId;
        $this->taskId     = $taskId;
        $this->changeKind = $changeKind;
        $this->createdAt  = new DateTimeImmutable();
    }
}
