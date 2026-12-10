<?php

declare(strict_types=1);

namespace App\Service\Calendar;

use App\Domain\DTO\Calendar\EventDescription;
use App\Domain\DTO\Calendar\MeetingDialIn;
use App\Domain\DTO\Calendar\MeetingLink;
use App\Domain\DTO\Calendar\OnlineMeeting;
use App\Domain\Enum\Calendar\MeetingProvider;

/**
 * Finds the video call in an event, and takes the Teams and Google Meet
 * boilerplate out of its description.
 *
 * Outlook appends forty lines to every Teams invitation's description: two
 * underscore rules, a join link, the meeting ID and passcode, a dial-in number
 * with its tel: twin in angle brackets, a "System reference" URL three lines
 * long, a video-device tenant key, and links to help pages. Shown as text it
 * buries the two lines a person wrote above it and makes the one thing anybody
 * wants from it — the join link — the hardest thing on the screen to find.
 *
 * WHAT IS READ, AND HOW
 * ─────────────────────
 * The block is found by its shape, not its words: a rule of underscores
 * followed closely by a teams.microsoft.com link. The words are in the
 * organiser's language ("Besprechungs-ID", "ID de réunion"), and a list of
 * labels would be right for the languages somebody remembered and wrong for
 * the rest. The same holds inside the block, which is read by position and
 * form: the first "label: digit groups" line is the meeting ID, the
 * "label: token" line under it the passcode, a line starting with "+" and
 * digits a phone number, and "label: digits#" the phone conference ID. Teams
 * has written them in that order in both of its formats (the older "Click here
 * to join the meeting<…>" one and the newer "Join: https://…/meet/…" one).
 *
 * Google Calendar's Meet block (fenced by `-::~:~::~…::-` rules) is read the
 * same way, see googleBlock().
 *
 * For an event without such a block, the join link alone comes from the
 * JSCalendar virtualLocations (what a Graph- or Google-synced event carries,
 * phone numbers included, and an invitation's CONFERENCE property), then the
 * location, then the first recognisable link in the description. Those
 * descriptions are left as they are: Zoom adds a line or two, not a
 * page, and cutting text out of a description on a guess costs more than the
 * line it would save.
 *
 * Only http(s) links become the join button, and only tel: links become
 * numbers. The text came off somebody's mail; a `javascript:` URL in a
 * description must stay text.
 */
final class OnlineMeetingReader
{
    /** A rule of underscores, as Outlook draws one around the block. */
    private const string RULE = '/^\s*_{10,}\s*$/';

    /** Google's fence: "-::~:~::~:~:~ … ~:~::~:~::-". */
    private const string GOOGLE_RULE = '/^\s*-::~[:~]{10,}::-\s*$/';

    /** Vendor property on a phone virtualLocation: the PIN to key in after dialling. */
    public const string PIN = 'plmail.org:pin';

    /** How far above a Zoom/Webex/GoTo join link its block may start. */
    private const int BRAND_WINDOW = 10;

    /** How many lines after a rule the Teams link may appear for the rule to open a Teams block. */
    private const int OPENING_WINDOW = 6;

    /**
     * @param array<string,mixed> $jscalendar
     */
    public function read(string $description, array $jscalendar = [], ?string $location = null): EventDescription
    {
        $description = trim(str_replace(["\r\n", "\r"], "\n", $description));
        $block       = $this->teamsBlock($description)
            ?? $this->googleBlock($description)
            ?? $this->brandedBlock($description);

        if (null !== $block) {
            return $block;
        }

        $joinUrl = $this->virtualLocationUrl($jscalendar)
            ?? $this->firstJoinUrl((string) $location)
            ?? $this->firstJoinUrl($description);

        $meeting = null;

        if (null !== $joinUrl) {
            [$dialIns, $pin] = $this->virtualDialIns($jscalendar);

            $meeting = new OnlineMeeting(
                provider:     MeetingProvider::ofJoinUrl($joinUrl) ?? MeetingProvider::OTHER,
                joinUrl:      $joinUrl,
                dialIns:      $dialIns,
                conferenceId: $pin,
            );
        }

        return new EventDescription($description, $meeting);
    }

    // ── The Teams block ────────────────────────────────────────────────────

    private function teamsBlock(string $description): ?EventDescription
    {
        $lines = explode("\n", $description);
        $count = \count($lines);

        for ($start = 0; $start < $count; ++$start) {
            if (1 !== preg_match(self::RULE, $lines[$start]) || !$this->opensTeamsBlock($lines, $start)) {
                continue;
            }

            // The block runs to the LAST rule, not the next one: the newer
            // format draws a short rule under the passcode, inside the block.
            // Without a closing rule it runs to the end, which is where Outlook
            // puts it.
            $end = $count - 1;

            for ($i = $count - 1; $i > $start; --$i) {
                if (1 === preg_match(self::RULE, $lines[$i])) {
                    $end = $i;

                    break;
                }
            }

            $block   = \array_slice($lines, $start + 1, $end - $start - 1);
            $meeting = $this->parseBlock($block, MeetingProvider::TEAMS);

            if (null === $meeting) {
                return null;
            }

            $body = trim(implode("\n", [
                ...\array_slice($lines, 0, $start),
                ...\array_slice($lines, $end + 1),
            ]));

            return new EventDescription($body, $meeting);
        }

        return null;
    }

    /**
     * @param list<string> $lines
     */
    private function opensTeamsBlock(array $lines, int $rule): bool
    {
        $window = \array_slice($lines, $rule + 1, self::OPENING_WINDOW);

        foreach ($window as $line) {
            foreach ($this->urlsIn($line) as $url) {
                if (MeetingProvider::TEAMS === MeetingProvider::ofJoinUrl($url)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The fields of a Teams, Zoom, Webex or GoTo block. One reader for all
     * four, because they are the same shape in different clothes: a join
     * link, an ID with a password under it, phone numbers that start with "+",
     * and help links. What differs is caught by alternatives in the patterns,
     * each marked with the format that needs it.
     *
     * @param list<string> $block
     */
    private function parseBlock(array $block, MeetingProvider $provider): ?OnlineMeeting
    {
        $joinUrl      = null;
        $meetingId    = null;
        $passcode     = null;
        $conferenceId = null;
        $dialIns      = [];
        $links        = [];
        $expectPass   = false;
        $lastDialIn   = null;
        $seenNumbers  = [];

        // Teams: the newer format's /meet/ link is the join link; its
        // /l/meetup-join/ one is the "System reference" further down. The older
        // format has only meetup-join. So /meet/ wins wherever it is. For the
        // others the first join link is the one.
        foreach ($block as $line) {
            foreach ($this->urlsIn($line) as $url) {
                if ($provider !== MeetingProvider::ofJoinUrl($url)) {
                    continue;
                }

                if (null === $joinUrl || (MeetingProvider::TEAMS === $provider && str_contains((string) parse_url($url, PHP_URL_PATH), '/meet/'))) {
                    $joinUrl = $url;
                }
            }
        }

        if (null === $joinUrl) {
            return null;
        }

        foreach ($block as $line) {
            $line = $this->normalised($line);

            if ('' === $line || 1 === preg_match(self::RULE, $line)) {
                continue;
            }

            // Teams: "+49 69 365057567,,268738779#<tel:+4969365057567,,268738779#>   Germany, Frankfurt"
            // Zoom:  "+496938079883,,88123456789#,,,,*123456# Germany" (one tap: ID and passcode dialled)
            // Webex: "+49-619-6781-9736 Germany Toll"
            // GoTo:  "Germany: +49 721 9881 4161" — the place first, handled below
            $dialIn = null;

            if (1 === preg_match('/^(\+[\d\s()\/.\-]{6,})((?:,+[\d#*]+)*)\s*(?:<(tel:[^>\s]+)>)?\s*(.*)$/u', $line, $m)) {
                $number = trim($m[1]);
                $tel    = '' !== $m[3] ? $m[3] : 'tel:'.preg_replace('/[^\d+]/', '', $number).$m[2];
                $dialIn = new MeetingDialIn($number, str_replace('#', '%23', $tel), '' !== trim($m[4]) ? trim($m[4]) : null);
            } elseif (1 === preg_match('/^([^:+\d<>]{2,40}):\s*(\+[\d\s()\/.\-]{6,})$/u', $line, $m)) {
                $number = trim($m[2]);
                $dialIn = new MeetingDialIn($number, 'tel:'.preg_replace('/[^\d+]/', '', $number), trim($m[1]));
            }

            if (null !== $dialIn) {
                // Zoom lists every number twice — under "One tap mobile" and
                // again under "Dial by your location". The first, which dials
                // the ID and passcode too, is the one kept.
                $digits = preg_replace('/\D/', '', $dialIn->number);

                if (!isset($seenNumbers[$digits])) {
                    $seenNumbers[$digits] = true;
                    $dialIns[]            = $dialIn;
                    $lastDialIn           = array_key_last($dialIns);
                }

                $expectPass = false;

                continue;
            }

            // The newer format puts the place on the line below the number.
            if (null !== $lastDialIn && null === $dialIns[$lastDialIn]->place && $this->isPlainText($line)) {
                $previous            = $dialIns[$lastDialIn];
                $dialIns[$lastDialIn] = new MeetingDialIn($previous->number, $previous->telUri, $line);
                $lastDialIn          = null;

                continue;
            }

            $lastDialIn = null;

            if (null === $conferenceId && 1 === preg_match('/^[^:<>]{2,40}:\s*(\d[\d\s]{3,}#)$/u', $line, $m)) {
                $conferenceId = trim($m[1]);

                continue;
            }

            if (null === $meetingId && 1 === preg_match('/^[^:<>]{2,40}:\s*(\d{3}(?:[\s\-]?\d{1,4}){2,})$/u', $line, $m)) {
                $meetingId  = trim($m[1]);
                $expectPass = true;

                continue;
            }

            if ($expectPass) {
                $expectPass = false;

                if (1 === preg_match('/^[^:<>]{2,40}:\s*([^\s<>:]{3,32})$/u', $line, $m)) {
                    $passcode = $m[1];

                    continue;
                }
            }

            // Outlook writes "label<url>"; Zoom, Webex and GoTo write
            // "label: url" ("Find your local number: https://…").
            $labelled = str_contains($line, '<') ? $this->labelledLinksIn($line) : $this->bareLinksIn($line);

            foreach ($labelled as $label => $url) {
                if (null !== MeetingProvider::ofJoinUrl($url) || !str_starts_with($url, 'http')) {
                    continue;
                }

                $links[] = new MeetingLink($label, $url);
            }
        }

        return new OnlineMeeting(
            provider:     $provider,
            joinUrl:      $joinUrl,
            meetingId:    $meetingId,
            passcode:     $passcode,
            dialIns:      $dialIns,
            conferenceId: $conferenceId,
            links:        $links,
            rawText:      trim(implode("\n", $block)),
        );
    }

    // ── Zoom, Webex and GoTo ───────────────────────────────────────────────

    /**
     * The invitation text Zoom, Webex and GoTo write, which has no fence of
     * its own the way Teams' and Google's do.
     *
     * It starts at the earliest line, at most BRAND_WINDOW lines above the
     * first join link, that names the service or is a "-- … --" rule (Webex's
     * "-- Do not delete or change any of the following text. --"). The brand is
     * the one word in these blocks no client translates: "Join Zoom Meeting",
     * "Zoom-Meeting beitreten" and "Zoom ミーティングに参加する" all say Zoom.
     * Without such a line it starts at the link. It runs to the end, which is
     * where all three put it — and where they do not, the text after it is in
     * the card's full-text disclosure rather than gone.
     */
    private function brandedBlock(string $description): ?EventDescription
    {
        $lines = explode("\n", $description);

        foreach ($lines as $index => $line) {
            foreach ($this->urlsIn($line) as $url) {
                $provider = MeetingProvider::ofJoinUrl($url);
                $brand    = null !== $provider ? $provider->brand() : null;

                if (null === $brand || MeetingProvider::TEAMS === $provider || MeetingProvider::MEET === $provider) {
                    continue;
                }

                $start = $index;

                for ($i = max(0, $index - self::BRAND_WINDOW); $i < $index; ++$i) {
                    if (false !== mb_stripos($lines[$i], $brand) || 1 === preg_match('/^\s*-{2,}\s.*\s-{2,}\s*$/u', $lines[$i])) {
                        $start = $i;

                        break;
                    }
                }

                $block   = \array_slice($lines, $start);
                $meeting = $this->parseBlock($block, $provider);

                if (null === $meeting) {
                    return null;
                }

                return new EventDescription(trim(implode("\n", \array_slice($lines, 0, $start))), $meeting);
            }
        }

        return null;
    }

    // ── The Google Meet block ──────────────────────────────────────────────

    /**
     * Google Calendar's invitation block, fenced by two `-::~:~::~…::-` rules:
     *
     *     Join with Google Meet: https://meet.google.com/abc-defg-hij
     *     Or dial: (DE) +49 30 300195061 PIN: 123456789#
     *     More phone numbers: https://tel.meet/abc-defg-hij?pin=123456789
     *
     *     Learn more about Meet at: https://support.google.com/…
     *
     *     Please do not edit this section.
     *
     * Read by shape like the Teams one, for the same reason: "An Google Meet
     * teilnehmen" and "Oder telefonisch teilnehmen" are the same lines in
     * another language. Unlike Teams, Google writes the block with a closing
     * rule every time, so it ends at the NEXT rule.
     */
    private function googleBlock(string $description): ?EventDescription
    {
        $lines = explode("\n", $description);
        $count = \count($lines);
        $start = null;

        for ($i = 0; $i < $count; ++$i) {
            if (1 === preg_match(self::GOOGLE_RULE, $lines[$i])) {
                if (null === $start) {
                    $start = $i;

                    continue;
                }

                return $this->googleBlockBetween($lines, $start, $i);
            }
        }

        return null === $start ? null : $this->googleBlockBetween($lines, $start, $count);
    }

    /**
     * @param list<string> $lines
     */
    private function googleBlockBetween(array $lines, int $start, int $end): ?EventDescription
    {
        $block   = \array_slice($lines, $start + 1, $end - $start - 1);
        $joinUrl = null;
        $dialIns = [];
        $pin     = null;
        $links   = [];

        foreach ($block as $line) {
            $line = $this->normalised($line);

            // "Or dial: (DE) +49 30 300195061 PIN: 123456789#"
            if (1 === preg_match('/(?:\(([A-Z]{2})\)\s*)?(\+[\d\s()\-.]{6,}?)\s+[^\s\d:+][^:]{0,20}:\s*([\d\s]+#?)$/u', $line, $m)) {
                $number    = trim($m[2]);
                $pin     ??= trim($m[3]);
                $digits    = preg_replace('/\s+/', '', trim($m[3]));
                $dialIns[] = new MeetingDialIn(
                    $number,
                    'tel:'.preg_replace('/[^\d+]/', '', $number).',,'.str_replace('#', '%23', (string) $digits),
                    '' !== $m[1] ? $m[1] : null,
                );

                continue;
            }

            foreach ($this->urlsIn($line) as $url) {
                if (MeetingProvider::MEET === MeetingProvider::ofJoinUrl($url)) {
                    $joinUrl ??= $url;

                    continue;
                }

                // "More phone numbers: https://tel.meet/…" — the words before
                // the colon are the link's label.
                $label = trim((string) preg_replace('/:?\s*https?:\/\/.*$/u', '', $line));

                if ('' !== $label) {
                    $links[] = new MeetingLink($label, $url);
                }
            }
        }

        if (null === $joinUrl) {
            return null;
        }

        $body = trim(implode("\n", [
            ...\array_slice($lines, 0, $start),
            ...\array_slice($lines, $end + 1),
        ]));

        return new EventDescription($body, new OnlineMeeting(
            provider:     MeetingProvider::MEET,
            joinUrl:      $joinUrl,
            dialIns:      $dialIns,
            conferenceId: $pin,
            links:        $links,
            rawText:      trim(implode("\n", $block)),
        ));
    }

    // ── Join links outside a Teams block ───────────────────────────────────

    /**
     * @param array<string,mixed> $jscalendar
     */
    private function virtualLocationUrl(array $jscalendar): ?string
    {
        $locations = $jscalendar['virtualLocations'] ?? null;

        if (!\is_array($locations)) {
            return null;
        }

        foreach ($locations as $location) {
            $uri = \is_array($location) ? ($location['uri'] ?? null) : null;

            if (\is_string($uri) && 1 === preg_match('~^https?://~i', $uri)) {
                return $uri;
            }
        }

        return null;
    }

    /**
     * The phone entries among the virtualLocations: what GoogleEventMapper
     * writes for a synced event's conferenceData. The PIN rides along as
     * `plmail.org:pin`, because JSCalendar has no field for one and the tel: URI
     * already carries it for dialling.
     *
     * @param array<string,mixed> $jscalendar
     *
     * @return array{list<MeetingDialIn>, ?string}
     */
    private function virtualDialIns(array $jscalendar): array
    {
        $locations = $jscalendar['virtualLocations'] ?? null;
        $dialIns   = [];
        $pin       = null;

        if (!\is_array($locations)) {
            return [[], null];
        }

        foreach ($locations as $location) {
            $uri = \is_array($location) ? ($location['uri'] ?? null) : null;

            if (!\is_string($uri) || 1 !== preg_match('/^tel:(\+?[\d\-.()]+)/i', $uri, $m)) {
                continue;
            }

            $name      = $location['name'] ?? null;
            $place     = $location['description'] ?? null;
            $dialIns[] = new MeetingDialIn(
                \is_string($name) && '' !== $name ? $name : $m[1],
                $uri,
                \is_string($place) && '' !== $place ? $place : null,
            );

            $locationPin = $location[self::PIN] ?? null;
            $pin       ??= \is_string($locationPin) && '' !== $locationPin ? $locationPin : null;
        }

        return [$dialIns, $pin];
    }

    private function firstJoinUrl(string $text): ?string
    {
        foreach ($this->urlsIn($text) as $url) {
            if (null !== MeetingProvider::ofJoinUrl($url)) {
                return $url;
            }
        }

        return null;
    }

    // ── Reading links out of plain text ────────────────────────────────────

    /**
     * Every http(s) URL in a line, bare or in Outlook's `label<url>` form.
     *
     * @return list<string>
     */
    private function urlsIn(string $text): array
    {
        preg_match_all('~https?://[^\s<>"]+~i', $text, $m);

        // A bare URL at the end of a sentence carries the sentence's full stop.
        return array_map(static fn (string $url): string => rtrim($url, '.,;)'), $m[0]);
    }

    /**
     * Outlook's plain-text links — "Need help?<https://aka.ms/…>" — keyed by
     * label. Several on one line are separated by "|".
     *
     * @return array<string,string>
     */
    private function labelledLinksIn(string $line): array
    {
        preg_match_all('/([^<>|]*?)<((?:https?|tel):[^>\s]+)>/i', $line, $m, PREG_SET_ORDER);

        $links = [];

        foreach ($m as [, $label, $url]) {
            // "Für Organisatoren: Besprechungsoptionen<…>" — the link is the
            // part after the lead-in.
            $label = trim((string) preg_replace('/^.*:\s+/u', '', $label), " \t|:");

            if ('' !== $label) {
                $links[$label] = $url;
            }
        }

        return $links;
    }

    /**
     * One line of a block, with the punctuation the patterns read made ASCII.
     *
     * The patterns key on the colon after a label, and not every language
     * writes the same one: Chinese and Japanese often use the full-width "：",
     * and French puts a (non-breaking) space before it — "ID de réunion : …".
     * The digits and the "+" of a phone number are the same everywhere, so
     * this is the only place the organiser's language reaches the parsing.
     */
    private function normalised(string $line): string
    {
        $line = trim(str_replace(
            ["\u{FF1A}", "\u{00A0}", "\u{202F}", "\u{3000}", "\u{FF03}", "\u{FF0B}"],
            [':', ' ', ' ', ' ', '#', '+'],
            $line,
        ));

        // Zoom's numbers come as a bulleted list: "• +49 69 3807 9883 Germany".
        return (string) preg_replace('/^[•·]\s*/u', '', $line);
    }

    /**
     * "Find your local number: https://…" — a link after its label on one
     * line. A URL alone on its line has no label and is not offered: Zoom's
     * "Join instructions" link is one, and a link reading only as its own
     * address says nothing a person can choose by.
     *
     * @return array<string,string>
     */
    private function bareLinksIn(string $line): array
    {
        if (1 !== preg_match('~^(.*?)\s*:?\s*(https?://[^\s<>"]+)~iu', $line, $m)) {
            return [];
        }

        $label = trim($m[1], " \t:");

        return '' === $label ? [] : [$label => rtrim($m[2], '.,;)')];
    }

    /** A line with no link, no "label:" and no digits — a place name under a phone number. */
    private function isPlainText(string $line): bool
    {
        return 1 !== preg_match('/[<>:\d]|https?:/i', $line);
    }
}
