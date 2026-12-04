<?php

declare(strict_types=1);

namespace App\Infrastructure\Event\Subscriber;

use App\Entity\User\User;
use App\Service\Task\Change\TaskChangeReader;
use App\Service\Task\Change\TaskChangeTracker;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Marks the response to any request that changed the signed-in user's tasks.
 *
 * `X-Tasks-Changed: <sequence>`, read by assets/mail_writes.js beside its mail
 * header. The same drain that runs after this response nudges every open tab
 * with `tasks.changed` and that sequence (TaskNotifier), this tab included. This
 * tab has drawn the change already — from the pane it was answered with, or from
 * the stream that pointed the pane back at itself — and the number here is how
 * tasks--live tells its own write from somebody else's and leaves the pane alone.
 *
 * Without it most writes would still be told apart, since the pane they redraw
 * carries the same number. Not all: ticking a step answers with a stream for its
 * row, and reordering lists with JSON, and either would reload a pane that is
 * already right a moment after the click.
 *
 * Read before the drain, which JmapPushSubscriber does on terminate, after the
 * response has gone; the flush has happened by now, so the number includes the
 * change. One query, on requests that changed tasks only.
 */
final readonly class TaskChangedHeaderSubscriber implements EventSubscriberInterface
{
    public const string HEADER = 'X-Tasks-Changed';

    public function __construct(
        private TaskChangeTracker $tracker,
        private TaskChangeReader  $reader,
        private Security          $security,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [ResponseEvent::class => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (false === $event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();

        // Somebody else's tasks — a webhook, an admin action — are no tab's own
        // write here, and the nudge is what tells that user's tabs.
        if (false === $user instanceof User || null === $user->id || false === $this->tracker->has($user->id)) {
            return;
        }

        $event->getResponse()->headers->set(self::HEADER, (string) $this->reader->latestSequence($user->id));
    }
}
