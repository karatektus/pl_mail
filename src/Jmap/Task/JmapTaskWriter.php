<?php

declare(strict_types=1);

namespace App\Jmap\Task;

use App\Domain\DTO\Task\TaskDraft;
use App\Domain\Enum\Calendar\SyncState;
use App\Domain\Enum\Task\TaskStatus;
use App\Domain\Exception\TaskListReadOnlyException;
use App\Entity\Task\Task;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Jmap\Mapper\TaskMapper;
use App\Jmap\Protocol\Exception\MethodException;
use App\Repository\Task\TaskListRepository;
use App\Repository\Task\TaskRepository;
use App\Service\Calendar\CalendarTimeResolver;
use App\Service\Calendar\RecurrenceRuleConverter;
use App\Service\Task\TaskListProvisioner;
use App\Service\Task\TaskWriter;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use App\Jmap\Account\Owner;

/**
 * Turns a draft Task object from Task/set into a written task (#870).
 *
 * TaskWriter stays what a task change goes through: creating, adding a step,
 * ticking, moving and marking the row as owed to the remote all happen there,
 * so a task edited on a phone reaches Microsoft To Do or CalDAV exactly as one
 * edited in the browser does. What is left here is the protocol: reading the
 * draft's properties off the wire, and refusing what cannot be kept.
 *
 * **Unknown properties are refused, not dropped**, as JmapEventWriter refuses
 * them: a client whose `keywords` vanished in silence would believe they were
 * kept. Read-only properties a client echoes back unchanged are let through,
 * since a client that read a task and sends it back whole is doing nothing
 * wrong; changed, they are refused by name. Patch paths are refused too —
 * the whole property can always be sent instead.
 *
 * `progress` is applied last. Ticking a repeating task moves its dates on (see
 * TaskWriter::complete()), and a due date set in the same patch has to be the
 * one that moves, not one written over the move afterwards.
 */
final readonly class JmapTaskWriter
{
    /** @var list<string> */
    private const array WRITABLE = [
        'taskListIds',
        'title',
        'description',
        'start',
        'due',
        'timeZone',
        'showWithoutTime',
        'progress',
        'priority',
        'recurrenceRule',
        'alerts',
        'sortOrder',
        'plmail.org:parentId',
    ];

    /** @var list<string> */
    private const array READ_ONLY = [
        'id',
        '@type',
        'uid',
        'created',
        'updated',
        'progressUpdated',
        'relatedTo',
        'useDefaultAlerts',
        'plmail.org:occurrenceOf',
        'plmail.org:rrule',
    ];

    public function __construct(
        private TaskWriter              $writer,
        private TaskMapper              $mapper,
        private TaskRepository          $tasks,
        private TaskListRepository      $lists,
        private TaskListProvisioner     $provisioner,
        private CalendarTimeResolver    $time,
        private RecurrenceRuleConverter $recurrence,
        private EntityManagerInterface  $em,
    ) {}

    /**
     * @param array<string, mixed> $create ids in it already resolved from creation ids
     *
     * @throws MethodException
     */
    public function create(User $user, array $create, ?Owner $owner = null): Task
    {
        $uid = $create['uid'] ?? null;
        unset($create['uid']);

        $this->assertVocabulary($create, [
            '@type'            => 'Task',
            'useDefaultAlerts' => false,
        ]);

        $title    = $this->title($create['title'] ?? '');
        $this->progress($create);
        $parentId = $create['plmail.org:parentId'] ?? null;

        try {
            if (null !== $parentId) {
                $parent = $this->ownedTask($user, $parentId, 'plmail.org:parentId');

                if (true === array_key_exists('taskListIds', $create) && $this->listFrom($user, $create['taskListIds']) !== $parent->taskList) {
                    throw $this->invalid('taskListIds', 'A step is on the list of the task it is a step of.');
                }

                $this->assertInAccount($owner, $parent->taskList);

                $task = $this->writer->addStep($parent, $title);
            } else {
                if (false === array_key_exists('taskListIds', $create) && null !== $owner && false === $owner->isLocal()) {
                    // The default list is local, so it is the landing place
                    // only for a task created in the local account.
                    throw $this->invalid('taskListIds', 'Name the list: the default list is in the local account.');
                }

                $list = true === array_key_exists('taskListIds', $create)
                    ? $this->listFrom($user, $create['taskListIds'])
                    : $this->provisioner->landingFor($user);

                $this->assertInAccount($owner, $list);

                $task = $this->writer->create($user, $list, new TaskDraft($title));
            }
        } catch (TaskListReadOnlyException) {
            throw new MethodException('forbidden', 'That task list is read-only; it mirrors somewhere that does not accept writes.');
        }

        // Persisted by TaskWriter already, so a refusal from here on has to take
        // the row back out, or the next flush would keep half a task.
        try {
            if (null !== $uid) {
                $task->uid = $this->uid($task->taskList, $uid);
            }

            $this->apply($task, $create, $this->time->zoneFor($user), []);
            $this->applyProgress($task, $create);
        } catch (MethodException $exception) {
            $task->parent?->steps->removeElement($task);
            $this->em->remove($task);

            throw $exception;
        } catch (TaskListReadOnlyException) {
            throw new MethodException('forbidden', 'That task list is read-only; it mirrors somewhere that does not accept writes.');
        }

        return $task;
    }

    /**
     * @param array<string, mixed> $patch ids in it already resolved from creation ids
     *
     * @throws MethodException
     */
    public function update(User $user, Task $task, array $patch): void
    {
        $zone    = $this->time->zoneFor($user);
        $current = $this->mapper->toJmap($task, $zone);

        $this->assertVocabulary($patch, $current);

        if (true === array_key_exists('plmail.org:parentId', $patch) && $patch['plmail.org:parentId'] !== $current['plmail.org:parentId']) {
            throw $this->invalid('plmail.org:parentId', 'A step cannot be moved to another task, nor a task made a step.');
        }

        try {
            $this->writer->assertWritable($task->taskList);
        } catch (TaskListReadOnlyException) {
            throw new MethodException('forbidden', 'That task list is read-only; it mirrors somewhere that does not accept writes.');
        }

        // What can be refused without touching the row is refused first: the
        // move and the tick below cannot be taken back once they have run.
        $this->progress($patch);
        $to = true === array_key_exists('taskListIds', $patch) ? $this->listFrom($user, $patch['taskListIds']) : $task->taskList;

        if ($to !== $task->taskList && (true === $task->isStep() || true === $task->isOccurrence())) {
            throw $this->invalid('taskListIds', 'A step or a finished entry moves with its task.');
        }

        // The fields themselves are assigned one by one, so a refusal halfway
        // puts back what the database holds rather than flushing half a patch.
        try {
            $this->apply($task, $patch, $zone, $current);
        } catch (MethodException $exception) {
            $this->em->refresh($task);

            throw $exception;
        }

        try {
            if ($to !== $task->taskList) {
                $this->writer->move($task, $to);
            }

            $this->applyProgress($task, $patch);
            $this->writer->markEdited($task);
        } catch (TaskListReadOnlyException) {
            throw new MethodException('forbidden', 'That task list is read-only; it mirrors somewhere that does not accept writes.');
        }
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $current    the task as published; empty on a create
     */
    private function apply(Task $task, array $properties, DateTimeZone $ownerZone, array $current): void
    {
        if (true === array_key_exists('title', $properties)) {
            $task->title = $this->title($properties['title']);
        }

        if (true === array_key_exists('description', $properties)) {
            $description = $properties['description'];

            if (null !== $description && false === is_string($description)) {
                throw $this->invalid('description', '"description" is a string.');
            }

            $description = trim((string) $description);
            $task->notes = '' === $description ? null : $description;
        }

        if ([] !== array_intersect(['start', 'due', 'timeZone', 'showWithoutTime'], array_keys($properties))) {
            $this->applyDates($task, [...$current, ...$properties], $ownerZone);
        }

        if (true === array_key_exists('priority', $properties)) {
            $priority = $properties['priority'];

            if (false === is_int($priority) || $priority < 0 || $priority > 9) {
                throw $this->invalid('priority', '"priority" is a number from 0 to 9.');
            }

            $task->priority = $priority;
        }

        if (true === array_key_exists('recurrenceRule', $properties)) {
            $task->recurrenceRule = $this->rrule($properties['recurrenceRule']);
        }

        if (true === array_key_exists('alerts', $properties)) {
            $task->reminderAt = $this->reminder($task, $properties['alerts'], $ownerZone);
        }

        if (true === array_key_exists('sortOrder', $properties)) {
            if (false === is_int($properties['sortOrder']) || $properties['sortOrder'] < 0) {
                throw $this->invalid('sortOrder', '"sortOrder" is a number of 0 or more.');
            }

            $task->position = $properties['sortOrder'];
        }
    }

    /**
     * Exactly one of each pair of columns, as Task's docblock has it: a day
     * when the task shows without time, an instant otherwise, written in the
     * zone given or the owner's. A list that keeps the day only — Microsoft To
     * Do — keeps the day of the instant, as the web's editor does.
     *
     * @param array<string, mixed> $values the task as published, with the patch over it
     */
    private function applyDates(Task $task, array $values, DateTimeZone $ownerZone): void
    {
        $withoutTime = $values['showWithoutTime'] ?? false;

        if (false === is_bool($withoutTime)) {
            throw $this->invalid('showWithoutTime', '"showWithoutTime" is true or false.');
        }

        $zone = $ownerZone;
        $name = $values['timeZone'] ?? null;

        if (null !== $name) {
            if (false === is_string($name)) {
                throw $this->invalid('timeZone', '"timeZone" is an IANA zone name or null.');
            }

            try {
                $zone = new DateTimeZone($name);
            } catch (\Exception) {
                throw $this->invalid('timeZone', sprintf('"%s" is not a time zone this server knows.', $name));
            }
        }

        $due   = $this->localDateTime($values['due'] ?? null, 'due', $zone);
        $start = $this->localDateTime($values['start'] ?? null, 'start', $zone);

        $task->dueDate   = null;
        $task->dueAt     = null;
        $task->startDate = null;
        $task->startAt   = null;

        $keepsTime = false === $withoutTime;

        if (null !== $due) {
            if (true === $keepsTime && true === $task->taskList->keepsDueTime()) {
                $task->dueAt = $due->setTimezone(new DateTimeZone('UTC'));
            } else {
                $task->dueDate = $this->day($due);
            }
        }

        if (null !== $start) {
            if (true === $keepsTime) {
                $task->startAt = $start->setTimezone(new DateTimeZone('UTC'));
            } else {
                $task->startDate = $this->day($start);
            }
        }

        if (null !== $task->dueAt || null !== $task->startAt) {
            $task->timeZone = $zone->getName();
        }
    }

    /**
     * The status a create or patch asks for, or null when it does not say.
     *
     * @param array<string, mixed> $properties
     */
    private function progress(array $properties): ?TaskStatus
    {
        if (false === array_key_exists('progress', $properties)) {
            return null;
        }

        $progress = $properties['progress'];
        $status   = is_string($progress) ? TaskStatus::tryFrom($progress) : null;

        if (null === $status) {
            throw $this->invalid('progress', '"progress" is needs-action, in-process, completed or cancelled.');
        }

        return $status;
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @throws TaskListReadOnlyException
     */
    private function applyProgress(Task $task, array $properties): void
    {
        $status = $this->progress($properties);

        if (null === $status || $status === $task->status) {
            return;
        }

        // Ticked through the writer, so a repeating task moves on and leaves a
        // finished entry, exactly as a tick in the browser does; and unticked
        // through it, so a finished entry's undo puts its task back.
        if (TaskStatus::Completed === $status) {
            $this->writer->complete($task);

            return;
        }

        if (TaskStatus::NeedsAction === $status && false === $task->status->isOpen()) {
            $this->writer->reopen($task);

            return;
        }

        $task->status      = $status;
        $task->completedAt = TaskStatus::Cancelled === $status ? new DateTimeImmutable() : null;
    }

    /**
     * The one reminder a task has: an absolute trigger, or one offset from the
     * due date (`relativeTo: "end"`) or the start, which is turned into the
     * instant it names — plMail keeps one point in time, Task::$reminderAt.
     */
    private function reminder(Task $task, mixed $alerts, DateTimeZone $ownerZone): ?DateTimeImmutable
    {
        if (null === $alerts) {
            return null;
        }

        if (false === is_array($alerts) || count($alerts) > 1) {
            throw $this->invalid('alerts', 'A task has one reminder: "alerts" holds one Alert, or is null.');
        }

        if ([] === $alerts) {
            return null;
        }

        $alert   = reset($alerts);
        $trigger = is_array($alert) ? ($alert['trigger'] ?? null) : null;

        if (false === is_array($trigger)) {
            throw $this->invalid('alerts', 'The Alert needs a "trigger".');
        }

        $type = $trigger['@type'] ?? null;

        if ('AbsoluteTrigger' === $type && is_string($trigger['when'] ?? null)) {
            $when = DateTimeImmutable::createFromFormat('!'.TaskMapper::UTC_DATE_TIME, $trigger['when'], new DateTimeZone('UTC'));

            if (false === $when) {
                throw $this->invalid('alerts', '"when" is a UTCDateTime, such as 2026-12-02T09:00:00Z.');
            }

            return $when;
        }

        if ('OffsetTrigger' === $type && is_string($trigger['offset'] ?? null)) {
            $relativeTo = $trigger['relativeTo'] ?? 'start';
            $anchor     = 'end' === $relativeTo
                ? ($task->dueAt ?? $this->midnight($task->dueDate, $ownerZone))
                : ($task->startAt ?? $this->midnight($task->startDate, $ownerZone));

            if (null === $anchor) {
                throw $this->invalid('alerts', sprintf('An offset from the %s needs the task to have one.', 'end' === $relativeTo ? 'due date' : 'start'));
            }

            return $this->offset($anchor, $trigger['offset']);
        }

        throw $this->invalid('alerts', 'The trigger is an AbsoluteTrigger or an OffsetTrigger.');
    }

    private function offset(DateTimeImmutable $anchor, string $offset): DateTimeImmutable
    {
        $negative = str_starts_with($offset, '-');

        try {
            $interval = new DateInterval(ltrim($offset, '+-'));
        } catch (\Exception) {
            throw $this->invalid('alerts', sprintf('"%s" is not a duration.', $offset));
        }

        return true === $negative ? $anchor->sub($interval) : $anchor->add($interval);
    }

    private function midnight(?DateTimeImmutable $day, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (null === $day) {
            return null;
        }

        return (new DateTimeImmutable($day->format('Y-m-d'), $zone))->setTimezone(new DateTimeZone('UTC'));
    }

    private function rrule(mixed $rule): ?string
    {
        if (null === $rule) {
            return null;
        }

        $rrule = is_array($rule) ? $this->recurrence->toRrule($rule) : null;

        if (null === $rrule) {
            throw $this->invalid('recurrenceRule', '"recurrenceRule" is a JSCalendar RecurrenceRule with a frequency, or null.');
        }

        return $rrule;
    }

    private function localDateTime(mixed $value, string $property, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        $parsed = is_string($value)
            ? DateTimeImmutable::createFromFormat('!'.TaskMapper::LOCAL_DATE_TIME, $value, $zone)
            : false;

        if (false === $parsed || $parsed->format(TaskMapper::LOCAL_DATE_TIME) !== $value) {
            throw $this->invalid($property, sprintf('"%s" is a LocalDateTime, such as 2026-12-02T09:00:00.', $property));
        }

        return $parsed;
    }

    /** The calendar day of a local date-time, as a DATE column holds it. */
    private function day(DateTimeImmutable $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    private function title(mixed $title): string
    {
        if (false === is_string($title)) {
            throw $this->invalid('title', '"title" is a string.');
        }

        return mb_substr(trim($title), 0, Task::TITLE_MAX_LENGTH);
    }

    private function uid(TaskList $list, mixed $uid): string
    {
        if (false === is_string($uid) || '' === trim($uid)) {
            throw $this->invalid('uid', '"uid" is a non-empty string.');
        }

        if (null !== $this->tasks->findOneByUid($list, $uid)) {
            throw $this->invalid('uid', 'A task with that uid is already on the list.');
        }

        return $uid;
    }

    /**
     * A create is answered in the account it was asked in, and a task is in
     * the account of its list, so the list has to be one of that account's.
     */
    private function assertInAccount(?Owner $owner, TaskList $list): void
    {
        if (null !== $owner && false === $owner->owns($list)) {
            throw $this->invalid('taskListIds', sprintf('Task list "%s" is in another account.', (string) $list->id));
        }
    }

    private function listFrom(User $user, mixed $taskListIds): TaskList
    {
        if (false === is_array($taskListIds) || 1 !== count($taskListIds) || true !== reset($taskListIds)) {
            throw $this->invalid('taskListIds', 'A task is on exactly one list: {"<id>": true}.');
        }

        $id   = (string) array_key_first($taskListIds);
        $list = true === ctype_digit($id) ? $this->lists->findOwned($user, (int) $id) : null;

        if (null === $list) {
            throw $this->invalid('taskListIds', sprintf('There is no task list "%s".', $id));
        }

        return $list;
    }

    private function ownedTask(User $user, mixed $id, string $property): Task
    {
        $task = is_string($id) && ctype_digit($id) ? $this->tasks->find((int) $id) : null;

        if (null === $task || $task->usr !== $user || SyncState::PendingDelete === $task->syncState) {
            throw $this->invalid($property, sprintf('There is no task "%s".', is_scalar($id) ? (string) $id : ''));
        }

        return $task;
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $current    what a read-only property may be echoed back as
     */
    private function assertVocabulary(array $properties, array $current): void
    {
        $refused = [];

        foreach ($properties as $property => $value) {
            $property = (string) $property;

            if (true === str_contains($property, '/')) {
                throw new MethodException('invalidPatch', sprintf('Patch paths are not supported; send the whole "%s" property.', explode('/', $property)[0]));
            }

            if (true === in_array($property, self::WRITABLE, true)) {
                continue;
            }

            if (true === in_array($property, self::READ_ONLY, true) && true === array_key_exists($property, $current) && $current[$property] === $value) {
                continue;
            }

            $refused[] = $property;
        }

        if ([] !== $refused) {
            throw new MethodException(
                'invalidProperties',
                sprintf('Not settable on a Task: %s.', implode(', ', $refused)),
                ['properties' => $refused],
            );
        }
    }

    private function invalid(string $property, string $why): MethodException
    {
        return new MethodException('invalidProperties', $why, ['properties' => [$property]]);
    }
}
