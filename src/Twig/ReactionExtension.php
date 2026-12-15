<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Mail\Reaction\ConversationReactions;
use App\Domain\DTO\Mail\Reaction\ReactionChip;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\Reaction\ConversationReactionResolver;
use App\Service\Mail\Reaction\ReactionPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Reactions in the conversation view (#1151).
 *
 *   message_reactions(message)  the chips under a message
 *   can_react(message)          whether to offer the reaction button on it
 *
 * Both read the message's whole conversation, once per conversation per
 * request however many messages ask: every _thread_message include renders
 * one message and asks for its own, and the fold and the streams that add a
 * sent reply include it without the conversation's list to hand.
 *
 * Drawing is not the guard. ReactionController asks the same policy again,
 * and the mailbox's send right besides.
 */
final class ReactionExtension extends AbstractExtension implements ResetInterface
{
    /**
     * Per request, and only per request: ResetInterface empties it between
     * them. The server keeps this object alive from one request to the next
     * (a FrankenPHP worker serves many), and without the reset the first
     * drawing of a conversation was the one every later request got — a
     * reaction recognised after it, by the backfill or by a reaction sent
     * meanwhile, was hidden as a message by the controller, which asks afresh,
     * and never drawn as a chip.
     *
     * @var array<int, ConversationReactions> thread id => what it holds
     */
    private array $memo = [];

    public function __construct(
        private readonly ConversationReactionResolver $resolver,
        private readonly ReactionPolicy               $policy,
        private readonly MailboxAccess                $access,
        private readonly Security                     $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('message_reactions', $this->reactionsOf(...)),
            new TwigFunction('can_react', $this->canReact(...)),
        ];
    }

    /** @return list<ReactionChip> */
    public function reactionsOf(Message $message): array
    {
        return $this->conversationOf($message)->chipsOf($message);
    }

    public function canReact(Message $message): bool
    {
        $user = $this->security->getUser();

        // The setting first: it is off for nearly everybody, and then nothing
        // else needs asking.
        if (false === $user instanceof User || false === $user->sendReactions) {
            return false;
        }

        if (false === $this->access->rightsForReader($user, $message->account)->maySend()) {
            return false;
        }

        return null === $this->policy->refusal($user, $message, $this->conversationOf($message));
    }

    /**
     * Forget what was read, for a response that draws a conversation after
     * changing it — ReactionController, right after a reaction was sent.
     */
    public function forget(): void
    {
        $this->memo = [];
    }

    public function reset(): void
    {
        $this->forget();
    }

    private function conversationOf(Message $message): ConversationReactions
    {
        $thread = $message->thread;

        if (null === $thread || null === $thread->id) {
            return $this->resolver->of([$message]);
        }

        return $this->memo[$thread->id] ??= $this->resolver->of($thread->messages);
    }
}
