<?php

declare(strict_types=1);

namespace App\Service\Gmail;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Repository\Insight\MailInsight\MailInsightRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Imap\MessageThreader;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Mail\MessageEraser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Give one message Gmail filed under another account back to the Gmail account
 * it came from.
 *
 * An account taken for one Gmail collects for was handed the whole Gmail
 * mailbox (#842), and choosing a Gmail account by mistake does the same. Saying
 * No only decides where new mail goes, and a sync changes nothing: it finds the
 * row by its Gmail id and updates it where it is.
 *
 * The row is moved and not erased and fetched again, which would be simpler.
 * What the person did with it here is on the row and its conversation (a pin,
 * a snooze, a tab chosen by hand, a calendar entry read from it), and Gmail has
 * none of that to give back.
 *
 * To an app it is a message gone from one account and new in the other: JMAP
 * keeps changes per account.
 */
readonly class GmailMailReturner
{
    public function __construct(
        private MessageRepository      $messages,
        private MailInsightRepository  $insights,
        private GmailMessageBuilder    $messageBuilder,
        private MessageThreader        $threader,
        private MessageEraser          $eraser,
        private MailChangeRecorder     $changes,
        private EntityManagerInterface $em,
    ) {}

    public function giveBack(int $messageId): void
    {
        $message = $this->messages->find($messageId);
        $carrier = $message?->gmailCarrierAccount;

        if (null === $message || null === $carrier || true === GmailifyLinks::isOwnCopy($message)) {
            return;
        }

        // Stored again on the Gmail account since: that row is the one its
        // sync keeps, and the id is unique per account.
        if (null !== $this->messages->findOneBy(['account' => $carrier, 'gmailId' => $message->gmailId])) {
            $this->eraser->erase($message);
            $this->em->flush();

            return;
        }

        $from   = $message->account;
        $before = $message->thread;

        // Ahead of the move, while the id is still this account's.
        $this->changes->emailDestroyed((int) $from->id, (string) $message->id, $before);

        $message->account             = $carrier;
        $message->gmailCarrierAccount = null;

        $this->moveLabels($message, $from, $carrier);
        $this->moveInsights($message, $carrier);

        if (null !== $before) {
            $before->removeMessage($message);
        }

        $this->threader->assignThread($message, $carrier, recordArrival: false);

        $after = $message->thread;

        if (null !== $after) {
            $after->addMessage($message);
            $this->threader->recordActivity($message, $after);

            if (null !== $before) {
                $this->carryState($before, $after);

                foreach ($this->insights->findBy(['message' => $message]) as $insight) {
                    $insight->thread = $after;
                }

                $this->eraser->settleThread($before, (int) $from->id);
            }
        }

        // The thread may be new, and has no id to announce before this.
        $this->em->flush();

        $this->changes->emailChanged((int) $carrier->id, (string) $message->id, created: true, thread: $after);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Gmail's labels as the Gmail account has them, and none that only the
     * other account knows. A change Gmail has not confirmed yet is left for
     * the sync: the stored ids predate it.
     */
    private function moveLabels(Message $message, Account $from, Account $carrier): void
    {
        foreach ($message->labels->toArray() as $label) {
            if (false === $label->isSystem && null === $label->bindingFor($carrier) && null !== $label->bindingFor($from)) {
                $message->removeLabel($label);
            }
        }

        if (null === $message->labelsTouchedAt) {
            $this->messageBuilder->applyTranslatedLabels($message, $message->gmailLabelIds ?? [], $carrier, $carrier);
        }
    }

    /** Where the Gmail account has an insight for the same thing, this one stays and loses its link. */
    private function moveInsights(Message $message, Account $carrier): void
    {
        foreach ($this->insights->findBy(['message' => $message]) as $insight) {
            if (null !== $this->insights->findOneBy(['account' => $carrier, 'dedupeKey' => $insight->dedupeKey])) {
                $insight->message = null;

                continue;
            }

            $insight->account = $carrier;
        }
    }

    /**
     * What somebody did with the conversation as a whole, which is nowhere but
     * on it. The first message to move brings it; the rest find it set.
     */
    private function carryState(MessageThread $before, MessageThread $after): void
    {
        $after->starredAt    ??= $before->starredAt;
        $after->snoozedUntil ??= $before->snoozedUntil;

        // Whole, its end with it, as ThreadMerger does.
        if (null === $after->pinnedAt) {
            $after->pinnedAt    = $before->pinnedAt;
            $after->pinnedUntil = $before->pinnedUntil;
        }

        if (null === $after->categoryPinnedAt && null !== $before->categoryPinnedAt) {
            $after->category         = $before->category;
            $after->userCategory     = $before->userCategory;
            $after->categoryPinnedAt = $before->categoryPinnedAt;
        }

        // Already shown: moving it does not make it new.
        if (null === $after->listedAt) {
            $after->listedAt = $before->listedAt;
        }
    }
}
