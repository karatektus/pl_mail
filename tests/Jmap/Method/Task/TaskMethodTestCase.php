<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Task;

use App\Domain\DTO\Task\TaskDraft;
use App\Entity\Task\Task;
use App\Entity\Task\TaskList;
use App\Jmap\Method\JmapMethod;
use App\Service\Task\TaskWriter;
use App\Tests\Jmap\JmapTestCase;
use App\Jmap\Account\Owner;

/**
 * The world the task methods run against (#870): the JMAP fixture's user and
 * account, with lists and tasks written the way the application writes them —
 * through TaskWriter, so a task here is one the browser could have made.
 */
abstract class TaskMethodTestCase extends JmapTestCase
{
    protected TaskWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->writer = self::getContainer()->get(TaskWriter::class);
    }

    /**
     * The local account: the calendars and lists these tests make belong to
     * no mail account and no connection, so that is the account they are in
     * (pl_mail#923).
     */
    protected function accountId(): string
    {
        return Owner::LOCAL;
    }

    protected function seedList(string $name, ?string $remoteId = null, bool $isReadOnly = false): TaskList
    {
        $list             = new TaskList();
        $list->usr        = $this->user;
        $list->name       = $name;
        $list->remoteId   = $remoteId;
        $list->isReadOnly = $isReadOnly;

        $this->em->persist($list);
        $this->em->flush();

        return $list;
    }

    protected function seedTask(TaskList $list, string $title, string $dueDate = '', string $dueTime = ''): Task
    {
        $task = $this->writer->create($this->user, $list, new TaskDraft($title, dueDate: $dueDate, dueTime: $dueTime));
        $this->em->flush();

        return $task;
    }

    /**
     * @param class-string<JmapMethod> $method
     * @param array<string, mixed>     $arguments
     *
     * @return array<string, mixed>
     */
    protected function call(string $method, array $arguments = []): array
    {
        /** @var JmapMethod $handler */
        $handler = self::getContainer()->get($method);

        return $handler->handle(['accountId' => $this->accountId(), ...$arguments], $this->context());
    }
}
