<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Reaction;

use App\Entity\Mail\Message;

/**
 * The reactions of one conversation, paired with the messages they react to
 * (#1151) — what ConversationReactionResolver read out of it.
 *
 * Keyed by message id. A message without an id (not yet persisted) can be
 * neither a reaction found here nor a target, which is the right answer for
 * both: there is nothing on screen to put it on.
 */
final readonly class ConversationReactions
{
    /**
     * @param array<int, int>                $targetOf reaction message id => the id of the message it reacts to
     * @param array<int, list<ReactionChip>> $chips    target message id => its chips, in the order the emoji first came
     * @param array<int, int>                $ownCount target message id => how many reactions the user sent it
     */
    public function __construct(
        public array $targetOf = [],
        public array $chips = [],
        public array $ownCount = [],
    ) {}

    /**
     * Whether this message is a reaction drawn on another one, and so not
     * drawn as a message of its own.
     */
    public function isShownElsewhere(Message $message): bool
    {
        return null !== $message->id && true === isset($this->targetOf[$message->id]);
    }

    /** @return list<ReactionChip> */
    public function chipsOf(Message $message): array
    {
        return null === $message->id ? [] : ($this->chips[$message->id] ?? []);
    }

    /** The id of the message this reaction is drawn on, or null when it is not drawn on one. */
    public function targetIdOf(Message $message): ?int
    {
        return null === $message->id ? null : ($this->targetOf[$message->id] ?? null);
    }

    /** How many reactions the user has sent to this message — Gmail's limit is per person. */
    public function ownCountOf(Message $message): int
    {
        return null === $message->id ? 0 : ($this->ownCount[$message->id] ?? 0);
    }

    /**
     * The messages without the reactions drawn elsewhere, in the order given.
     *
     * @param list<Message> $messages
     *
     * @return list<Message>
     */
    public function withoutReactions(array $messages): array
    {
        return array_values(array_filter(
            $messages,
            fn (Message $message): bool => false === $this->isShownElsewhere($message),
        ));
    }
}
