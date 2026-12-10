<?php

declare(strict_types=1);

namespace App\Domain\Enum\Calendar;

/**
 * Which video service a join link opens.
 *
 * Only for the button's words ("Join Teams meeting"): a link plMail does not
 * recognise is still a join link, and is offered as OTHER rather than dropped.
 * Recognised by host, never by the text around the link — the text is in the
 * organiser's language, the host is not.
 */
enum MeetingProvider: string
{
    case TEAMS     = 'teams';
    case ZOOM      = 'zoom';
    case MEET      = 'meet';
    case WEBEX     = 'webex';
    case GOTO      = 'goto';
    case JITSI     = 'jitsi';
    case NEXTCLOUD = 'nextcloud';
    case OTHER     = 'other';

    /**
     * The provider of a join link, or null when the URL is not one.
     *
     * A Teams address is only a JOIN link on its meeting paths: the same host
     * serves the "Meeting options" page, and a button that opens the
     * organiser's settings instead of the call is worse than none.
     */
    public static function ofJoinUrl(string $url): ?self
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (true) {
            '' === $host                                                      => null,
            \in_array($host, ['teams.microsoft.com', 'teams.live.com'], true) => 1 === preg_match('~^/(meet/|l/meetup-join/)~', $path) ? self::TEAMS : null,
            'zoom.us' === $host || str_ends_with($host, '.zoom.us')           => 1 === preg_match('~^/(j|my|w|wc/join)/~', $path) ? self::ZOOM : null,
            'meet.google.com' === $host                                       => '' !== trim($path, '/') ? self::MEET : null,
            str_ends_with($host, '.webex.com')                                => 1 === preg_match('~(^/(meet|join|webappng)/|/j\.php$|^/[^/]+/(j\.php|meet/))~', $path) ? self::WEBEX : null,
            \in_array($host, ['meet.goto.com', 'global.gotomeeting.com', 'app.gotomeeting.com', 'www.gotomeet.me', 'gotomeet.me'], true)
                                                                              => '' !== trim($path, '/') ? self::GOTO : null,
            \in_array($host, ['meet.jit.si', '8x8.vc'], true) || str_starts_with($host, 'jitsi.')
                                                                              => '' !== trim($path, '/') ? self::JITSI : null,
            // Nextcloud Talk runs on the user's own server, so it is known by
            // its path rather than its host: /call/<token>, the token being
            // Talk's lowercase room id. A non-Nextcloud page at that path is
            // possible and costs a mislabelled join button on a link that was
            // in the event anyway.
            1 === preg_match('~^(/index\.php)?/call/[a-z0-9]{4,32}/?$~', $path)   => self::NEXTCLOUD,
            default                                                           => null,
        };
    }

    /**
     * The word that marks the service's invitation text, the same in every
     * language: OnlineMeetingReader finds where a Zoom, Webex or GoTo block
     * begins by it. Null where the block is found another way (Teams, Meet) or
     * there is no block to find.
     */
    public function brand(): ?string
    {
        return match ($this) {
            self::ZOOM  => 'zoom',
            self::WEBEX => 'webex',
            self::GOTO  => 'goto',
            default     => null,
        };
    }
}
