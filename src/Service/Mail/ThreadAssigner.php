<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Giving a shared mailbox's conversation to somebody, or back to nobody
 * (#1051).
 *
 * One service for the web's "Assign to", JMAP's `assigneeId` and the removal
 * of a person, because an assignment is three writes that belong together: the
 * column, the line in the mailbox's activity, and the Thread change that tells
 * the other members' apps and tabs. Each caller used to do them by hand, and
 * none told the others (#1281): the web and the removal recorded no change,
 * and JMAP recorded it after its flush, where nothing wrote it any more.
 *
 * Who may assign, and whom, is the caller's question: the web answers a
 * refusal with a status and JMAP with a set error.
 */
final readonly class ThreadAssigner
{
    public function __construct(
        private EntityManagerInterface  $em,
        private MessageThreadRepository $threads,
        private MailboxActivityLog      $activity,
        private MailChangeRecorder      $changes,
    ) {
    }

    /** Flushes. Giving it to whoever has it already changes and tells nothing. */
    public function assign(MessageThread $thread, ?User $assignee): void
    {
        $previous = $thread->assignee;

        if ($previous?->id === $assignee?->id) {
            return;
        }

        $thread->assignee = $assignee;
        $this->activity->assignment($thread, $assignee, $previous);

        // Before the flush: recording only persists, and the row has to go
        // out with the change it describes.
        if (null !== $thread->account) {
            $this->changes->threadsTouched((int) $thread->account->id, [(int) $thread->id]);
        }

        $this->em->flush();
    }

    /**
     * Takes every conversation away from a person being removed. Leaves the
     * flush to the caller, whose removal it is part of, and writes no activity:
     * nobody took these conversations away, the person is gone.
     */
    public function releaseAll(User $user): void
    {
        // Read before the update, which leaves nothing to find them by.
        $byAccount = $this->threads->findAssignedIdsByAccount($user);

        $this->threads->clearAssignee($user);

        foreach ($byAccount as $accountId => $threadIds) {
            $this->changes->threadsTouched($accountId, $threadIds);
        }
    }
}
