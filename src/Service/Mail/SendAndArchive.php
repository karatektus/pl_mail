<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\DTO\Mail\ComposeContext;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\MessageThread\MessageThreadRepository;

/**
 * Send & archive: a reply that files the conversation it answers once it has
 * gone.
 *
 * Two halves, both here so the composer and the send worker cannot disagree
 * about which conversation is meant. The composer asks conversationFor() when
 * it draws the Send pill and again when Send is pressed; the answer travels in
 * the send's own envelope (SendMessageMessage::$archiveThreadId), and the
 * worker calls archiveAfterSend() only after the mail has actually left.
 *
 * **After the send, not at the click.** Archiving at the click would have to
 * be put back by Undo and by every send that fails, and a conversation that
 * left the Inbox for a reply that never went is exactly the mail somebody
 * thinks they answered. Doing it in the worker costs the undo window
 * (#1228), during which the conversation is still in the Inbox; that is the
 * honest state, because until then nothing has been sent.
 *
 * **Which conversation.** The one the window was opened from when it was
 * opened from one — that is how a forward, which starts a conversation of its
 * own, still files the mail it forwards — and otherwise the conversation of a
 * reply. A new mail has none, and is offered no Send & archive at all.
 *
 * A scheduled send does not archive. Its hold can last days, and a
 * conversation that vanished from the Inbox on a timer set last week is a
 * surprise rather than a convenience.
 */
final readonly class SendAndArchive
{
    public function __construct(
        private MessageThreadRepository $threads,
        private ThreadStatusUpdater     $status,
        private MailboxAccess           $access,
    ) {}

    /**
     * The conversation a Send & archive of this draft would file, or null when
     * there is none to offer it for.
     */
    public function conversationFor(Message $draft, ComposeContext $ctx, User $user): ?MessageThread
    {
        if (null !== $ctx->thread) {
            $thread = $this->threads->find($ctx->thread);

            if (null !== $thread && true === $this->mayArchive($thread, $user)) {
                return $thread;
            }
        }

        // A reply without a thread view behind it — opened in the dock. A
        // forward's own thread is the new one it started, never the mail it
        // forwards, which is why only a draft that answers something counts.
        if ([] === ($draft->inReplyTo ?? []) || null === $draft->thread) {
            return null;
        }

        return true === $this->mayArchive($draft->thread, $user) ? $draft->thread : null;
    }

    /** The newest message a conversation has, for the send's envelope. */
    public static function newestIn(MessageThread $thread): ?int
    {
        $ids = array_filter($thread->messages->map(static fn (Message $message): ?int => $message->id)->toArray());

        return [] === $ids ? null : max($ids);
    }

    /**
     * File the conversation, now that the reply to it has gone.
     *
     * The right to archive is checked again for the person who sent it, because
     * the id came out of a queue and a queue is not a place anything was
     * proven. A thread that has gone since — deleted, or merged into another —
     * is not an error: the mail went, and there is nothing left to archive.
     *
     * @param int|null $upTo the newest message there was when Send was pressed;
     *                       a later one was not answered and stays in the Inbox
     */
    public function archiveAfterSend(Message $sent, int $threadId, ?int $upTo = null): void
    {
        $thread = $this->threads->find($threadId);
        $user   = $sent->sentBy ?? $sent->account->usr;

        if (null === $thread || null === $user || false === $this->mayArchive($thread, $user)) {
            return;
        }

        $messages = array_values(array_filter(
            $thread->messages->toArray(),
            static fn (Message $message): bool => null === $upTo || $message->id <= $upTo,
        ));

        if ([] === $messages) {
            return;
        }

        // Marked read first where the sender asked archiving to do that (#1242).
        $this->status->readOnArchive($messages, $user);
        $this->status->archive($messages, $user);
    }

    /**
     * What the Archive button asks: the owner, or a member of a shared mailbox
     * who may organize its mail. The owner by id rather than by object, since
     * the send may have cleared the entity manager, and the same person is
     * then a second object for the same row.
     */
    private function mayArchive(MessageThread $thread, User $user): bool
    {
        $account = $thread->account;

        if (null === $account || null === $user->id) {
            return false;
        }

        return $account->usr?->id === $user->id || true === $this->access->rightsFor($user, $account)->mayOrganize();
    }
}
