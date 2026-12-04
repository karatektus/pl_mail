<?php

declare(strict_types=1);

namespace App\Service\Task;

use App\Domain\Helper\ThrowableSeverity;
use App\Infrastructure\Mercure\UserUpdate;
use App\Service\Task\Change\TaskChangeReader;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Mercure\HubInterface;

/**
 * Tells a user's open tabs that their tasks changed, whoever changed them.
 *
 * The tasks pane only ever redrew itself after a change it made: a quick add or
 * a tick answers with the pane, a save in the dialog with a stream pointing the
 * pane back at itself. A task finished on the phone over JMAP, or pulled in by a
 * Microsoft To Do or CalDAV sync in a worker, reached the database and the
 * phones and left every open pane as it was until something navigated it.
 *
 * ── Why from the push drain ─────────────────────────────────────────────────
 * Every change to a task or a list is written to task_change_log from inside
 * its flush (TaskChangeLogListener), and TaskChangeTracker remembers whose
 * tasks those were until JmapPushSubscriber drains it at the end of the request
 * or worker message. That drain already tells the phones; telling the tabs from
 * it makes "did the pane hear about it" a property of the change having been
 * logged, which it must be anyway, rather than of each path remembering to say.
 *
 * ── Why not MailChangeNotifier ──────────────────────────────────────────────
 * `mail.changed` carries the mail change sequence, and the list and sidebar
 * compare it with the one they were drawn at. A task log sequence is a
 * different counter, so on that channel it would be read as mail and either
 * reload the list for nothing or hide a real mail change behind a larger
 * number. A type of its own keeps the two comparisons apart.
 *
 * ── What it carries ─────────────────────────────────────────────────────────
 * A nudge and one number: the newest task_change_log sequence for the user,
 * over tasks and lists alike. The pane is drawn at that number too (TaskPane::
 * $sequence) and the tab's own writes are answered with it (X-Tasks-Changed),
 * so the tab that made the change can tell it has drawn it already and does not
 * load itself a second time. No rows in the payload: the pane renders them, and
 * describing a change here would be a second, subtly different renderer.
 *
 * Per user, not per account: tasks belong to the user, and a user with no mail
 * account still has a pane, which the phones' account-keyed drain would skip.
 */
final readonly class TaskNotifier
{
    public function __construct(
        private HubInterface     $hub,
        private TaskChangeReader $reader,
        private LoggerInterface  $logger,
    ) {}

    /** @param list<int> $userIds whose tasks changed, as TaskChangeTracker::drain() gives them */
    public function publish(array $userIds): void
    {
        foreach ($userIds as $userId) {
            try {
                $this->hub->publish(UserUpdate::create(
                    topics: [sprintf('mail/user/%d', $userId)],
                    data: json_encode([
                        'type'     => 'tasks.changed',
                        'sequence' => $this->reader->latestSequence($userId),
                    ], JSON_THROW_ON_ERROR),
                ));
            } catch (\Throwable $e) {
                // The doorbell, not the delivery: the change is committed, and a
                // hub that is down or absent — a supported way to run this — must
                // not fail the request or worker message that made it. The cost
                // is a pane that catches up at its next navigation, as before.
                $this->logger->log(
                    ThrowableSeverity::level($e, LogLevel::WARNING),
                    'TaskNotifier: publish failed',
                    ['userId' => $userId, 'error' => $e->getMessage(), 'exception' => $e],
                );
            }
        }
    }
}
