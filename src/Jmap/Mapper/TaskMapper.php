<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Domain\Enum\Task\TaskStatus;
use App\Entity\Task\Task;
use App\Service\Calendar\RecurrenceRuleConverter;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Maps a plMail Task onto the draft's Task: a JSCalendar Task (RFC 8984 §5.2)
 * with the JMAP properties around it (#870).
 *
 * ── Dates ─────────────────────────────────────────────────────────────────
 *
 * A date without a time is a LocalDateTime at midnight with `showWithoutTime`
 * and no zone — floating, which is what a day is. An instant is written in the
 * zone it was set in (Task::$timeZone), or the owner's when none was kept, and
 * that zone is the task's `timeZone`. Task's own docblock says why the two are
 * never confused, and the same holds on the wire.
 *
 * ── What the draft has no word for ────────────────────────────────────────
 *
 *   plmail.org:parentId      The task this is a step of. `relatedTo` says the
 *                            same by uid, for a client that only reads JSCalendar.
 *   plmail.org:occurrenceOf  The repeating task this finished entry was left by
 *                            (Task::$occurrenceOf). Read-only.
 *   plmail.org:rrule         The RRULE as stored, only when it cannot be written
 *                            as a JSCalendar rule — RecurrenceRuleConverter
 *                            refuses rather than half-converts — so the rule is
 *                            never silently missing.
 *
 * The one reminder a plMail task has is `alerts.reminder`, an absolute trigger.
 * Attachments are not published yet.
 */
final readonly class TaskMapper
{
    /** JSCalendar's LocalDateTime (RFC 8984 §4.1.2). */
    public const string LOCAL_DATE_TIME = 'Y-m-d\TH:i:s';

    /** JSCalendar's UTCDateTime. */
    public const string UTC_DATE_TIME = 'Y-m-d\TH:i:s\Z';

    /** The id of the one alert a task has. */
    public const string ALERT_ID = 'reminder';

    public function __construct(
        private RecurrenceRuleConverter $recurrence,
    ) {}

    /**
     * @param list<string>|null $properties
     *
     * @return array<string, mixed>
     */
    public function toJmap(Task $task, DateTimeZone $ownerZone, ?array $properties = null): array
    {
        $full = $this->full($task, $ownerZone);

        if (null === $properties) {
            return $full;
        }

        $filtered = ['id' => $full['id']];

        foreach ($properties as $property) {
            if (true === array_key_exists($property, $full)) {
                $filtered[$property] = $full[$property];
            }
        }

        return $filtered;
    }

    /** The zone an instant on this task is written in. */
    public function zoneOf(Task $task, DateTimeZone $ownerZone): DateTimeZone
    {
        if (null !== $task->timeZone && '' !== $task->timeZone) {
            try {
                return new DateTimeZone($task->timeZone);
            } catch (\Exception) {
                // A zone another client wrote that PHP does not know: the owner's.
            }
        }

        return $ownerZone;
    }

    /** @return array<string, mixed> */
    private function full(Task $task, DateTimeZone $ownerZone): array
    {
        $zone       = $this->zoneOf($task, $ownerZone);
        $hasInstant = null !== $task->dueAt || null !== $task->startAt;
        $rule       = null === $task->recurrenceRule || '' === $task->recurrenceRule
            ? null
            : $this->recurrence->fromRrule($task->recurrenceRule, $zone->getName());

        $full = [
            'id'                      => (string) $task->id,
            '@type'                   => 'Task',
            'uid'                     => $task->uid,
            'taskListIds'             => [(string) $task->taskList->id => true],
            'title'                   => $task->title,
            'description'             => $task->notes ?? '',
            'start'                   => $this->local($task->startDate, $task->startAt, $zone),
            'due'                     => $this->local($task->dueDate, $task->dueAt, $zone),
            'timeZone'                => true === $hasInstant ? $zone->getName() : null,
            'showWithoutTime'         => false === $hasInstant && (null !== $task->dueDate || null !== $task->startDate),
            'progress'                => $task->status->value,
            'progressUpdated'         => TaskStatus::Completed === $task->status ? $task->completedAt?->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_DATE_TIME) : null,
            'priority'                => $task->priority,
            'recurrenceRule'          => $rule,
            'alerts'                  => null === $task->reminderAt ? null : [
                self::ALERT_ID => [
                    '@type'   => 'Alert',
                    'trigger' => [
                        '@type' => 'AbsoluteTrigger',
                        'when'  => $task->reminderAt->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_DATE_TIME),
                    ],
                ],
            ],
            'useDefaultAlerts'        => false,
            'sortOrder'               => $task->position,
            'relatedTo'               => null === $task->parent ? null : [
                $task->parent->uid => ['@type' => 'Relation', 'relation' => ['parent' => true]],
            ],
            'created'                 => $this->utc($task->createdAt),
            'updated'                 => $this->utc($task->updatedAt),
            'plmail.org:parentId'     => null === $task->parent ? null : (string) $task->parent->id,
            'plmail.org:occurrenceOf' => null === $task->occurrenceOf ? null : (string) $task->occurrenceOf->id,
        ];

        if (null !== $task->recurrenceRule && '' !== $task->recurrenceRule && null === $rule) {
            $full['plmail.org:rrule'] = $task->recurrenceRule;
        }

        return $full;
    }

    private function local(?DateTimeImmutable $date, ?DateTimeImmutable $instant, DateTimeZone $zone): ?string
    {
        if (null !== $instant) {
            return $instant->setTimezone($zone)->format(self::LOCAL_DATE_TIME);
        }

        return $date?->format('Y-m-d\T00:00:00');
    }

    private function utc(DateTimeImmutable $when): string
    {
        return $when->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_DATE_TIME);
    }
}
