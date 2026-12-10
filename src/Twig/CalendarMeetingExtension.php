<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Calendar\EventDescription;
use App\Entity\Calendar\CalendarEvent;
use App\Service\Calendar\OnlineMeetingReader;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `calendar_event_description(event)` — the event's description with its
 * video-call block lifted out into an OnlineMeeting, see OnlineMeetingReader.
 *
 * A function rather than a controller variable for the reason
 * CalendarAlertExtension gives: the details dialog is rendered by more than
 * one action, and the one that forgot the variable would show the Teams
 * boilerplate again.
 */
final class CalendarMeetingExtension extends AbstractExtension
{
    public function __construct(
        private readonly OnlineMeetingReader $reader,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('calendar_event_description', $this->describe(...)),
        ];
    }

    public function describe(CalendarEvent $event): EventDescription
    {
        $jscalendar  = $event->jscalendar;
        $description = $jscalendar['description'] ?? '';

        return $this->reader->read(
            \is_string($description) ? $description : '',
            $jscalendar,
            $event->location,
        );
    }
}
