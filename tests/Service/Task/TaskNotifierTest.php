<?php

declare(strict_types=1);

namespace App\Tests\Service\Task;

use App\Domain\DTO\Task\TaskDraft;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Infrastructure\Event\Subscriber\JmapPushSubscriber;
use App\Jmap\Method\Task\TaskSetMethod;
use App\Jmap\Push\PushDispatcher;
use App\Jmap\Push\TaskStateCollector;
use App\Jmap\State\StateManager;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\MailChangeNotifier;
use App\Service\Task\Change\TaskChangeReader;
use App\Service\Task\Change\TaskChangeTracker;
use App\Service\Task\TaskNotifier;
use App\Tests\Jmap\Method\Task\TaskMethodTestCase;
use App\Tests\Support\Mercure\RecordingHub;
use Psr\Log\NullLogger;
use Symfony\Component\Mercure\Update;

/**
 * A task changed outside the browser reaches the browser's open tabs.
 *
 * The goal of #870 was a task finished on the phone disappearing from the pane,
 * and the phone half was done while the pane sat as it was until navigated. What
 * is pinned is the drain at the end of a JMAP request or a sync message telling
 * the tabs, on a channel of their own, with the number the pane compares — and
 * the two ways that could go wrong without anything on screen saying so: a user
 * with no mail account, whom the phones' account-keyed drain skips, and a hub
 * that is down, which must not fail the request that already changed the task.
 *
 * The subscriber is built by hand around a recording hub, as
 * JmapPushSubscriberArrivalsTest builds it: the container's hub is created as
 * soon as anything reaches for Mercure, which the JMAP fixture's setUp already
 * does, so it cannot be swapped afterwards.
 */
final class TaskNotifierTest extends TaskMethodTestCase
{
    private RecordingHub $hub;
    private JmapPushSubscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subscriber = $this->subscriber(new RecordingHub());

        // Whatever the fixture's own writes left to announce.
        $this->subscriber->onWorkerMessage();
        $this->hub->updates = [];
    }

    public function testATaskFinishedOverJmapNudgesTheOpenTabsWithTheSequenceItWasLoggedAt(): void
    {
        $task = $this->seedTask($this->seedList('Errands'), 'Milk');
        $this->subscriber->onWorkerMessage();
        $before             = $this->sequence($this->user);
        $this->hub->updates = [];

        $this->call(TaskSetMethod::class, ['update' => [(string) $task->id => ['progress' => 'completed']]]);
        $this->subscriber->onWorkerMessage();

        $nudges = $this->updates('tasks.changed');

        self::assertCount(1, $nudges);
        self::assertSame([sprintf('mail/user/%d', $this->user->id)], $nudges[0]->getTopics());
        self::assertTrue($nudges[0]->isPrivate(), 'one user\'s tasks are not for another\'s browser');
        self::assertSame(
            ['type' => 'tasks.changed', 'sequence' => $this->sequence($this->user)],
            json_decode($nudges[0]->getData(), true),
        );
        self::assertGreaterThan($before, $this->sequence($this->user), 'the number moved, so a pane drawn before can tell');
        self::assertSame([], $this->updates('mail.changed'), 'a task change is no mail change, and its number is not a mail sequence');
    }

    /** The phones are told per account; the pane exists without one. */
    public function testAUserWithNoMailAccountIsToldToo(): void
    {
        $user = new User();
        $user->email     = sprintf('tasks-no-account-%s@example.test', uniqid());
        $user->nameFirst = 'No';
        $user->nameLast  = 'Account';
        $user->password  = 'x';
        $this->em->persist($user);

        $list       = new TaskList();
        $list->usr  = $user;
        $list->name = 'Own';
        $this->em->persist($list);
        $this->em->flush();

        $this->writer->create($user, $list, new TaskDraft('Call back'));
        $this->em->flush();
        $this->subscriber->onWorkerMessage();

        $nudges = $this->updates('tasks.changed');

        self::assertCount(1, $nudges);
        self::assertSame([sprintf('mail/user/%d', $user->id)], $nudges[0]->getTopics());
    }

    public function testNoTaskChangePublishesNoTaskNudge(): void
    {
        $this->subscriber->onWorkerMessage();

        self::assertSame([], $this->updates('tasks.changed'));
    }

    /** No hub is a supported way to run this; the task is already committed. */
    public function testAHubThatIsDownDoesNotFailTheChangeAndStillDrains(): void
    {
        $subscriber = $this->subscriber(RecordingHub::refusing());

        $this->seedTask($this->seedList('Errands'), 'Milk');
        $subscriber->onWorkerMessage();

        self::assertSame([], self::getContainer()->get(TaskChangeTracker::class)->drain(), 'drained, so it is not announced as the next unit of work\'s');
    }

    // ---------------------------------------------------------------- helpers

    private function subscriber(RecordingHub $hub): JmapPushSubscriber
    {
        $container = self::getContainer();
        $this->hub = $hub;

        return new JmapPushSubscriber(
            $container->get(StateManager::class),
            $container->get(PushDispatcher::class),
            new MailChangeNotifier($hub, $container->get(UserRepository::class), new NullLogger()),
            $container->get(TaskStateCollector::class),
            $container->get(TaskChangeTracker::class),
            new TaskNotifier($hub, $container->get(TaskChangeReader::class), new NullLogger()),
            new NullLogger(),
        );
    }

    private function sequence(User $user): int
    {
        return self::getContainer()->get(TaskChangeReader::class)->latestSequence((int) $user->id);
    }

    /** @return list<Update> */
    private function updates(string $type): array
    {
        return array_values(array_filter(
            $this->hub->updates,
            static fn (Update $update): bool => $type === (json_decode($update->getData(), true)['type'] ?? null),
        ));
    }
}
