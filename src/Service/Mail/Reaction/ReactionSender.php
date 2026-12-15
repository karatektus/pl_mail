<?php

declare(strict_types=1);

namespace App\Service\Mail\Reaction;

use App\Domain\Exception\ReactionRefused;
use App\Domain\Helper\EmailReaction;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Service\Mail\DraftPersister;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Mail\ReplyDraftBuilder;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Messenger\MessageBusInterface;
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
 * No undo window, unlike a written reply. The row is in the conversation the
 * moment this returns, so the chip is there at once; the send follows.
 *
 * The web controller and Email/react both come here; the apps build no MIME.
 */
final readonly class ReactionSender
{
    public function __construct(
        private ReplyDraftBuilder            $replies,
        private DraftPersister               $drafts,
        private ConversationReactionResolver $resolver,
        private ReactionPolicy               $policy,
        private MessageBusInterface          $bus,
        private TranslatorInterface          $translator,
        private MailChangeRecorder           $changes,
        private EntityManagerInterface       $em,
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

        $this->bus->dispatch(new SendMessageMessage((int) $reaction->id));

        return $reaction;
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
