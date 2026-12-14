<?php

declare(strict_types=1);

namespace App\Domain\DTO\Calendar;

use App\Domain\Enum\Calendar\MeetingProvider;

/**
 * How to get into an event's video call, read out of the event.
 *
 * Every field but the join link is optional: a Zoom link in a location has
 * nothing else, a Teams invitation has everything. `rawText` is the block the
 * fields were read from, kept so the card can show it whole on request — the
 * card shows what plMail understood, and a line it did not (a video-device
 * tenant key, say) must not be lost by tidying it away.
 */
final readonly class OnlineMeeting
{
    /**
     * @param list<MeetingDialIn> $dialIns
     * @param list<MeetingLink>   $links
     */
    public function __construct(
        public MeetingProvider $provider,
        public string          $joinUrl,
        public ?string         $meetingId = null,
        public ?string         $passcode = null,
        public array           $dialIns = [],
        public ?string         $conferenceId = null,
        public array           $links = [],
        public ?string         $rawText = null,
    ) {
    }
}
