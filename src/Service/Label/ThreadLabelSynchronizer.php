<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps a thread's labels equal to the union of its messages' labels
 * (Gmail semantics: a thread appears under a label if ANY message in it
 * carries that label), and its unread count and last activity with them.
 *
 * Called after any message-level label mutation and by MessageThreader
 * when attaching newly-synced messages.
 *
 * "Its messages" means the messages that point at the thread now, in memory,
 * and not what $thread->messages holds. The threader attaches a message on the
 * owning side only, and the rules label new mail after threading and before
 * the batch's flush: at that moment the collection of a thread opened in the
 * batch is empty, and that of a stored thread is loaded from a database where
 * the new row has no thread yet. Taking the union over the collection alone
 * removed the label a rule had just put on a new message from its thread.
 *
 * Fixed here rather than by having the threader add every message to the
 * collection: adding to an uninitialised collection loads it, which would
 * hydrate the whole conversation for every reply a sync brings in. This
 * method loads it anyway, and only runs when a label has changed.
 *
 * **What this writes is not the last word.** The union is taken over the
 * messages this request loaded, and another request may be changing the same
 * conversation: one taking label L off a message while the other put L on a
 * second message left the conversation without L. The database keeps the
 * union itself since #1309 (Version20261227120000), with the conversation
 * locked, and puts back a label removed here that a message still wears. This
 * stays so that the request that made the change sees its result — the row it
 * renders, holdsSetAsideMail() below — without reading the conversation again.
 */
final readonly class ThreadLabelSynchronizer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function sync(MessageThread $thread): void
    {
        $union    = [];
        $messages = $this->messagesOf($thread);
        $wasAside = $thread->holdsSetAsideMail();

        foreach ($messages as $message) {
            foreach ($message->labels as $label) {
                $union[(int) $label->id] = $label;
            }
        }

        // Remove thread labels no message carries anymore.
        foreach ($thread->labels as $threadLabel) {
            if (false === array_key_exists((int) $threadLabel->id, $union)) {
                $thread->removeLabel($threadLabel);
            }
        }

        // Add labels the thread is missing.
        foreach ($union as $label) {
            $thread->addLabel($label);
        }

        // The unread count and the place in the list with them, whenever Spam
        // or the bin is involved before or after: which messages count depends
        // on which are in them, and a label change is how that changes. See
        // MessageThread::unreadAmong() and lastActivityAmong(). A conversation
        // that has never touched either keeps what it was given.
        if (true === $wasAside || true === $thread->holdsSetAsideMail()) {
            $thread->unreadCount   = MessageThread::unreadAmong($messages);
            $thread->lastMessageAt = MessageThread::lastActivityAmong($messages) ?? $thread->lastMessageAt;
        }
    }

    /**
     * The stored messages, plus whatever the unit of work holds for this
     * thread that the database does not know about yet, minus any that have
     * since been moved to another thread in memory.
     *
     * New rows are not in the identity map until they are flushed, hence the
     * scheduled insertions beside it.
     *
     * @return array<int, Message> keyed by object id, so a message found both
     *                             ways counts once
     */
    private function messagesOf(MessageThread $thread): array
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $messages   = [];

        foreach ([
            $thread->messages,
            $unitOfWork->getIdentityMap()[Message::class] ?? [],
            $unitOfWork->getScheduledEntityInsertions(),
        ] as $candidates) {
            foreach ($candidates as $candidate) {
                if ($candidate instanceof Message && $candidate->thread === $thread) {
                    $messages[spl_object_id($candidate)] = $candidate;
                }
            }
        }

        return $messages;
    }
}
