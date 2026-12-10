<?php

declare(strict_types=1);

namespace App\Domain\DTO\Calendar;

/**
 * One phone number an online meeting can be joined on.
 *
 * `number` is what is shown, without the ",,268738779#" a phone dials after it:
 * that tail is the conference ID, shown once on its own row, and repeating it
 * on every number makes the list unreadable. `telUri` keeps it, so tapping the
 * number on a phone dials straight into the call.
 */
final readonly class MeetingDialIn
{
    public function __construct(
        public string  $number,
        public string  $telUri,
        /** "Germany, Frankfurt" — the organiser's words, when they gave any. */
        public ?string $place,
    ) {
    }
}
