<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Closure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;

/**
 * Lets a test watch the application's own event dispatcher.
 *
 * Listeners cannot be added to it at run time: Symfony compiles them. So this
 * one is registered in config/services_test.yaml and passes on what it hears
 * to a test that asked, and does nothing for the rest. Another event to watch
 * is another attribute here.
 */
final class EventTap
{
    private ?Closure $to = null;

    /** @param Closure(object): void $to */
    public function open(Closure $to): void
    {
        $this->to = $to;
    }

    #[AsEventListener(event: SendMessageToTransportsEvent::class)]
    #[AsEventListener(event: WorkerMessageHandledEvent::class)]
    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    #[AsEventListener(event: WorkerStoppedEvent::class)]
    public function hear(object $event): void
    {
        if (null !== $this->to) {
            ($this->to)($event);
        }
    }
}
