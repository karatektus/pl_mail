<?php

declare(strict_types=1);

namespace App\Tests\Service\Calendar;

use App\Domain\Enum\Calendar\MeetingProvider;
use App\Service\Calendar\OnlineMeetingReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Teams block comes out of the description and into a meeting card, in
 * both of the formats Outlook writes and in whatever language it wrote them.
 *
 * The fixtures are real descriptions with the identifiers changed: the shape
 * is the thing under test, and a hand-written "typical" block would be the
 * shape somebody remembered rather than the one that arrives.
 */
final class OnlineMeetingReaderTest extends TestCase
{
    private const string GERMAN_NEW_FORMAT = <<<'TXT'
        Hallo zusammen,

        ich freue mich darauf! 😊

        Viele Grüße,
        Tabea


        ________________________________________________________________________________
        Microsoft Teams-Besprechung
        Teilnehmen: https://teams.microsoft.com/meet/3364109574418315?p=KW3liosgH5SmNX0zGn
        Besprechungs-ID: 336 410 957 441 831 5
        Passcode: Ms6KC7eo

        ________________________________
        Benötigen Sie Hilfe?<https://aka.ms/JoinTeamsMeeting?omkt=de-DE> | Systemreferenz<https://teams.microsoft.com/l/meetup-join/19%3ameeting_M2U2OGNm%40thread.v2/0?context=%7b%22Tid%22%3a%22f30a%22%7d>
        Per Telefon einwählen
        +49 69 365057567,,268738779#<tel:+4969365057567,,268738779#> Deutschland, Frankfurt
        Suchen einer lokalen Rufnummer<https://dialin.teams.microsoft.com/13988d10?id=268738779>
        Telefonkonferenz-ID: 268 738 779#
        Mit einem Gerät für Videokonferenzen teilnehmen
        Mandantenschlüssel: example@m.webex.com
        Video-ID: 122 507 157 5
        Weitere Informationen<https://www.webex.com/msteams?confid=1225071575&tenantkey=example&domain=m.webex.com>
        Für Organisatoren: Besprechungsoptionen<https://teams.microsoft.com/meetingOptions/?organizerId=b8eb&tenantId=f30a>
        ________________________________________________________________________________
        TXT;

    private const string ENGLISH_OLD_FORMAT = <<<'TXT'
        Quarterly review.
        ________________________________________________________________________________
        Microsoft Teams meeting
        Join on your computer, mobile app or room device
        Click here to join the meeting<https://teams.microsoft.com/l/meetup-join/19%3ameeting_abc%40thread.v2/0?context=%7b%7d>
        Meeting ID: 123 456 789 012
        Passcode: aB3cD4
        Download Teams<https://www.microsoft.com/microsoft-teams/download-app> | Join on the web<https://www.microsoft.com/microsoft-teams/join-a-meeting>
        Or call in (audio only)
        +1 323-849-4874,,123456789#<tel:+13238494874,,123456789#>   United States, Los Angeles
        Phone Conference ID: 123 456 789#
        Find a local number<https://dialin.teams.microsoft.com/abc?id=123456789> | Reset PIN<https://dialin.teams.microsoft.com/usp/pstnconferencing>
        Learn More<https://aka.ms/JoinTeamsMeeting> | Meeting options<https://teams.microsoft.com/meetingOptions/?organizerId=x>
        ________________________________________________________________________________
        TXT;

    private const string GOOGLE_GERMAN = <<<'TXT'
        Kurzer Abgleich vor dem Release.

        -::~:~::~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~::~:~::-
        An Google Meet teilnehmen: https://meet.google.com/abc-defg-hij
        Oder telefonisch teilnehmen: (DE) +49 30 300195061 PIN: 123 456 789#
        Weitere Telefonnummern: https://tel.meet/abc-defg-hij?pin=123456789

        Weitere Informationen zu Meet: https://support.google.com/a/users/answer/9282720

        Bitte bearbeiten Sie diesen Abschnitt nicht.
        -::~:~::~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~::~:~::-
        TXT;

    public function testTheGoogleMeetBlockBecomesAMeetingInAnyLanguage(): void
    {
        $read    = new OnlineMeetingReader()->read(self::GOOGLE_GERMAN);
        $meeting = $read->meeting;

        self::assertSame('Kurzer Abgleich vor dem Release.', $read->body);
        self::assertNotNull($meeting);
        self::assertSame(MeetingProvider::MEET, $meeting->provider);
        self::assertSame('https://meet.google.com/abc-defg-hij', $meeting->joinUrl);
        self::assertSame('123 456 789#', $meeting->conferenceId);

        self::assertCount(1, $meeting->dialIns);
        self::assertSame('+49 30 300195061', $meeting->dialIns[0]->number);
        self::assertSame('tel:+4930300195061,,123456789%23', $meeting->dialIns[0]->telUri);
        self::assertSame('DE', $meeting->dialIns[0]->place);

        self::assertSame(
            ['Weitere Telefonnummern', 'Weitere Informationen zu Meet'],
            array_map(static fn ($link) => $link->label, $meeting->links),
        );
    }

    /** What GoogleEventMapper writes for a synced event's conferenceData. */
    public function testPhoneVirtualLocationsBecomeDialIns(): void
    {
        $read = new OnlineMeetingReader()->read('', [
            'virtualLocations' => [
                '1' => ['@type' => 'VirtualLocation', 'uri' => 'https://meet.google.com/abc-defg-hij'],
                '2' => [
                    '@type'                   => 'VirtualLocation',
                    'uri'                     => 'tel:+1-650-449-9343,,123456789%23',
                    'name'                    => '+1 650-449-9343',
                    'description'             => 'US',
                    OnlineMeetingReader::PIN => '123456789#',
                ],
            ],
        ]);

        $meeting = $read->meeting;

        self::assertNotNull($meeting);
        self::assertSame(MeetingProvider::MEET, $meeting->provider);
        self::assertSame('+1 650-449-9343', $meeting->dialIns[0]->number);
        self::assertSame('tel:+1-650-449-9343,,123456789%23', $meeting->dialIns[0]->telUri);
        self::assertSame('US', $meeting->dialIns[0]->place);
        self::assertSame('123456789#', $meeting->conferenceId);
    }

    /**
     * The same Teams block in languages whose punctuation differs: French puts
     * a non-breaking space before the colon, Japanese and Chinese write the
     * full-width "：". Labels are the organiser's words and are never matched.
     *
     * @return iterable<string,array{string}>
     */
    public static function teamsInOtherLanguages(): iterable
    {
        $block = static fn (string $heading, string $join, string $id, string $pass, string $conf): string => implode("\n", [
            'Bonjour',
            str_repeat('_', 80),
            $heading,
            $join.'https://teams.microsoft.com/meet/3364109574418315?p=KW3lios',
            $id.'336 410 957 441 831 5',
            $pass.'Ms6KC7eo',
            '+33 1 70 37 21 65,,268738779#<tel:+33170372165,,268738779#> Paris',
            $conf.'268 738 779#',
            str_repeat('_', 80),
        ]);

        yield 'French' => [$block('Réunion Microsoft Teams', "Rejoindre\u{00A0}: ", "ID de réunion\u{00A0}: ", "Code secret\u{00A0}: ", "ID de conférence téléphonique\u{00A0}: ")];
        yield 'Japanese' => [$block('Microsoft Teams 会議', '参加：', '会議 ID：', 'パスコード：', '電話会議 ID：')];
        yield 'Chinese' => [$block('Microsoft Teams 会议', '加入：', '会议 ID：', '密码：', '电话会议 ID：')];
    }

    #[DataProvider('teamsInOtherLanguages')]
    public function testTheTeamsBlockIsReadWhateverTheLanguage(string $description): void
    {
        $read    = new OnlineMeetingReader()->read($description);
        $meeting = $read->meeting;

        self::assertSame('Bonjour', $read->body);
        self::assertNotNull($meeting);
        self::assertSame('https://teams.microsoft.com/meet/3364109574418315?p=KW3lios', $meeting->joinUrl);
        self::assertSame('336 410 957 441 831 5', $meeting->meetingId);
        self::assertSame('Ms6KC7eo', $meeting->passcode);
        self::assertSame('268 738 779#', $meeting->conferenceId);
        self::assertSame('Paris', $meeting->dialIns[0]->place);
    }

    public function testTheGoogleBlockIsReadInJapanese(): void
    {
        $rule = '-::~:~::~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~:~::~:~::-';
        $read = new OnlineMeetingReader()->read(implode("\n", [
            '定例です。',
            $rule,
            'Google Meet に参加する：https://meet.google.com/abc-defg-hij',
            '電話で参加：(JP) +81 3-4545-1234 PIN：123456789#',
            'その他の電話番号：https://tel.meet/abc-defg-hij?pin=123456789',
            $rule,
        ]));

        self::assertSame('定例です。', $read->body);
        self::assertSame('https://meet.google.com/abc-defg-hij', $read->meeting?->joinUrl);
        self::assertSame('123456789#', $read->meeting->conferenceId);
        self::assertSame('tel:+81345451234,,123456789%23', $read->meeting->dialIns[0]->telUri);
        self::assertSame('JP', $read->meeting->dialIns[0]->place);
        self::assertSame('その他の電話番号', $read->meeting->links[0]->label);
    }

    private const string ZOOM = <<<'TXT'
        Tabea Example is inviting you to a scheduled Zoom meeting.

        Topic: Kennenlernen
        Time: Dec 11, 2026 10:00 AM Amsterdam, Berlin, Rome

        Join Zoom Meeting
        https://us02web.zoom.us/j/88123456789?pwd=Q2xvdWRQd2Q

        Meeting ID: 881 2345 6789
        Passcode: 123456

        ---

        One tap mobile
        +496938079883,,88123456789#,,,,*123456# Germany
        +496950502596,,88123456789#,,,,*123456# Germany

        ---

        Dial by your location
        • +49 69 3807 9883 Germany
        • +49 695 050 2596 Germany
        • +49 69 7104 9922 Germany
        • +1 646 558 8656 US (New York)
        • +1 301 715 8592 US (Washington DC)

        Meeting ID: 881 2345 6789
        Passcode: 123456

        Find your local number: https://us02web.zoom.us/u/kdXyZ12

        ---

        Join by SIP
        • 88123456789@zoomcrc.com
        TXT;

    private const string WEBEX = <<<'TXT'
        Bitte Unterlagen vorher lesen.

        -- Do not delete or change any of the following text. --

        When it's time, join your Webex meeting here.

        Meeting number (access code): 2730 123 4567
        Meeting password: abc123

        Join meeting <https://company.webex.com/company/j.php?MTID=m0123456789abcdef>

        Join by phone
        +49-619-6781-9736 Germany Toll
        Access code: 2730 123 4567

        Join from a video system or application
        Dial 27301234567@company.webex.com

        Need help? Go to https://help.webex.com
        TXT;

    private const string GOTO = <<<'TXT'
        Weekly planning
        Please join my meeting from your computer, tablet or smartphone.
        https://meet.goto.com/123456789

        You can also dial in using your phone.
        Access Code: 123-456-789
        Germany: +49 721 9881 4161
        United States: +1 (571) 317-3112

        New to GoTo Meeting? Get the app now and be ready when your first meeting starts: https://meet.goto.com/install
        TXT;

    public function testTheZoomInvitationBecomesAMeeting(): void
    {
        $read    = new OnlineMeetingReader()->read(self::ZOOM);
        $meeting = $read->meeting;

        // The block starts at the first line naming Zoom; Topic and Time go
        // with it, which the event already says in its own fields.
        self::assertSame('', $read->body);
        self::assertNotNull($meeting);
        self::assertSame(MeetingProvider::ZOOM, $meeting->provider);
        self::assertSame('https://us02web.zoom.us/j/88123456789?pwd=Q2xvdWRQd2Q', $meeting->joinUrl);
        self::assertSame('881 2345 6789', $meeting->meetingId);
        self::assertSame('123456', $meeting->passcode);

        // One-tap first (it dials ID and passcode), the same numbers below
        // not repeated, the rest kept.
        self::assertSame('tel:+496938079883,,88123456789%23,,,,*123456%23', $meeting->dialIns[0]->telUri);
        self::assertSame('Germany', $meeting->dialIns[0]->place);
        self::assertSame(
            ['+496938079883', '+496950502596', '+49 69 7104 9922', '+1 646 558 8656', '+1 301 715 8592'],
            array_map(static fn ($d) => $d->number, $meeting->dialIns),
        );
        self::assertSame('US (New York)', $meeting->dialIns[3]->place);
        self::assertSame(['Find your local number'], array_map(static fn ($link) => $link->label, $meeting->links));
    }

    public function testAZoomBlockUnderAPersonsTextLeavesTheText(): void
    {
        $read = new OnlineMeetingReader()->read("Agenda: budget.\n\nJoin Zoom Meeting\nhttps://zoom.us/j/123456789\n\nMeeting ID: 123 456 789");

        self::assertSame('Agenda: budget.', $read->body);
        self::assertSame('123 456 789', $read->meeting?->meetingId);
    }

    public function testTheWebexInvitationBecomesAMeeting(): void
    {
        $read    = new OnlineMeetingReader()->read(self::WEBEX);
        $meeting = $read->meeting;

        self::assertSame('Bitte Unterlagen vorher lesen.', $read->body, 'the block starts at Webex\'s "do not delete" rule');
        self::assertNotNull($meeting);
        self::assertSame(MeetingProvider::WEBEX, $meeting->provider);
        self::assertSame('https://company.webex.com/company/j.php?MTID=m0123456789abcdef', $meeting->joinUrl);
        self::assertSame('2730 123 4567', $meeting->meetingId);
        self::assertSame('abc123', $meeting->passcode);
        self::assertSame('+49-619-6781-9736', $meeting->dialIns[0]->number);
        self::assertSame('Germany Toll', $meeting->dialIns[0]->place);
        self::assertSame('https://help.webex.com', $meeting->links[0]->url);
    }

    public function testTheGotoInvitationBecomesAMeeting(): void
    {
        $read    = new OnlineMeetingReader()->read(self::GOTO);
        $meeting = $read->meeting;

        self::assertSame("Weekly planning\nPlease join my meeting from your computer, tablet or smartphone.", $read->body);
        self::assertNotNull($meeting);
        self::assertSame(MeetingProvider::GOTO, $meeting->provider);
        self::assertSame('https://meet.goto.com/123456789', $meeting->joinUrl);
        self::assertSame('123-456-789', $meeting->meetingId);
        self::assertSame('+49 721 9881 4161', $meeting->dialIns[0]->number);
        self::assertSame('Germany', $meeting->dialIns[0]->place);
        self::assertSame('tel:+4972198814161', $meeting->dialIns[0]->telUri);
        self::assertSame('United States', $meeting->dialIns[1]->place);
    }

    /** @return iterable<string,array{string,MeetingProvider}> */
    public static function linkOnlyServices(): iterable
    {
        yield 'Jitsi' => ['https://meet.jit.si/PlanningRoom42', MeetingProvider::JITSI];
        yield 'self-hosted Jitsi' => ['https://jitsi.example.org/standup', MeetingProvider::JITSI];
        yield 'Nextcloud Talk' => ['https://cloud.example.com/call/a1b2c3d4', MeetingProvider::NEXTCLOUD];
        yield 'Nextcloud Talk with index.php' => ['https://cloud.example.com/index.php/call/a1b2c3d4', MeetingProvider::NEXTCLOUD];
    }

    #[DataProvider('linkOnlyServices')]
    public function testALinkOnlyServiceGetsItsJoinButton(string $url, MeetingProvider $provider): void
    {
        $read = new OnlineMeetingReader()->read("Talk at ten: {$url}");

        self::assertSame($provider, $read->meeting?->provider);
        self::assertSame($url, $read->meeting->joinUrl);
        self::assertSame("Talk at ten: {$url}", $read->body, 'a link alone is not a block to cut');
    }

    public function testTheNewerGermanBlockBecomesAMeetingAndLeavesTheGreeting(): void
    {
        $read    = new OnlineMeetingReader()->read(self::GERMAN_NEW_FORMAT);
        $meeting = $read->meeting;

        self::assertSame("Hallo zusammen,\n\nich freue mich darauf! 😊\n\nViele Grüße,\nTabea", $read->body);
        self::assertNotNull($meeting);
        self::assertSame(MeetingProvider::TEAMS, $meeting->provider);

        // The /meet/ link, not the "Systemreferenz" meetup-join one below it.
        self::assertSame('https://teams.microsoft.com/meet/3364109574418315?p=KW3liosgH5SmNX0zGn', $meeting->joinUrl);
        self::assertSame('336 410 957 441 831 5', $meeting->meetingId);
        self::assertSame('Ms6KC7eo', $meeting->passcode);
        self::assertSame('268 738 779#', $meeting->conferenceId);

        self::assertCount(1, $meeting->dialIns);
        self::assertSame('+49 69 365057567', $meeting->dialIns[0]->number);
        self::assertSame('tel:+4969365057567,,268738779%23', $meeting->dialIns[0]->telUri);
        self::assertSame('Deutschland, Frankfurt', $meeting->dialIns[0]->place);

        $labels = array_map(static fn ($link) => $link->label, $meeting->links);
        self::assertSame(
            ['Benötigen Sie Hilfe?', 'Suchen einer lokalen Rufnummer', 'Weitere Informationen', 'Besprechungsoptionen'],
            $labels,
        );

        // Nothing is lost: the full block is still there for the disclosure.
        self::assertStringContainsString('Mandantenschlüssel: example@m.webex.com', (string) $meeting->rawText);
    }

    public function testThePlaceOnTheLineBelowTheNumberIsRead(): void
    {
        $text = str_replace(
            '<tel:+4969365057567,,268738779#> Deutschland, Frankfurt',
            "<tel:+4969365057567,,268738779#>\nDeutschland, Frankfurt",
            self::GERMAN_NEW_FORMAT,
        );

        $meeting = new OnlineMeetingReader()->read($text)->meeting;

        self::assertNotNull($meeting);
        self::assertSame('Deutschland, Frankfurt', $meeting->dialIns[0]->place);
    }

    public function testTheOlderEnglishBlockIsReadToo(): void
    {
        $read    = new OnlineMeetingReader()->read(self::ENGLISH_OLD_FORMAT);
        $meeting = $read->meeting;

        self::assertSame('Quarterly review.', $read->body);
        self::assertNotNull($meeting);
        self::assertStringStartsWith('https://teams.microsoft.com/l/meetup-join/', $meeting->joinUrl);
        self::assertSame('123 456 789 012', $meeting->meetingId);
        self::assertSame('aB3cD4', $meeting->passcode);
        self::assertSame('123 456 789#', $meeting->conferenceId);
        self::assertSame('+1 323-849-4874', $meeting->dialIns[0]->number);
        self::assertSame('United States, Los Angeles', $meeting->dialIns[0]->place);
        self::assertContains('Meeting options', array_map(static fn ($link) => $link->label, $meeting->links));
    }

    public function testAnUnderscoreRuleWithoutATeamsLinkIsLeftAlone(): void
    {
        $text = "Agenda\n____________________\nItem one\nItem two";

        $read = new OnlineMeetingReader()->read($text);

        self::assertSame($text, $read->body);
        self::assertNull($read->meeting);
    }

    public function testAVirtualLocationGivesAJoinButtonAndKeepsTheDescription(): void
    {
        $read = new OnlineMeetingReader()->read('Bring the numbers.', [
            'virtualLocations' => ['1' => ['@type' => 'VirtualLocation', 'uri' => 'https://us02web.zoom.us/j/8812345678']],
        ]);

        self::assertSame('Bring the numbers.', $read->body);
        self::assertSame(MeetingProvider::ZOOM, $read->meeting?->provider);
        self::assertSame('https://us02web.zoom.us/j/8812345678', $read->meeting->joinUrl);
    }

    public function testAMeetLinkInTheDescriptionIsFound(): void
    {
        $read = new OnlineMeetingReader()->read("Join with Google Meet: https://meet.google.com/abc-defg-hij.\nOr dial +1 555 0100");

        self::assertSame(MeetingProvider::MEET, $read->meeting?->provider);
        self::assertSame('https://meet.google.com/abc-defg-hij', $read->meeting->joinUrl);
    }

    public function testAnOrdinaryLinkIsNotAMeeting(): void
    {
        self::assertNull(new OnlineMeetingReader()->read('Slides: https://example.com/deck', [], 'Room 4')->meeting);
    }

    public function testAJavascriptVirtualLocationIsNotAJoinLink(): void
    {
        $read = new OnlineMeetingReader()->read('', [
            'virtualLocations' => ['1' => ['uri' => 'javascript:alert(1)']],
        ]);

        self::assertNull($read->meeting);
    }
}
