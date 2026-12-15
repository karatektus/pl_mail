<?php

declare(strict_types=1);

namespace App\Service\Mail\Reaction;

use App\Domain\Exception\ReactionRefused;
use App\Domain\Helper\EmailReaction;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\Mail\Message\MessageSendRepository;
use App\Service\Label\LabelChangePropagator;
use App\Service\Mail\DraftPersister;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Mail\MessageEraser;
use App\Service\Mail\ReplyDraftBuilder;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends a reaction (#1151): one emoji, as a reply to everybody the message
 * went to, in Gmail's format.
 *
 * A reaction is a reply like any other on the way out, so it is built and
 * sent as one: ReplyDraftBuilder decides who it goes to and from which
 * address, DraftPersister files it into the conversation, and the send queue
 * sends it as it sends every message — the account's own transport, the Sent
 * copy, the retries. What makes it a reaction is the emoji on the row, which
 * MessageSendService turns into the three-part body (ReactionBody). Sending
 * it through a path of its own, as ReadReceiptSender does, would have meant a
 * second copy of all of that, for a message that unlike a receipt belongs in
 * the conversation and in Sent.
 *
 * To everybody, as Gmail sends one: a reaction is said in front of the people
 * the message was said in front of. ReactionPolicy has already refused the
 * mail where that is more than Google's twenty or where the user was a blind
 * copy.
 *
 * Held and undoable like a written reply (#1155), as Gmail holds one for its
 * Undo Send window: a reaction is a mail in everybody's inbox, and a wrong tap
 * is the likeliest way to send one. The row is in the conversation the moment
 * this returns, so the chip is there at once; the send follows the hold.
 *
 * The web controller and Email/react both come here; the apps build no MIME.
 */
final readonly class ReactionSender
{
    /**
     * How long the send queue holds a reaction: the ten seconds a written mail
     * is held for (ComposeController::SEND_DELAY_MS).
     */
    public const int HOLD_MS = 10_000;

    /**
     * How long Undo is offered: shorter than the hold, for the reason
     * ComposeController::CANCEL_WINDOW_MS gives — an offer that runs to the
     * last moment of the hold is one that loses the race to the send.
     */
    public const int UNDO_WINDOW_MS = 8_000;

    public function __construct(
        private ReplyDraftBuilder            $replies,
        private DraftPersister               $drafts,
        private ConversationReactionResolver $resolver,
        private ReactionPolicy               $policy,
        private MessageBusInterface          $bus,
        private TranslatorInterface          $translator,
        private MailChangeRecorder           $changes,
        private EntityManagerInterface       $em,
        private MessageSendRepository        $sends,
        private MessageEraser                $eraser,
        private LabelChangePropagator        $labelChanges,
    ) {}

    /**
     * React to the message, and say with which row.
     *
     * The person's right to send from the mailbox is the caller's to have
     * asked (see ReactionPolicy).
     *
     * @throws InvalidArgumentException when the emoji is not one emoji
     * @throws ReactionRefused          when the message may not be reacted to
     */
    public function react(User $user, Message $message, string $emoji): Message
    {
        if (false === EmailReaction::isEmoji($emoji)) {
            throw new InvalidArgumentException('Not one emoji.');
        }

        $conversation = null === $message->thread ? [$message] : $message->thread->messages;
        $refusal      = $this->policy->refusal($user, $message, $this->resolver->of($conversation));

        if (null !== $refusal) {
            throw new ReactionRefused($refusal);
        }

        $account  = $message->account;
        $reaction = $this->replies->reply($message, $account, replyAll: true);

        $reaction->reaction = $emoji;
        $reaction->sentBy   = $user;
        $reaction->bodyHtml = $this->fallback($user, $reaction->fromAddress ?? $account->email, $account->senderNameFor($reaction->fromAddress ?? $account->email), $emoji);

        // Saved the way the composer saves a reply, so it is a draft of this
        // conversation until the send turns it into sent mail. The plain part
        // is derived from the HTML there, as for every draft.
        $this->drafts->save($reaction, $account, $reaction->fromAddress);

        // The message reacted to has a new chip, which a JMAP client learns
        // only from a change to that Email; the reaction's own creation was
        // announced by the save.
        $this->changes->emailChanged((int) $message->account->id, (string) $message->id, created: false, thread: $message->thread);
        $this->em->flush();

        // The row's schedule as it stands, which for a reaction is none: the
        // envelope is honoured only while the row still says the same.
        $this->bus->dispatch(
            new SendMessageMessage((int) $reaction->id, $reaction->submissionSendAt),
            [new DelayStamp(self::HOLD_MS)],
        );

        return $reaction;
    }

    /**
     * Take a reaction back while it has not left (#1155), and say whether it
     * was in time.
     *
     * In time, it is erased: unlike a written reply there is nothing to reopen,
     * and a reaction that was never sent leaves nothing behind, in the
     * conversation or in the provider's Drafts. Too late — the send queue has
     * claimed it — nothing is touched, and it stays the chip it is, since a
     * sent reaction cannot be taken back. Which of the two is decided in one
     * statement (MessageSendRepository::cancelSend), so the answer cannot
     * disagree with what the handler does.
     *
     * Only the person who sent it may: a reaction is said in their name. The
     * right to send from the mailbox is the caller's to have asked, as for
     * react().
     *
     * @throws InvalidArgumentException when the message is not this user's reaction
     */
    public function undo(User $user, Message $reaction): bool
    {
        if (null === $reaction->reaction || $reaction->sentBy?->id !== $user->id) {
            throw new InvalidArgumentException('Not a reaction of this user.');
        }

        if (null !== $reaction->sentAt || false === $this->sends->cancelSend((int) $reaction->id)) {
            return false;
        }

        $thread    = $reaction->thread;
        $target    = $this->targetOf($reaction)?->id;
        $accountId = (int) $reaction->account->id;

        // Before the row goes, because propagation reads the address off it:
        // a draft the account mirrors to its provider goes from there too.
        $this->labelChanges->delete([$reaction]);
        $this->eraser->erase($reaction);

        // The chip it made goes with it, which a JMAP client learns only from a
        // change to the Email it was drawn on.
        if (null !== $target) {
            $this->changes->emailChanged($accountId, (string) $target, created: false, thread: $thread);
        }

        $this->em->flush();

        return true;
    }

    /** The message a reaction is drawn on, where it is in the conversation. */
    public function targetOf(Message $reaction): ?Message
    {
        $conversation = null === $reaction->thread ? [$reaction] : $reaction->thread->messages;
        $target       = $this->resolver->of($conversation)->targetIdOf($reaction);

        foreach ($conversation as $message) {
            if ($message->id === $target) {
                return $message;
            }
        }

        return null;
    }

    /**
     * What a client that does not know reactions shows: the emoji, large, and
     * a line saying who reacted — in the sender's language, since it is the
     * sender's words.
     */
    private function fallback(User $user, ?string $address, ?string $name, string $emoji): string
    {
        $line = $this->translator->trans('reactions.fallback', [
            '%name%'  => $name ?: (trim(sprintf('%s %s', $user->nameFirst, $user->nameLast)) ?: (string) $address),
            '%emoji%' => $emoji,
        ], 'messages', $user->locale);

        return sprintf(
            '<p style="font-size:48px;line-height:1.2;margin:0 0 16px">%s</p><p>%s</p>',
            htmlspecialchars($emoji, ENT_QUOTES | ENT_HTML5),
            htmlspecialchars($line, ENT_QUOTES | ENT_HTML5),
        );
    }
}
