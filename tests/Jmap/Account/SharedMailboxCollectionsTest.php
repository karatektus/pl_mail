<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Account;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\PushTransport;
use App\Domain\Interface\PushSenderInterface;
use App\Entity\AddressBook\AddressBook;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Mail\AccountAccess;
use App\Entity\Task\TaskList;
use App\Entity\User\PushSubscription;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Jmap\Protocol\StateChangeBuilder;
use App\Jmap\Push\PushDispatcher;
use App\Jmap\Push\PushSenderRegistry;
use App\Jmap\Session\SessionBuilder;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Repository\User\PushSubscription\PushSubscriptionRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\MailboxAccess;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;
use Psr\Log\NullLogger;

/**
 * A shared mailbox's calendars, task lists and address books over JMAP
 * (#1073): under the mailbox's account, read by every member, written by
 * those who may organize it, and kept as the owner's.
 *
 * The seed's account is the owner's; Chris is the member.
 */
final class SharedMailboxCollectionsTest extends JmapTestCase
{
    private User $member;
    private AccountAccess $access;
    private Calendar $calendar;
    private TaskList $list;
    private AddressBook $book;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member            = new User();
        $this->member->email     = 'chris-' . uniqid('', true) . '@example.test';
        $this->member->nameFirst = 'Chris';
        $this->member->nameLast  = 'Member';
        $this->member->roles     = ['ROLE_USER'];
        $this->member->password  = 'x';
        $this->em->persist($this->member);

        $this->calendar           = new Calendar();
        $this->calendar->usr      = $this->user;
        $this->calendar->account  = $this->account;
        $this->calendar->name     = 'Support rota';
        $this->calendar->role     = CalendarRole::Account;
        $this->calendar->timeZone = 'UTC';
        $this->em->persist($this->calendar);

        $this->list          = new TaskList();
        $this->list->usr     = $this->user;
        $this->list->account = $this->account;
        $this->list->name    = 'Courier';
        $this->em->persist($this->list);

        $this->book = new AddressBook($this->user, $this->account, 'contacts/default', 'Suppliers');
        $this->em->persist($this->book);

        // An administrator's share, which team features pause (#1094).
        $this->account->managed = true;

        $this->access            = AccountAccess::forUser($this->account, $this->member);
        $this->access->mailRight = MailRight::Read;
        $this->access->sendRight = SendRight::None;
        $this->em->persist($this->access);
        $this->em->flush();

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    public function testTheMailboxAccountCarriesItsCollections(): void
    {
        $session      = json_decode((string) json_encode(self::getContainer()->get(SessionBuilder::class)->build($this->member)), true);
        $capabilities = $session['accounts'][$this->accountId()]['accountCapabilities'];

        self::assertArrayHasKey(Capability::CALENDARS, $capabilities);
        self::assertArrayHasKey(Capability::TASKS, $capabilities);
        self::assertArrayHasKey(Capability::IETF_CONTACTS, $capabilities);
    }

    public function testAMemberReadsTheCollections(): void
    {
        $calendars = $this->call('Calendar/get', ['ids' => null], [Capability::CALENDARS]);
        self::assertSame([(string) $this->calendar->id], array_column($calendars[1]['list'], 'id'));
        self::assertFalse($calendars[1]['list'][0]['myRights']['mayAddItems'], 'reading only');
        self::assertTrue($calendars[1]['list'][0]['myRights']['mayReadItems']);

        $lists = $this->call('TaskList/get', ['ids' => null], [Capability::TASKS]);
        self::assertContains((string) $this->list->id, array_column($lists[1]['list'], 'id'));

        $books = $this->call('AddressBook/get', ['ids' => null], [Capability::IETF_CONTACTS]);
        self::assertContains((string) $this->book->id, array_column($books[1]['list'], 'id'));
    }

    public function testAReaderWritesNothing(): void
    {
        $event = $this->call('CalendarEvent/set', ['create' => ['e' => $this->event()]], [Capability::CALENDARS]);
        self::assertSame(['error', 'forbidden'], [$event[0], $event[1]['type']]);

        $task = $this->call('Task/set', ['create' => ['t' => ['title' => 'Ring the courier', 'taskListId' => (string) $this->list->id]]], [Capability::TASKS]);
        self::assertSame(['error', 'forbidden'], [$task[0], $task[1]['type']]);

        $card = $this->call('ContactCard/set', ['create' => ['c' => ['addressBookIds' => [(string) $this->book->id => true], 'name' => ['full' => 'Acme']]]], [Capability::IETF_CONTACTS]);
        self::assertSame(['error', 'forbidden'], [$card[0], $card[1]['type']]);
    }

    /** An event a member adds is the owner's, like everything on the mailbox. */
    public function testAMemberWhoMayOrganizeAddsAnEventThatStaysTheOwners(): void
    {
        $this->access->mailRight = MailRight::Organize;
        $this->em->flush();
        self::getContainer()->get(MailboxAccess::class)->reset();

        $created = $this->call('CalendarEvent/set', ['create' => ['e' => $this->event()]], [Capability::CALENDARS]);
        $id      = $created[1]['created']['e']['id'] ?? null;
        self::assertNotNull($id, json_encode($created[1]) ?: '');

        $event = $this->em->find(CalendarEvent::class, (int) $id);
        self::assertSame($this->user->id, $event?->calendar?->usr?->id);

        $read = $this->call('CalendarEvent/get', ['ids' => [$id]], [Capability::CALENDARS]);
        self::assertSame('Stand-up', $read[1]['list'][0]['title']);

        $lists = $this->call('TaskList/set', ['update' => [(string) $this->list->id => ['name' => 'Mine']]], [Capability::TASKS]);
        self::assertSame(['error', 'forbidden'], [$lists[0], $lists[1]['type']], 'lists are the owner\'s to arrange');
    }

    public function testATakenAwayShareTakesTheCollections(): void
    {
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        self::getContainer()->get(MailboxAccess::class)->reset();

        $calendars = $this->call('Calendar/get', ['ids' => null], [Capability::CALENDARS]);
        self::assertSame(['error', 'accountNotFound'], [$calendars[0], $calendars[1]['type']]);
    }

    /** A change to the owner's calendars on the mailbox wakes its members. */
    public function testPushPassesTheOwnersChangesOn(): void
    {
        $subscription = PushSubscription::fcm($this->member, 'chris-phone', 'token');
        $subscription->verify((string) $subscription->verificationCode);
        $this->em->persist($subscription);
        $this->em->flush();

        $sender    = new CollectionsRecordingSender();
        $container = self::getContainer();

        new PushDispatcher(
            $container->get(PushSubscriptionRepository::class),
            $container->get(UserRepository::class),
            new PushSenderRegistry([$sender]),
            $container->get(StateChangeBuilder::class),
            new NullLogger(),
            $container->get(AccountAccessRepository::class),
            $container->get(SharedMailboxPreferenceRepository::class),
        )->dispatch([], [], [(int) $this->user->id => [$this->accountId() => ['CalendarEvent' => 'x1']]]);

        self::assertCount(1, $sender->sent);
        self::assertSame(['CalendarEvent' => 'x1'], $sender->payloads[0]['changed'][$this->accountId()] ?? null);
    }

    /** @return array<string, mixed> */
    private function event(): array
    {
        return [
            'calendarIds' => [(string) $this->calendar->id => true],
            'title'       => 'Stand-up',
            'start'       => '2030-01-07T09:00:00',
            'timeZone'    => 'UTC',
            'duration'    => 'PT15M',
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $using
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function call(string $method, array $arguments, array $using): array
    {
        $response = self::getContainer()->get(JmapProcessor::class)->process(JmapRequest::fromArray([
            'using'       => [Capability::CORE, ...$using],
            'methodCalls' => [[$method, ['accountId' => $this->accountId()] + $arguments, 'c']],
        ]), $this->member);

        /** @var array{0: string, 1: array<string, mixed>, 2: string} */
        return json_decode((string) json_encode($response->methodResponses[0]), true);
    }
}

/** Records rather than delivers. */
final class CollectionsRecordingSender implements PushSenderInterface
{
    /** @var list<PushSubscription> */
    public array $sent = [];

    /** @var list<array<string, mixed>> */
    public array $payloads = [];

    public function transport(): PushTransport
    {
        return PushTransport::Fcm;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(PushSubscription $subscription, array $payload): bool
    {
        $this->sent[]     = $subscription;
        $this->payloads[] = $payload;

        return true;
    }
}
