<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property\ICalendar\DateTime as ICalDateTime;
use Sabre\VObject\TimeZoneUtil;

/**
 * Which of iCalendar's three kinds of time a DTSTART is (RFC 5545 §3.3.5).
 *
 * A time with a TZID is on that zone's clock, one ending in `Z` is an instant,
 * and one with neither floats: it is that hour on whatever clock the reader
 * has. The two readers of iCalendar here looked at the TZID alone, so an
 * instant and a floating time both came out as "no zone" and could not be told
 * apart afterwards (#1133).
 */
final class IcsTimeZone
{
    /** An IANA name, 'UTC' for an instant, or null for a date or a floating time. */
    public static function ofStart(VEvent $vevent): ?string
    {
        $start = $vevent->select('DTSTART')[0] ?? null;

        if (false === $start instanceof ICalDateTime || true === $start->isFloating()) {
            return null;
        }

        $tzid = trim((string) ($start['TZID'] ?? ''));

        if ('' === $tzid) {
            return 'UTC';
        }

        try {
            return new \DateTimeZone($tzid)->getName();
        } catch (\Exception) {
            // Not an IANA name: "W. Europe Standard Time", say.
        }

        try {
            $name = TimeZoneUtil::getTimeZone($tzid, $vevent->parent instanceof VCalendar ? $vevent->parent : null, true)->getName();
        } catch (\Exception) {
            // Nobody can say which zone was meant. sabre then hands out the
            // digits as they stand, and floating is what those are.
            return null;
        }

        // sabre can answer with a bare offset. The instant it gives is right,
        // and an offset is no zone to put on an event.
        return true === TimezoneHelper::isKnown($name) ? $name : 'UTC';
    }
}
