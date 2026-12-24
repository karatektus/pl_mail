<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Integration\Provider;
use App\Domain\Exception\CalendarSyncPermanentException;
use App\Domain\Exception\LocalContactsOffException;
use App\Entity\AddressBook\AddressBook;
use App\Entity\Calendar\BookingPage;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Contacts\Contact;
use App\Entity\Integration\Integration;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Calendar\CalendarEventWriter;
use App\Service\Calendar\ExtractedEventCalendarResolver;
use App\Service\Calendar\Ics\IcsImporter;
use App\Service\Contacts\ContactManager;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Local calendars and plMail's own address book switched off (#912): what the
 * switch needs before it goes on, and that nothing is saved locally after.
 *
 * The refusals matter more than the pickers. A picker that leaves a calendar out
 * is a statement to a browser, and importing, mail and the apps do not go
 * through one.
 */
final class SyncedOnlyTest extends WebTestCase
{
    private const string CALENDARS = '/settings/calendars/synced-only';
    private const string CONTACTS  = '/settings/contacts/synced-only';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = 'synced-only-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Synced';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        $this->user = $user;
        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    // ── The calendar switch ───────────────────────────────────────────────

    public function testItCannotGoOnWithNoSyncedCalendarToGoTo(): void
    {
        $this->calendar('Personal', isDefault: true);
        $readOnly             = $this->calendar('Holidays', synced: true);
        $readOnly->isReadOnly = true;
        $this->em->flush();

        $section = $this->section('/settings/calendars');

        self::assertCount(1, $section->filter('[data-synced-only-blocked]'));
        self::assertCount(0, $section->filter('button[type="submit"]'));

        $this->press(self::CALENDARS, $section, ['on' => '1', 'calendarId' => (string) $readOnly->id]);

        self::assertFalse($this->user->syncedCalendarsOnly);
    }

    public function testALocalDefaultIsReplacedOnlyByTheCalendarThePersonChose(): void
    {
        $local             = $this->calendar('Personal', isDefault: true);
        $synced            = $this->calendar('Work', synced: true);
        $synced->isVisible = false;
        $this->em->flush();
        $this->event($local, 'Kept');

        $section = $this->section('/settings/calendars');

        self::assertSame('', $section->filter('select[name="calendarId"] option')->first()->attr('value'), 'nothing is picked beforehand');
        self::assertCount(1, $section->filter('[data-synced-only-kept]'), 'and the local events are mentioned');

        $this->press(self::CALENDARS, $section, ['on' => '1', 'calendarId' => '']);
        self::assertFalse($this->user->syncedCalendarsOnly, 'without an answer it stays off');
        self::assertTrue($this->reloaded($local)->isDefault);

        $this->press(self::CALENDARS, $section, ['on' => '1', 'calendarId' => (string) $local->id]);
        self::assertFalse($this->user->syncedCalendarsOnly, 'a local calendar is no answer');

        $this->press(self::CALENDARS, $section, ['on' => '1', 'calendarId' => (string) $synced->id]);
        self::assertTrue($this->user->syncedCalendarsOnly);
        self::assertTrue($this->reloaded($synced)->isDefault);
        self::assertTrue($this->reloaded($synced)->isVisible);
        self::assertFalse($this->reloaded($local)->isDefault);

        $this->press(self::CALENDARS, $section, ['on' => '0']);
        self::assertFalse($this->user->syncedCalendarsOnly);
    }

    public function testABookingPageOnALocalCalendarStandsInTheWay(): void
    {
        $local = $this->calendar('Personal');
        $this->calendar('Work', synced: true, isDefault: true);

        $page              = new BookingPage();
        $page->usr         = $this->user;
        $page->calendar    = $local;
        $page->name        = 'Intro call';
        $page->tokenDigest = hash('sha256', random_bytes(8));
        $this->em->persist($page);
        $this->em->flush();

        $section = $this->section('/settings/calendars');

        self::assertStringContainsString('Intro call', $section->filter('[data-synced-only-blocked]')->text());

        $this->press(self::CALENDARS, $section, ['on' => '1']);
        self::assertFalse($this->user->syncedCalendarsOnly);
    }

    public function testWhileOnTheListOffersNoLocalCalendarToAddOrToStar(): void
    {
        $this->calendar('Personal');
        $this->calendar('Work', synced: true, isDefault: true);
        $this->em->flush();

        $new = '[data-ui--modal-src-value="/settings/calendars/new"]';

        self::assertGreaterThan(0, $this->client->request('GET', '/settings/calendars')->filter($new)->count());

        $this->reload();
        $this->user->syncedCalendarsOnly = true;
        $this->em->flush();

        self::assertCount(0, $this->client->request('GET', '/settings/calendars')->filter($new));
        self::assertStringNotContainsString('/default"', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/settings/calendars/new');
        self::assertResponseStatusCodeSame(403);
    }

    // ── What it stops ─────────────────────────────────────────────────────

    public function testASaveNamingALocalCalendarWritesNothing(): void
    {
        $local = $this->calendar('Personal', isDefault: true);
        $this->user->syncedCalendarsOnly = true;
        $this->em->flush();

        $crawler = $this->client->request('GET', '/calendar/event/new');

        self::assertCount(1, $crawler->filter('[data-no-synced-calendar]'), 'the editor says what to connect');

        $day = (new DateTimeImmutable('tomorrow', new DateTimeZone('UTC')))->format('Y-m-d');

        $this->client->request('POST', '/calendar/event/save', [
            '_token'    => (string) $crawler->filter('form[action$="/calendar/event/save"] input[name="_token"]')->first()->attr('value'),
            'eventId'   => 0,
            'timeZone'  => 'UTC',
            'title'     => 'Nowhere',
            'startsAt'  => $day . 'T15:00',
            'endsAt'    => $day . 'T16:00',
            'calendars' => [(string) $local->id],
            'repeat'    => 'none',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('no synced calendar accepts events', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->em->getRepository(CalendarEvent::class)->findOneBy(['title' => 'Nowhere']));
    }

    public function testAnEventAlreadyOnALocalCalendarCanStillBeOpenedWithItTicked(): void
    {
        $local = $this->calendar('Personal');
        $this->calendar('Work', synced: true, isDefault: true);
        $event = $this->event($local, 'Kept');
        $this->user->syncedCalendarsOnly = true;
        $this->em->flush();

        $crawler = $this->client->request('GET', '/calendar/event/' . $event->id . '/edit');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="calendars[]"][value="' . $local->id . '"][checked]'));
    }

    public function testAnImportIsRefusedAndMailFilesNothing(): void
    {
        $local = $this->calendar('Personal', isDefault: true);
        $this->user->syncedCalendarsOnly = true;
        $this->em->flush();

        $account      = new Account();
        $account->usr = $this->user;

        self::assertNull(static::getContainer()->get(ExtractedEventCalendarResolver::class)->resolve($account));

        $this->expectException(CalendarSyncPermanentException::class);
        static::getContainer()->get(IcsImporter::class)->import($local, $this->user, implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//t//t//EN', 'BEGIN:VEVENT', 'UID:closed@example.test',
            'DTSTAMP:20261201T090000Z', 'DTSTART:20261224T090000Z', 'DTEND:20261224T100000Z', 'SUMMARY:Closed',
            'END:VEVENT', 'END:VCALENDAR', '',
        ]));
    }

    // ── Contacts ──────────────────────────────────────────────────────────

    public function testTheContactsSwitchNeedsABookThatTakesContacts(): void
    {
        $this->em->flush();
        $section = $this->section('/settings/contacts');

        self::assertCount(1, $section->filter('[data-synced-only-blocked]'));
        $this->press(self::CONTACTS, $section, ['on' => '1']);
        self::assertFalse($this->user->syncedContactsOnly);

        $this->book('Team');

        $section = $this->section('/settings/contacts');
        $this->press(self::CONTACTS, $section, ['on' => '1']);
        self::assertTrue($this->user->syncedContactsOnly);

        $this->press(self::CONTACTS, $section, ['on' => '0']);
        self::assertFalse($this->user->syncedContactsOnly);
    }

    public function testAContactWithoutABookIsRefused(): void
    {
        $this->user->syncedContactsOnly = true;
        $manager                        = static::getContainer()->get(ContactManager::class);

        self::assertNotNull($manager->create($this->user, ['displayName' => 'Synced'], $this->book('Team'))->addressBook);

        $this->expectException(LocalContactsOffException::class);
        $manager->create($this->user, ['displayName' => 'Local']);
    }

    public function testASenderIsSavedInTheSyncedBookOrNotAtAll(): void
    {
        $this->user->syncedContactsOnly = true;
        $this->em->flush();

        $url     = '/contacts/from-mail?address=ada@example.test&name=Ada';
        $crawler = $this->client->request('GET', $url);

        self::assertCount(1, $crawler->filter('[data-no-synced-book]'), 'with no book it says what to connect');
        self::assertCount(0, $crawler->filter('[data-from-mail-new]'));

        $this->reload();
        $book    = $this->book('Team');
        $crawler = $this->client->request('GET', $url);
        $token   = (string) $crawler->filter('[data-from-mail-new] input[name="_token"]')->attr('value');
        $post    = ['_token' => $token, 'address' => 'ada@example.test', 'name' => 'Ada'];

        self::assertSame((string) $book->id, $crawler->filter('select[name="addressBook"] option')->first()->attr('value'));

        $this->client->request('POST', '/contacts/from-mail', $post);
        self::assertSame(0, $this->contacts(), 'no book named, nothing saved');

        $this->client->request('POST', '/contacts/from-mail', [...$post, 'addressBook' => (string) $book->id]);
        self::assertSame(1, $this->contacts());
        self::assertSame($book->id, $this->em->getRepository(Contact::class)->findOneBy(['usr' => $this->user])?->addressBook?->id);
    }

    public function testTheContactFormsOfferNoLocalBook(): void
    {
        $this->user->syncedContactsOnly = true;
        $this->em->flush();

        foreach (['/contacts/new', '/contacts/import'] as $url) {
            self::assertCount(1, $this->client->request('GET', $url)->filter('[data-no-synced-book]'), $url);
            self::assertResponseIsSuccessful();
        }

        $this->reload();
        $book    = $this->book('Team');
        $crawler = $this->client->request('GET', '/contacts/new');

        self::assertCount(0, $crawler->filter('[data-no-synced-book]'));
        self::assertCount(0, $crawler->filter('input[name="addressBook"][value=""]'));
        self::assertCount(1, $crawler->filter('input[name="addressBook"][value="' . $book->id . '"][checked]'));
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function section(string $url): Crawler
    {
        $crawler = $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-synced-only]'));
        $this->reload();

        return $crawler->filter('[data-synced-only]');
    }

    /**
     * What the database holds now. The entity manager is cleared between two
     * requests, so everything read before one is detached and out of date.
     */
    private function reload(): void
    {
        $this->em->clear();

        $user = $this->em->find(User::class, $this->user->id);
        self::assertInstanceOf(User::class, $user);
        $this->user = $user;
    }

    private function reloaded(Calendar $calendar): Calendar
    {
        $found = $this->em->find(Calendar::class, $calendar->id);
        self::assertInstanceOf(Calendar::class, $found);

        return $found;
    }

    /** @param array<string, string> $fields */
    private function press(string $url, Crawler $section, array $fields): void
    {
        $this->client->request('POST', $url, [
            '_token' => (string) $section->filter('input[name="_token"]')->attr('value'),
            ...$fields,
        ]);

        self::assertResponseIsSuccessful();
        $this->reload();
    }

    private function contacts(): int
    {
        return $this->em->getRepository(Contact::class)->count(['usr' => $this->user]);
    }

    private function calendar(string $name, bool $synced = false, bool $isDefault = false): Calendar
    {
        $calendar            = new Calendar();
        $calendar->usr       = $this->user;
        $calendar->name      = $name;
        $calendar->role      = $synced ? CalendarRole::Remote : CalendarRole::Custom;
        $calendar->remoteId  = $synced ? 'https://dav.example.test/' . $name . '/' : null;
        $calendar->timeZone  = 'UTC';
        $calendar->isDefault = $isDefault;
        $this->em->persist($calendar);

        return $calendar;
    }

    private function event(Calendar $calendar, string $title): CalendarEvent
    {
        $event = new CalendarEvent();
        $start = new DateTimeImmutable('tomorrow 09:00', new DateTimeZone('UTC'));

        static::getContainer()->get(CalendarEventWriter::class)->write(
            event:    $event,
            calendar: $calendar,
            user:     $this->user,
            title:    $title,
            startsAt: $start,
            endsAt:   $start->modify('+1 hour'),
            timeZone: 'UTC',
        );
        $this->em->flush();

        return $event;
    }

    private function book(string $name): AddressBook
    {
        $integration          = new Integration($this->user, Provider::CardDav, $name);
        $integration->baseUrl = 'https://dav.example.test';
        $this->em->persist($integration);

        $book = new AddressBook($this->user, $integration, 'https://dav.example.test/' . $name . '/', $name);
        $this->em->persist($book);
        $this->em->flush();

        return $book;
    }
}
