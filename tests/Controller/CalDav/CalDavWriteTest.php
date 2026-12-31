<?php

declare(strict_types=1);

namespace App\Tests\Controller\CalDav;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Calendar\SyncState;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\ApiToken;
use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Writing over CalDAV, and refusing to when refusing is the right answer.
 *
 * Two of these are about not losing data. A read-only calendar is a mirror of
 * somewhere that does not accept writes back, so a PUT that appeared to succeed
 * would show the user an edit that silently never leaves plMail. And If-Match
 * is what stands between two clients editing the same event: without the
 * precondition the second write wins and the first is gone with nothing raised.
 */
final class CalDavWriteTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;
    private string $secret;
    private string $readOnlySecret;
    private Calendar $calendar;

    protected function tearDown(): void
    {
        if (isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testPuttingANewEventCreatesItAndItReadsBack(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Kickoff'));

        self::assertSame(201, $client->getResponse()->getStatusCode());

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('Kickoff', (string) $client->getResponse()->getContent());
    }

    public function testPuttingOverAnExistingEventUpdatesItRatherThanDuplicating(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'First'));
        $this->put($client, $uid, $this->ics($uid, 'Second'));

        self::assertSame(204, $client->getResponse()->getStatusCode(), 'an update is 204, not 201');

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        $body = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('Second', $body);
        self::assertStringNotContainsString('First', $body);
    }

    /** The lost-update guard: a stale If-Match must not be allowed to win. */
    public function testAStaleIfMatchIsRefused(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'First'));

        $client->request('PUT', $this->href($uid), [], [], [
            'HTTP_AUTHORIZATION' => $this->basic(),
            'CONTENT_TYPE'       => 'text/calendar',
            'HTTP_IF_MATCH'      => '"1-999999"',
        ], $this->ics($uid, 'Overwrite'));

        self::assertSame(412, $client->getResponse()->getStatusCode());
    }

    /**
     * A client may name a new resource anything. The event used to be saved
     * and then looked up by the href's name, which found nothing, so the
     * client was told 409 about a write that had happened — and retried it.
     */
    public function testANewResourceNamedOtherThanItsUidIsStoredAndSaysWhere(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, 'client-chosen-name', $this->ics($uid, 'Kickoff'));

        self::assertSame(201, $client->getResponse()->getStatusCode());
        self::assertSame($this->href($uid), $client->getResponse()->headers->get('Location'));

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        self::assertSame(200, $client->getResponse()->getStatusCode());

        // And If-None-Match: * — "only if it is not there yet" — is honoured.
        $client->request('PUT', $this->href($uid), [], [], [
            'HTTP_AUTHORIZATION' => $this->basic(),
            'CONTENT_TYPE'       => 'text/calendar',
            'HTTP_IF_NONE_MATCH' => '*',
        ], $this->ics($uid, 'Overwrite'));

        self::assertSame(412, $client->getResponse()->getStatusCode());
    }

    public function testDeletingRemovesTheResource(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Doomed'));

        $client->request('DELETE', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        self::assertSame(204, $client->getResponse()->getStatusCode());

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    /**
     * A mirror that cannot accept writes must say so, or the user makes an edit
     * that never reaches the calendar they think they are editing.
     */
    public function testAReadOnlyCalendarRefusesAPut(): void
    {
        $client = $this->boot();

        $this->calendar->isReadOnly = true;
        $this->em->flush();

        $uid = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Nope'));

        self::assertSame(403, $client->getResponse()->getStatusCode());
    }

    /** #912: with local calendars off, nothing new goes on one, and what is there can still be changed. */
    public function testALocalCalendarThatIsOffRefusesNewEventsOnly(): void
    {
        $client = $this->boot();
        $kept   = 'put-' . uniqid('', true) . '@plmail.test';
        $new    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $kept, $this->ics($kept, 'Kickoff'));
        self::assertSame(201, $client->getResponse()->getStatusCode());

        $owner = $this->em->find(User::class, $this->calendar->usr?->id);
        self::assertInstanceOf(User::class, $owner);
        $owner->syncedCalendarsOnly = true;
        $this->em->flush();

        $this->put($client, $new, $this->ics($new, 'Nope'));
        self::assertSame(403, $client->getResponse()->getStatusCode());

        $this->put($client, $kept, $this->ics($kept, 'Renamed'));
        self::assertSame(204, $client->getResponse()->getStatusCode());
        self::assertSame('Renamed', $this->stored($kept)->title);
    }

    public function testAReadOnlyCalendarRefusesADelete(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Kickoff'));

        $this->calendar->isReadOnly = true;
        $this->em->flush();

        $client->request('DELETE', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        self::assertSame(403, $client->getResponse()->getStatusCode());
    }

    /**
     * App-password scopes are enforced in the JMAP processor, and the firewall
     * admits the same app passwords here. A token minted `read` must not be
     * able to change a calendar just by speaking CalDAV instead of JMAP.
     */
    public function testAReadOnlyAppPasswordCannotPut(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $client->request('PUT', $this->href($uid), [], [], [
            'HTTP_AUTHORIZATION' => $this->basic($this->readOnlySecret),
            'CONTENT_TYPE'       => 'text/calendar',
        ], $this->ics($uid, 'Sneaky'));

        self::assertSame(403, $client->getResponse()->getStatusCode());

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testAReadOnlyAppPasswordCannotDelete(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Keep me'));

        $client->request('DELETE', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic($this->readOnlySecret)]);

        self::assertSame(403, $client->getResponse()->getStatusCode());

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);

        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    /** Narrowed is not locked out: reading is what a `read` token is for. */
    public function testAReadOnlyAppPasswordCanStillReadAndIsToldItIsReadOnly(): void
    {
        $client = $this->boot();
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Visible'));

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic($this->readOnlySecret)]);

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('Visible', (string) $client->getResponse()->getContent());

        $collection = sprintf('/caldav/calendars/%d/%d/', $this->user->id, $this->calendar->id);

        $client->request('PROPFIND', $collection, [], [], ['HTTP_AUTHORIZATION' => $this->basic($this->readOnlySecret), 'HTTP_DEPTH' => '0']);
        $narrowed = (string) $client->getResponse()->getContent();

        $client->request('PROPFIND', $collection, [], [], ['HTTP_AUTHORIZATION' => $this->basic(), 'HTTP_DEPTH' => '0']);
        $full = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('<d:write/>', $full);
        self::assertStringNotContainsString('<d:write/>', $narrowed);
        self::assertStringContainsString('<d:read/>', $narrowed);
    }

    /** What makes "just type your server address" work in a client. */
    public function testTheWellKnownPathRedirectsToTheService(): void
    {
        $client = $this->boot();

        $client->request('PROPFIND', '/.well-known/caldav');

        self::assertSame(301, $client->getResponse()->getStatusCode());
        self::assertSame('/caldav/', $client->getResponse()->headers->get('Location'));
    }

    /**
     * A reminder dismissed in Apple Calendar is a PUT of the same event with
     * ACKNOWLEDGED added to its VALARM. plMail does not store the stamp, so the
     * row is unchanged — and it used to be pushed to the provider anyway. On a
     * Google birthday that push was refused and stopped the calendar syncing
     * on the day of the birthday (#622).
     */
    public function testAnEventPutBackUnchangedIsNotPushed(): void
    {
        $client = $this->boot(synced: true);
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Birthday', alarm: true));
        $this->settle($uid);

        $client->request('GET', $this->href($uid), [], [], ['HTTP_AUTHORIZATION' => $this->basic()]);
        $served = (string) $client->getResponse()->getContent();
        $etag   = (string) $client->getResponse()->headers->get('ETag');

        self::assertStringContainsString('BEGIN:VALARM', $served, 'the reminder has to be there to be acknowledged');

        $acknowledged = str_replace(
            "END:VALARM",
            "ACKNOWLEDGED:" . gmdate('Ymd\THis\Z') . "\r\nEND:VALARM",
            $served,
        );

        $client->request('PUT', $this->href($uid), [], [], [
            'HTTP_AUTHORIZATION' => $this->basic(),
            'CONTENT_TYPE'       => 'text/calendar',
            'HTTP_IF_MATCH'      => $etag,
        ], $acknowledged);

        self::assertSame(204, $client->getResponse()->getStatusCode());

        self::assertSame(SyncState::Clean, $this->stateOf($uid), 'nothing changed, so nothing is owed to the remote');
    }

    public function testAnEventPutBackEditedIsStillPushed(): void
    {
        $client = $this->boot(synced: true);
        $uid    = 'put-' . uniqid('', true) . '@plmail.test';

        $this->put($client, $uid, $this->ics($uid, 'Birthday', alarm: true));
        $this->settle($uid);

        $this->put($client, $uid, $this->ics($uid, 'Birthday party', alarm: true));

        self::assertSame(204, $client->getResponse()->getStatusCode());

        self::assertSame(SyncState::PendingUpdate, $this->stateOf($uid));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The event as if its create had reached the remote: Clean, with an id
     * there. Without this every later PUT would only extend a pending create.
     */
    private function settle(string $uid): void
    {
        $event = $this->stored($uid);

        $event->syncState = SyncState::Clean;
        $event->remoteId  = 'remote-' . $uid;
        $this->em->flush();
    }

    /** Read fresh: each request leaves the entity manager cleared. */
    private function stateOf(string $uid): SyncState
    {
        $this->em->clear();

        return $this->stored($uid)->syncState;
    }

    private function stored(string $uid): CalendarEvent
    {
        $event = $this->em->getRepository(CalendarEvent::class)->findOneBy(['calendar' => $this->calendar->id, 'uid' => $uid]);
        self::assertNotNull($event);

        return $event;
    }

    private function put(KernelBrowser $client, string $uid, string $ics): void
    {
        $client->request('PUT', $this->href($uid), [], [], [
            'HTTP_AUTHORIZATION' => $this->basic(),
            'CONTENT_TYPE'       => 'text/calendar',
        ], $ics);
    }

    private function ics(string $uid, string $summary, bool $alarm = false): string
    {
        $start = (new \DateTimeImmutable('+4 days 09:00'))->format('Ymd\THis\Z');
        $end   = (new \DateTimeImmutable('+4 days 10:00'))->format('Ymd\THis\Z');
        $stamp = (new \DateTimeImmutable())->format('Ymd\THis\Z');

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//plmail//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:{$stamp}\r\n"
            . "DTSTART:{$start}\r\nDTEND:{$end}\r\nSUMMARY:{$summary}\r\n"
            . (true === $alarm ? "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Reminder\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\n" : '')
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private function href(string $uid): string
    {
        return sprintf('/caldav/calendars/%d/%d/%s.ics', $this->user->id, $this->calendar->id, rawurlencode($uid));
    }

    private function basic(?string $secret = null): string
    {
        return 'Basic ' . base64_encode($this->user->email . ':' . ($secret ?? $this->secret));
    }

    private function boot(bool $synced = false): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = 'caldavwrite-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Write';
        $user->nameLast  = 'Tester';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $minted       = ApiToken::create($user, 'CalDAV write test', \App\Domain\Enum\User\ApiTokenScope::all());
        $this->secret = $minted['secret'];
        $this->em->persist($minted['token']);

        $readOnly             = ApiToken::create($user, 'CalDAV read-only test', [\App\Domain\Enum\User\ApiTokenScope::Read]);
        $this->readOnlySecret = $readOnly['secret'];
        $this->em->persist($readOnly['token']);

        $calendar           = new Calendar();
        $calendar->usr      = $user;
        $calendar->name     = 'Work';
        $calendar->role     = true === $synced ? CalendarRole::Remote : CalendarRole::Custom;
        // Any remote id makes the calendar one whose events are pushed; no
        // request goes anywhere in these tests.
        $calendar->remoteId = true === $synced ? 'remote-calendar' : null;
        $calendar->timeZone = 'UTC';
        $this->em->persist($calendar);
        $this->em->flush();

        $this->user     = $user;
        $this->calendar = $calendar;

        return $client;
    }
}
