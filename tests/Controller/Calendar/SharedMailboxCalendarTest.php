<?php

declare(strict_types=1);

namespace App\Tests\Controller\Calendar;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Calendar\CalendarView;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\ApiToken;
use App\Entity\User\User;
use App\Repository\Calendar\CalendarEvent\CalendarEventRepository;
use App\Service\System\InstanceSwitches;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Calendars of shared mailboxes (#1020): a member reads the mailbox's
 * calendar with Read and changes its events with Organize, on the web and
 * over CalDAV; an event a member writes stays the mailbox owner's; hiding is
 * each member's own; team features off takes it all away.
 */
final class SharedMailboxCalendarTest extends WebTestCase
{
    private const string TITLE = 'Support on-call rota';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $owner;
    private Account $mailbox;
    private Calendar $shared;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->owner = $this->person('owner');

        $this->mailbox                 = new Account();
        $this->mailbox->usr            = $this->owner;
        $this->mailbox->name           = 'Support';
        $this->mailbox->email          = uniqid('support-', true) . '@example.test';
        $this->mailbox->username       = uniqid('support-', true);
        $this->mailbox->imapHost       = 'imap.example.test';
        $this->mailbox->imapPort       = 993;
        $this->mailbox->imapEncryption = 'ssl';
        $this->mailbox->authType       = 'password';
        $this->mailbox->mailEnabled    = true;
        $this->mailbox->managed        = true;
        $this->em->persist($this->mailbox);

        $this->shared           = new Calendar();
        $this->shared->usr      = $this->owner;
        $this->shared->account  = $this->mailbox;
        $this->shared->name     = 'Support rota';
        $this->shared->role     = CalendarRole::Account;
        $this->shared->timeZone = 'UTC';
        $this->em->persist($this->shared);
        $this->em->flush();

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);

        // The owner puts the event on the mailbox's calendar.
        $this->client->loginUser($this->owner);
        $this->create([(int) $this->shared->id]);
        self::assertResponseRedirects();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAReadMemberSeesTheEventLockedAndCannotChangeIt(): void
    {
        $member = $this->person('reader');
        $this->share($member, MailRight::Read);
        $event = $this->event();

        $this->client->loginUser($member);

        $week = $this->client->request('GET', '/calendar/week/' . $this->day()->format('Y-m-d'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::TITLE, $week->text());
        self::assertCount(1, $week->filter(sprintf('[data-event-id="%d"][data-read-only="true"]', $event->id)));

        $details = $this->client->request('GET', '/calendar/event/' . $event->id . '/details');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $details->filter('[data-event-shared-mailbox]'));
        self::assertCount(1, $details->filter('[data-event-read-only]'));

        $this->client->request('GET', '/calendar/event/' . $event->id . '/edit');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/calendar/event/' . $event->id . '/delete', ['_deleteToken' => 'x']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/calendar/event/move', ['_token' => 'x', 'eventId' => (string) $event->id]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403], 'a move is refused before anything else');

        // Nothing on the new-event form either: they may not add to it.
        $form = $this->client->request('GET', '/calendar/event/new');
        self::assertCount(0, $form->filter(sprintf('input[name="calendars[]"][value="%d"]', $this->shared->id)));
    }

    public function testAStrangerSeesNothing(): void
    {
        $event = $this->event();

        $this->client->loginUser($this->person('stranger'));

        $week = $this->client->request('GET', '/calendar/week/' . $this->day()->format('Y-m-d'));
        self::assertStringNotContainsString(self::TITLE, $week->text());

        $this->client->request('GET', '/calendar/event/' . $event->id . '/details');
        self::assertResponseStatusCodeSame(403);
    }

    /** Organize adds and changes events; what they write stays the owner's. */
    public function testAnOrganizeMemberWritesEventsThatStayTheOwners(): void
    {
        $member = $this->person('organizer');
        $this->share($member, MailRight::Organize);

        $this->client->loginUser($member);

        $details = $this->client->request('GET', '/calendar/event/' . $this->event()->id . '/details');
        self::assertCount(0, $details->filter('[data-event-read-only]'));
        self::assertCount(1, $details->filter('a[href*="/edit"]'));

        $form = $this->client->request('GET', '/calendar/event/new');
        self::assertCount(1, $form->filter(sprintf('input[name="calendars[]"][value="%d"]:not([checked])', $this->shared->id)));
        self::assertCount(1, $form->filter('[data-copy-shared-mailbox]'));

        $this->create([(int) $this->shared->id], 'Courier pickup');
        self::assertResponseRedirects();

        $written = $this->events()->findOneBy(['calendar' => $this->shared, 'title' => 'Courier pickup']);
        self::assertNotNull($written);
        self::assertSame($this->owner->id, $written->usr?->id, 'the mailbox owner\'s, like every event on it');

        // Edited in place, as the owner's still.
        $edit = $this->client->request('GET', '/calendar/event/' . $written->id . '/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $edit->filter('input[name="calendars[]"]'), 'only its own calendar is offered');

        // With one of their own calendars as well: refused, nothing written.
        $own = $form->filter('input[name="calendars[]"]')->reduce(
            fn ($node): bool => (int) $node->attr('value') !== $this->shared->id,
        )->first()->attr('value');
        $this->create([(int) $this->shared->id, (int) $own], 'Mixed meeting');
        self::assertFalse($this->client->getResponse()->isRedirect());
        self::assertNull($this->events()->findOneBy(['title' => 'Mixed meeting']));
    }

    /** A member's hide is theirs; the owner's calendar stays shown. */
    public function testHidingIsTheMembersOwn(): void
    {
        $member = $this->person('hider');
        $this->share($member, MailRight::Read);

        $this->client->loginUser($member);

        $settings = $this->client->request('GET', '/settings/calendars');
        self::assertCount(1, $settings->filter(sprintf('[data-shared-calendar="%d"]', $this->shared->id)));
        self::assertCount(1, $settings->filter('[data-shared-calendar-locked]'));

        $this->client->request('POST', sprintf('/settings/calendars/%d/toggle-shared', $this->shared->id), [
            '_token' => $this->csrf('calendar-shared-visibility' . $this->shared->id),
        ]);
        self::assertResponseIsSuccessful();

        $week = $this->client->request('GET', '/calendar/week/' . $this->day()->format('Y-m-d'));
        self::assertStringNotContainsString(self::TITLE, $week->text());

        $this->em->clear();
        self::assertTrue($this->em->find(Calendar::class, $this->shared->id)?->isVisible);

        $this->client->loginUser($this->em->find(User::class, $this->owner->id));
        $week = $this->client->request('GET', '/calendar/week/' . $this->day()->format('Y-m-d'));
        self::assertStringContainsString(self::TITLE, $week->text());
    }

    /** Happening soon takes a shared calendar only once the member lets it in (#1029). */
    public function testHappeningSoonIsOptInPerMember(): void
    {
        $member = $this->person('soon');
        $this->share($member, MailRight::Read);
        $this->client->loginUser($member);

        $soon = $this->client->request('GET', '/calendar/soon');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::TITLE, $soon->text(), 'off until chosen');

        $settings = $this->client->request('GET', '/settings/calendars');
        self::assertCount(1, $settings->filter('[data-shared-calendar-soon="off"]'));

        $this->client->request('POST', sprintf('/settings/calendars/%d/toggle-shared-soon', $this->shared->id), [
            '_token' => $this->csrf('calendar-shared-soon' . $this->shared->id),
        ]);
        self::assertResponseIsSuccessful();

        $soon = $this->client->request('GET', '/calendar/soon');
        self::assertStringContainsString(self::TITLE, $soon->text());
        self::assertCount(1, $soon->filter('[data-soon-shared="read"]'));

        // Hidden is hidden everywhere, whatever Happening soon says.
        $this->client->request('POST', sprintf('/settings/calendars/%d/toggle-shared', $this->shared->id), [
            '_token' => $this->csrf('calendar-shared-visibility' . $this->shared->id),
        ]);
        $soon = $this->client->request('GET', '/calendar/soon');
        self::assertStringNotContainsString(self::TITLE, $soon->text());

        $this->client->request('POST', sprintf('/settings/calendars/%d/toggle-shared', $this->shared->id), [
            '_token' => $this->csrf('calendar-shared-visibility' . $this->shared->id),
        ]);
        $soon = $this->client->request('GET', '/calendar/soon');
        self::assertStringContainsString(self::TITLE, $soon->text());

        // The member's choice alone: another member's list stays without it.
        // And team features off takes it away.
        $other = $this->person('other');
        $this->share($other, MailRight::Read);
        $this->client->loginUser($this->em->find(User::class, $other->id));
        self::assertStringNotContainsString(self::TITLE, $this->client->request('GET', '/calendar/soon')->text());

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->client->loginUser($this->em->find(User::class, $member->id));
        self::assertStringNotContainsString(self::TITLE, $this->client->request('GET', '/calendar/soon')->text());
    }

    public function testTeamFeaturesOffTakesThemAway(): void
    {
        $member = $this->person('paused');
        $this->share($member, MailRight::Organize);
        $event = $this->event();

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);

        $this->client->loginUser($member);

        $week = $this->client->request('GET', '/calendar/week/' . $this->day()->format('Y-m-d'));
        self::assertStringNotContainsString(self::TITLE, $week->text());

        $this->client->request('GET', '/calendar/event/' . $event->id . '/details');
        self::assertResponseStatusCodeSame(403);
    }

    /** In the member's own CalDAV home, read-only with Read, writable with Organize. */
    public function testCalDavFollowsTheRights(): void
    {
        $member = $this->person('phone');
        $row    = $this->share($member, MailRight::Read);

        $minted = ApiToken::create($this->em->find(User::class, $member->id) ?? $member, 'Shared calendar test', \App\Domain\Enum\User\ApiTokenScope::all());
        $this->em->persist($minted['token']);
        $this->em->flush();
        $auth = 'Basic ' . base64_encode($member->email . ':' . $minted['secret']);

        $collection = sprintf('/caldav/calendars/%d/%d/', $member->id, $this->shared->id);

        $this->client->request('PROPFIND', sprintf('/caldav/calendars/%d/', $member->id), [], [], [
            'HTTP_AUTHORIZATION' => $auth,
            'HTTP_DEPTH'         => '1',
        ]);
        self::assertSame(207, $this->client->getResponse()->getStatusCode());

        $response = $this->responseFor((string) $this->client->getResponse()->getContent(), $collection);
        self::assertStringContainsString('read', $response);
        self::assertStringNotContainsString('write', $response, 'Read is read-only over CalDAV');

        $uid = 'shared-' . uniqid('', true) . '@plmail.test';
        $this->put($auth, $collection, $uid, 'From the phone');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $row            = $this->em->find(AccountAccess::class, $row->id);
        self::assertNotNull($row);
        $row->mailRight = MailRight::Organize;
        $this->em->flush();

        $this->put($auth, $collection, $uid, 'From the phone');
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        $stored = $this->events()->findOneBy(['calendar' => $this->shared, 'uid' => $uid]);
        self::assertNotNull($stored);
        self::assertSame($this->owner->id, $stored->usr?->id);

        // Nobody else's home lists it.
        $this->client->request('PROPFIND', sprintf('/caldav/calendars/%d/%d/', $this->owner->id, $this->shared->id), [], [], [
            'HTTP_AUTHORIZATION' => $auth,
            'HTTP_DEPTH'         => '0',
        ]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @param list<int> $calendars */
    private function create(array $calendars, string $title = self::TITLE): void
    {
        $crawler = $this->client->request('GET', '/calendar/event/new');

        $this->client->request('POST', '/calendar/event/save', [
            '_token'    => (string) $crawler->filter('input[name="_token"]')->first()->attr('value'),
            'eventId'   => '0',
            'title'     => $title,
            'timeZone'  => 'UTC',
            'startsAt'  => $this->day()->format('Y-m-d\TH:i'),
            'endsAt'    => $this->day()->modify('+1 hour')->format('Y-m-d\TH:i'),
            'view'      => CalendarView::Week->value,
            'calendars' => array_map(strval(...), $calendars),
        ]);
    }

    private function event(): CalendarEvent
    {
        $event = $this->events()->findOneBy(['calendar' => $this->shared, 'title' => self::TITLE]);
        self::assertNotNull($event);

        return $event;
    }

    private function events(): CalendarEventRepository
    {
        return static::getContainer()->get(CalendarEventRepository::class);
    }

    private function day(): DateTimeImmutable
    {
        return new DateTimeImmutable('wednesday next week 10:00', new DateTimeZone('UTC'));
    }

    private function share(User $member, MailRight $mail, SendRight $send = SendRight::None): AccountAccess
    {
        // Re-read: each request through the browser clears the entity manager.
        $mailbox = $this->em->find(Account::class, $this->mailbox->id);
        $member  = $this->em->find(User::class, $member->id);
        self::assertNotNull($mailbox);
        self::assertNotNull($member);

        $row            = AccountAccess::forUser($mailbox, $member);
        $row->mailRight = $mail;
        $row->sendRight = $send;

        $this->em->persist($row);
        $this->em->flush();

        return $row;
    }

    private function person(string $tag): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Calendar';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function put(string $auth, string $collection, string $uid, string $summary): void
    {
        $start = $this->day()->modify('+1 day')->format('Ymd\THis\Z');
        $end   = $this->day()->modify('+1 day +1 hour')->format('Ymd\THis\Z');
        $stamp = (new DateTimeImmutable())->format('Ymd\THis\Z');

        $this->client->request('PUT', $collection . rawurlencode($uid) . '.ics', [], [], [
            'HTTP_AUTHORIZATION' => $auth,
            'CONTENT_TYPE'       => 'text/calendar',
        ], "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//plmail//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:{$stamp}\r\n"
            . "DTSTART:{$start}\r\nDTEND:{$end}\r\nSUMMARY:{$summary}\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n");
    }

    /** The one <d:response> of a multistatus whose href is this one. */
    private function responseFor(string $multistatus, string $href): string
    {
        foreach (preg_split('#<d:response>#', $multistatus) ?: [] as $part) {
            if (str_contains($part, '<d:href>' . $href . '</d:href>')) {
                return $part;
            }
        }

        self::fail('No response for ' . $href . ' in ' . $multistatus);
    }

    /** A token in the session the browser carries, as SharedMailboxTest does it. */
    private function csrf(string $id): string
    {
        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $stack->pop();
        }
    }
}
