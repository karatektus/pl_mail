<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Task;

use App\Domain\Enum\Calendar\SyncState;
use App\Domain\Enum\Task\TaskStatus;
use App\Entity\Task\Task;
use App\Jmap\Method\Task\TaskGetMethod;
use App\Jmap\Method\Task\TaskQueryChangesMethod;
use App\Jmap\Method\Task\TaskQueryMethod;
use App\Jmap\Method\Task\TaskSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Repository\Task\TaskRepository;

/**
 * Task/get, /set, /query (#870): the draft's shape over plMail's tasks, and
 * TaskWriter behind every write, so a phone's change is the browser's change.
 */
final class TaskMethodsTest extends TaskMethodTestCase
{
    public function testTheSessionAdvertisesTasksUnderTheDraftsUrn(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertArrayHasKey(Capability::TASKS, $session['capabilities']);
        self::assertSame($this->accountId(), $session['primaryAccounts'][Capability::TASKS]);
        self::assertTrue($session['accounts'][$this->accountId()]['accountCapabilities'][Capability::TASKS]['mayCreateTaskList']);
    }

    public function testADayIsFloatingAndAnInstantKeepsItsZone(): void
    {
        $list = $this->seedList('Dates');
        $day  = $this->seedTask($list, 'Day', '2030-03-04');
        $at   = $this->seedTask($list, 'At');
        $at->dueAt    = new \DateTimeImmutable('2030-03-04 08:30:00', new \DateTimeZone('UTC'));
        $at->timeZone = 'Europe/Berlin';
        $this->em->flush();

        $items = $this->get([$day, $at]);

        self::assertSame('2030-03-04T00:00:00', $items[0]['due']);
        self::assertTrue($items[0]['showWithoutTime']);
        self::assertNull($items[0]['timeZone']);
        self::assertSame('2030-03-04T09:30:00', $items[1]['due']);
        self::assertSame('Europe/Berlin', $items[1]['timeZone']);
        self::assertFalse($items[1]['showWithoutTime']);
        self::assertSame([(string) $list->id => true], $items[0]['taskListIds']);
        self::assertSame('Task', $items[0]['@type']);
    }

    public function testATaskAndItsStepAreMadeInOneCall(): void
    {
        $list = $this->seedList('Errands');

        $result = $this->call(TaskSetMethod::class, ['create' => [
            'parent' => [
                'title'       => 'Shop',
                'taskListIds' => [(string) $list->id => true],
                'due'         => '2030-05-01T17:00:00',
                'timeZone'    => 'Europe/Berlin',
                'alerts'      => ['r' => ['@type' => 'Alert', 'trigger' => ['@type' => 'OffsetTrigger', 'offset' => '-PT30M', 'relativeTo' => 'end']]],
                'priority'    => 1,
            ],
            'step' => ['title' => 'Bread', 'plmail.org:parentId' => '#parent'],
        ]]);

        $parent = $this->task($result['created']['parent']['id']);
        $step   = $this->task($result['created']['step']['id']);

        self::assertSame('2030-05-01 15:00:00', $parent->dueAt?->format('Y-m-d H:i:s'));
        self::assertSame('2030-05-01 14:30:00', $parent->reminderAt?->format('Y-m-d H:i:s'));
        self::assertSame(1, $parent->priority);
        self::assertSame($parent, $step->parent);
        self::assertSame((string) $parent->id, $this->get([$step])[0]['plmail.org:parentId']);
        self::assertNotEmpty($result['created']['parent']['uid']);
    }

    public function testCompletingARepeatingTaskMovesItOnAndLeavesAnEntry(): void
    {
        $task                 = $this->seedTask($this->seedList('Chores'), 'Bins', '2030-01-07');
        $task->recurrenceRule = 'FREQ=WEEKLY';
        $this->em->flush();

        $this->call(TaskSetMethod::class, ['update' => [(string) $task->id => ['progress' => 'completed']]]);

        self::assertSame('2030-01-14', $this->task((string) $task->id)->dueDate?->format('Y-m-d'));
        self::assertTrue($this->task((string) $task->id)->status->isOpen());

        $entries = self::getContainer()->get(TaskRepository::class)->findBy(['occurrenceOf' => $task]);

        self::assertCount(1, $entries);
        self::assertSame((string) $task->id, $this->get([$entries[0]])[0]['plmail.org:occurrenceOf']);
    }

    public function testARefusedPatchLeavesNothingHalfDone(): void
    {
        $task = $this->seedTask($this->seedList('Local'), 'Original');

        $result = $this->call(TaskSetMethod::class, ['update' => [(string) $task->id => ['title' => 'Changed', 'priority' => 42]]]);

        self::assertSame('invalidProperties', $result['notUpdated'][(string) $task->id]['type']);

        $this->em->clear();

        self::assertSame('Original', $this->task((string) $task->id)->title);
    }

    public function testAnEchoedReadOnlyPropertyPassesAndAChangedOneIsRefused(): void
    {
        $task = $this->seedTask($this->seedList('Local'), 'Echo');
        $uid  = $task->uid;

        $echo    = $this->call(TaskSetMethod::class, ['update' => [(string) $task->id => ['uid' => $uid, 'title' => 'Echoed']]]);
        $changed = $this->call(TaskSetMethod::class, ['update' => [(string) $task->id => ['uid' => 'another']]]);

        self::assertArrayHasKey((string) $task->id, (array) $echo['updated']);
        self::assertSame(['uid'], $changed['notUpdated'][(string) $task->id]['properties']);
    }

    public function testAnEditToASyncedTaskIsOwedToItsRemote(): void
    {
        $task            = $this->seedTask($this->seedList('Remote', 'remote-1'), 'Synced');
        $task->remoteId  = 'abc';
        $task->syncState = SyncState::Clean;
        $this->em->flush();

        $this->call(TaskSetMethod::class, ['update' => [(string) $task->id => ['title' => 'Edited on the phone']]]);

        self::assertSame(SyncState::PendingUpdate, $this->task((string) $task->id)->syncState);
    }

    public function testAReadOnlyListRefusesAWrite(): void
    {
        $list = $this->seedList('Mirror', 'remote-1', isReadOnly: true);

        $result = $this->call(TaskSetMethod::class, ['create' => ['x' => ['title' => 'No', 'taskListIds' => [(string) $list->id => true]]]]);

        self::assertSame('forbidden', $result['notCreated']['x']['type']);
        self::assertSame([], self::getContainer()->get(TaskRepository::class)->findBy(['taskList' => $list]));
    }

    public function testDestroyedIsGoneFromGet(): void
    {
        $task = $this->seedTask($this->seedList('Local'), 'Bye');
        $id   = (string) $task->id;

        $result = $this->call(TaskSetMethod::class, ['destroy' => [$id]]);

        self::assertSame([$id], $result['destroyed']);
        self::assertSame([$id], $this->call(TaskGetMethod::class, ['ids' => [$id]])['notFound']);
    }

    public function testMovingATaskTakesItToTheOtherList(): void
    {
        $from = $this->seedList('From');
        $to   = $this->seedList('To');
        $task = $this->seedTask($from, 'Wanderer');

        $this->call(TaskSetMethod::class, ['update' => [(string) $task->id => ['taskListIds' => [(string) $to->id => true]]]]);

        self::assertSame($to->id, $this->task((string) $task->id)->taskList->id);
    }

    public function testQueryFiltersSortsAndPages(): void
    {
        $list  = $this->seedList('Query');
        $other = $this->seedList('Elsewhere');
        $late  = $this->seedTask($list, 'Late', '2030-02-01');
        $early = $this->seedTask($list, 'Early', '2030-01-01');
        $this->seedTask($other, 'Not here', '2030-01-15');
        $done  = $this->seedTask($list, 'Done', '2030-01-10');
        $done->status = TaskStatus::Completed;
        $this->em->flush();

        $result = $this->call(TaskQueryMethod::class, [
            'filter'         => ['inTaskList' => (string) $list->id, 'progress' => 'needs-action'],
            'sort'           => [['property' => 'due']],
            'calculateTotal' => true,
        ]);

        self::assertSame([(string) $early->id, (string) $late->id], $result['ids']);
        self::assertSame(2, $result['total']);
        self::assertFalse($result['canCalculateChanges']);

        $paged = $this->call(TaskQueryMethod::class, [
            'filter' => ['inTaskList' => (string) $list->id],
            'sort'   => [['property' => 'due', 'isAscending' => false]],
            'position' => 1,
            'limit'    => 1,
        ]);

        self::assertSame([(string) $done->id], $paged['ids']);
    }

    public function testQueryFindsStepsOfOneTaskOrOnlyTopLevelOnes(): void
    {
        $task = $this->seedTask($this->seedList('Steps'), 'Parent');
        $step = $this->writer->addStep($task, 'Child');
        $this->em->flush();

        $steps = $this->call(TaskQueryMethod::class, ['filter' => ['plmail.org:parentId' => (string) $task->id]]);
        $top   = $this->call(TaskQueryMethod::class, ['filter' => ['plmail.org:parentId' => null, 'title' => 'Parent']]);

        self::assertSame([(string) $step->id], $steps['ids']);
        self::assertSame([(string) $task->id], $top['ids']);
    }

    public function testAnUnknownConditionAndExpansionAreRefused(): void
    {
        foreach ([['filter' => ['inCalendar' => '1']], ['expandRecurrences' => true], ['sort' => [['property' => 'colour']]]] as $arguments) {
            try {
                $this->call(TaskQueryMethod::class, $arguments);
                self::fail('refused: '.json_encode($arguments));
            } catch (MethodException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testQueryChangesAlwaysSaysRunItAgain(): void
    {
        $this->expectExceptionMessageIsOrContains('Run Task/query again');

        $this->call(TaskQueryChangesMethod::class, ['sinceQueryState' => '0']);
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<array<string, mixed>>
     */
    private function get(array $tasks): array
    {
        return $this->call(TaskGetMethod::class, ['ids' => array_map(static fn (Task $task): string => (string) $task->id, $tasks)])['list'];
    }

    private function task(string $id): Task
    {
        $task = self::getContainer()->get(TaskRepository::class)->find((int) $id);

        self::assertInstanceOf(Task::class, $task);

        return $task;
    }
}
