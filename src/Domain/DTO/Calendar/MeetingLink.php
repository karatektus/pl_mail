<?php

declare(strict_types=1);

namespace App\Domain\DTO\Calendar;

/**
 * A secondary link out of a meeting invitation: "Need help?", "Meeting
 * options", "Find a local number". Label and address as the organiser's
 * client wrote them.
 */
final readonly class MeetingLink
{
    public function __construct(
        public string $label,
        public string $url,
    ) {
    }
}
