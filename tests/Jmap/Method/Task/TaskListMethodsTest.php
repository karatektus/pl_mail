<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Task;

use App\Entity\Task\TaskList;
use App\Jmap\Method\Task\TaskListGetMethod;
use App\Jmap\Method\Task\TaskListSetMethod;
use App\Repository\Task\TaskListRepository;

/**
 * TaskList/get and TaskList/set (#870), held to the rules the web's Lists dialog
 * keeps: a remote owns a synced list's name, the default list stays, and a list
 * with tasks goes only when the client says its tasks may go with it.
 */
final class TaskListMethodsTest extends TaskMethodTestCase
{
    public function testAUserWithNoListIsGivenTheDefaultAndItIsTheDefault(): void
    {
        $result = $this->call(TaskListGetMethod::class);

        self::assertCount(1, $result['list']);
        self::assertTrue($result['list'][0]['isDefault']);
        self::assertFalse($result['list'][0]['myRights']['mayDelete'], 'the default list cannot be deleted');
    }

    public function testSomebodyElsesListIsNotFound(): void
    {
        $result = $this->call(TaskListGetMethod::class, ['ids' => ['999999999']]);

        self::assertSame(['999999999'], $result['notFound']);
    }

    public function testASyncedListSaysSoAndAReadOnlyOneMayNotBeWritten(): void
    {
        $list = $this->seedList('Shared', 'remote-1', isReadOnly: true);

        $item = $this->call(TaskListGetMethod::class, ['ids' => [(string) $list->id]])['list'][0];

        self::assertTrue($item['plmail.org:isSynced']);
        self::assertFalse($item['myRights']['mayWrite']);
    }

    public function testCreateAndChooseItAsTheDefaultInOneCall(): void
    {
        $result = $this->call(TaskListSetMethod::class, [
            'create'                => ['new' => ['name' => 'Garden', 'color' => '#00AA44']],
            'onSuccessSetIsDefault' => '#new',
        ]);

        $id   = $result['created']['new']['id'];
        $item = $this->call(TaskListGetMethod::class, ['ids' => [$id]])['list'][0];

        self::assertSame('Garden', $item['name']);
        self::assertSame('#00aa44', $item['color']);
        self::assertTrue($item['isDefault']);
        self::assertNotSame($result['oldState'], $result['newState']);
    }

    public function testAnUnknownPropertyIsRefusedByName(): void
    {
        $result = $this->call(TaskListSetMethod::class, ['create' => ['new' => ['name' => 'X', 'shareWith' => ['a' => true]]]]);

        self::assertSame(['shareWith'], $result['notCreated']['new']['properties']);
    }

    public function testASyncedListKeepsItsNameButTakesAColour(): void
    {
        $list = $this->seedList('Remote', 'remote-1');

        $renamed = $this->call(TaskListSetMethod::class, ['update' => [(string) $list->id => ['name' => 'Mine now']]]);
        $recoloured = $this->call(TaskListSetMethod::class, ['update' => [(string) $list->id => ['color' => '#123456']]]);

        self::assertSame('forbidden', $renamed['notUpdated'][(string) $list->id]['type']);
        self::assertArrayHasKey((string) $list->id, (array) $recoloured['updated']);
        self::assertSame('Remote', $this->reload($list)->name);
        self::assertSame('#123456', $this->reload($list)->color);
    }

    public function testAListWithTasksGoesOnlyWithItsTasks(): void
    {
        $list = $this->seedList('Busy');
        $this->seedTask($list, 'Still here');
        $id = (string) $list->id;

        $refused = $this->call(TaskListSetMethod::class, ['destroy' => [$id]]);

        self::assertSame('taskListHasTask', $refused['notDestroyed'][$id]['type']);

        $done = $this->call(TaskListSetMethod::class, ['destroy' => [$id], 'onDestroyRemoveTasks' => true]);

        self::assertSame([$id], $done['destroyed']);
    }

    public function testTheDefaultListCannotBeDestroyed(): void
    {
        $default = $this->call(TaskListGetMethod::class)['list'][0]['id'];

        $result = $this->call(TaskListSetMethod::class, ['destroy' => [$default], 'onDestroyRemoveTasks' => true]);

        self::assertSame('forbidden', $result['notDestroyed'][$default]['type']);
    }

    public function testAStaleStateIsAMismatch(): void
    {
        $this->expectExceptionMessageIsOrContains('changed since that state');

        $this->call(TaskListSetMethod::class, ['ifInState' => '-1', 'create' => ['x' => ['name' => 'X']]]);
    }

    private function reload(TaskList $list): TaskList
    {
        $this->em->refresh($list);

        return self::getContainer()->get(TaskListRepository::class)->find($list->id) ?? $list;
    }
}
