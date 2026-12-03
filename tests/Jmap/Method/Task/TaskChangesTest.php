<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Task;

use App\Domain\DTO\Task\TaskDraft;
use App\Entity\User\User;
use App\Jmap\Method\Task\TaskChangesMethod;
use App\Jmap\Method\Task\TaskListChangesMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\StateChangeBuilder;
use App\Jmap\Push\TaskStateCollector;
use App\Service\Task\Change\TaskChangeTracker;
use App\Jmap\Account\Owner;

/**
 * Task/changes and TaskList/changes, and the log behind them (#870).
 *
 * The listener is what every claim here rests on: a task changes wherever
 * somebody assigns a field, so the log is only complete if Doctrine is asked.
 * The cases that would slip past a recorder are the ones pinned — a delete the
 * remote has not heard of yet, rows the database cascades away, and a setting
 * on the user that changes which list is the default.
 */
final class TaskChangesTest extends TaskMethodTestCase
{
    public function testACreatedTaskIsReportedAndThenItsEdits(): void
    {
        $list  = $this->seedList('Errands');
        $since = $this->taskState();
        $task  = $this->seedTask($list, 'Milk');

        self::assertSame([(string) $task->id], $this->taskChanges($since)['created']);

        $since = $this->taskState();
        $this->writer->update($task, new TaskDraft('Oat milk'));
        $this->em->flush();

        $changes = $this->taskChanges($since);

        self::assertSame([], $changes['created']);
        self::assertSame([(string) $task->id], $changes['updated']);
    }

    public function testSyncBookkeepingIsNotAChange(): void
    {
        $task  = $this->seedTask($this->seedList('Remote', 'remote-1'), 'Synced');
        $since = $this->taskState();

        $task->remoteId   = 'abc';
        $task->remoteEtag = 'etag-1';
        $this->em->flush();

        self::assertSame($since, $this->taskState());
    }

    /**
     * The row stays until the remote has heard; a client must hear now, since
     * every reader already leaves it out.
     */
    public function testATaskMarkedForDeletionIsDestroyedThenAndOnlyThen(): void
    {
        $task           = $this->seedTask($this->seedList('Remote', 'remote-1'), 'Synced');
        $task->remoteId = 'abc';
        $this->em->flush();
        $id    = (string) $task->id;
        $since = $this->taskState();

        $this->writer->delete($task);
        $this->em->flush();

        self::assertSame([$id], $this->taskChanges($since)['destroyed']);

        $since = $this->taskState();
        $this->em->remove($task);
        $this->em->flush();

        self::assertSame($since, $this->taskState(), 'the removal once the remote has heard is not news');
    }

    public function testDeletingAListReportsItsTasksGoneToo(): void
    {
        $list  = $this->seedList('Doomed');
        $task  = $this->seedTask($list, 'One');
        $step  = $this->writer->addStep($task, 'Step');
        $this->em->flush();
        $ids    = [(string) $task->id, (string) $step->id];
        $listId = (string) $list->id;
        $since  = $this->taskState();
        $lists  = $this->listState();

        $this->em->remove($list);
        $this->em->flush();

        $destroyed = $this->taskChanges($since)['destroyed'];
        sort($destroyed);
        sort($ids);

        self::assertSame($ids, $destroyed, 'the database took them, and a phone would keep them otherwise');
        self::assertSame([$listId], $this->listChanges($lists)['destroyed']);
    }

    public function testATaskRemovedTakesItsStepsInTheLog(): void
    {
        $task  = $this->seedTask($this->seedList('Local'), 'Parent');
        $step  = $this->writer->addStep($task, 'Child');
        $this->em->flush();
        $ids   = [(string) $task->id, (string) $step->id];
        $since = $this->taskState();

        $this->writer->delete($task);
        $this->em->flush();

        $destroyed = $this->taskChanges($since)['destroyed'];
        sort($destroyed);
        sort($ids);

        self::assertSame($ids, $destroyed);
    }

    public function testARenamedListIsAListChangeAndNotATaskChange(): void
    {
        $list  = $this->seedList('Work');
        $tasks = $this->taskState();
        $since = $this->listState();

        $list->name = 'Work (renamed)';
        $this->em->flush();

        self::assertSame([(string) $list->id], $this->listChanges($since)['updated']);
        self::assertSame($tasks, $this->taskState());
    }

    public function testChoosingWhereNewTasksLandUpdatesBothLists(): void
    {
        $first  = $this->seedList('First');
        $second = $this->seedList('Second');
        $this->user->setSetting(User::SETTING_TASKS_ADD_TO, $first->id);
        $this->em->flush();
        $since = $this->listState();

        $this->user->setSetting(User::SETTING_TASKS_ADD_TO, $second->id);
        $this->em->flush();

        $updated = $this->listChanges($since)['updated'];
        sort($updated);
        $expected = [(string) $first->id, (string) $second->id];
        sort($expected);

        self::assertSame($expected, $updated);
    }

    public function testATokenAheadOfTheLogIsRefused(): void
    {
        $this->expectException(MethodException::class);

        $this->taskChanges('999999999');
    }

    /**
     * What the phones are told: the drain names, per user, every account that
     * holds lists — here the local one alone, as the mail account has none.
     */
    public function testAChangeIsDrainedForPushUnderTheTaskAccount(): void
    {
        self::getContainer()->get(TaskChangeTracker::class)->drain();

        $this->seedTask($this->seedList('Errands'), 'Milk');

        $tracker = self::getContainer()->get(TaskChangeTracker::class);
        $drained = self::getContainer()->get(TaskStateCollector::class)->statesFor($tracker->drain());

        self::assertSame([(int) $this->user->id], array_keys($drained));
        self::assertSame([Owner::LOCAL], array_keys($drained[(int) $this->user->id]));
        self::assertSame($this->taskState(), $drained[(int) $this->user->id][Owner::LOCAL]['Task']);
        self::assertSame([], $tracker->drain(), 'and only once');
    }

    public function testTheEventSourceSnapshotCarriesTheTaskStates(): void
    {
        $snapshot = self::getContainer()->get(StateChangeBuilder::class)->snapshot($this->user);

        self::assertSame($this->taskState(), $snapshot[$this->accountId()]['Task']);
        self::assertSame($this->listState(), $snapshot[$this->accountId()]['TaskList']);
    }

    private function taskState(): string
    {
        return $this->taskChanges('0')['newState'];
    }

    private function listState(): string
    {
        return $this->listChanges('0')['newState'];
    }

    /** @return array<string, mixed> */
    private function taskChanges(string $since): array
    {
        return $this->call(TaskChangesMethod::class, ['sinceState' => $since, 'maxChanges' => 1000]);
    }

    /** @return array<string, mixed> */
    private function listChanges(string $since): array
    {
        return $this->call(TaskListChangesMethod::class, ['sinceState' => $since, 'maxChanges' => 1000]);
    }
}
