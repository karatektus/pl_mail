<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Reaction;

/**
 * One emoji under a message, and who reacted with it (#1151).
 *
 * People rather than reaction mails: somebody who sent the same emoji twice
 * counts once, as they would in any chat. Gmail lets a person react up to
 * twenty times to one message, with as many different emoji, and each of
 * those is a chip of its own.
 */
final readonly class ReactionChip
{
    /**
     * @param list<string> $people names, or addresses where a sender gave none,
     *                             in the order they reacted; the user's own
     *                             reaction is not among them, see $mine
     */
    public function __construct(
        public string $emoji,
        public array  $people,
        /** Whether the user reacted with this one too. */
        public bool   $mine,
    ) {}

    /**
     * How many people reacted with it, the user included.
     *
     * A method where a property would be the house rule: a readonly class
     * cannot carry a hooked property, and a stored count could disagree with
     * the list it counts.
     */
    public function count(): int
    {
        return count($this->people) + (true === $this->mine ? 1 : 0);
    }
}
