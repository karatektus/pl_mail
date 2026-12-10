<?php

declare(strict_types=1);

namespace App\Domain\DTO\Calendar;

/**
 * An event's description, split into what a person wrote and how to join.
 *
 * `body` is the description with the meeting block taken out — the block is
 * drawn as a card instead — and is empty when the block was all there was.
 */
final readonly class EventDescription
{
    public function __construct(
        public string         $body,
        public ?OnlineMeeting $meeting,
    ) {
    }
}
