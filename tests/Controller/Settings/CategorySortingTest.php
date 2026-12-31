<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Mail\CategorySource;
use App\Entity\Ai\AiSettings;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\ReclassifyRecentMessage;
use App\Infrastructure\Messaging\Message\ResortMailboxMessage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Choosing what sorts your mail, and what that choice costs.
 *
 * The setting itself is two columns and would barely be worth a test. What is
 * worth one is the DISPATCH, because it is the difference between a setting
 * that works and one that appears to: without it, mail arriving after the
 * change is sorted the new way and everything already there the old way, so an
 * inbox is filed two ways depending on when each message landed — and the only
 * symptom is tabs that look wrong for reasons nobody can trace back to a
 * radio button they pressed a week ago.
 *
 * And the other half of the same coin: the card submits on change, browsers
 * happily post the option that is already selected, and re-filing a mailbox for
 * that is minutes of a worker spent writing the answers back exactly as they
 * were.
 */
final class CategorySortingTest extends WebTestCase
{
    private const string EMAIL = 'sorting-pref@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;

    /**
     * The client is made HERE and not inside the fixture, because
     * WebTestCase::createClient() refuses to run against a kernel that is
     * already booted — and reaching for the entity manager in setUp() is what
     * boots one.
     */
    protected function setUp(): void
    {
        $this->client = static::createClient();

        // KernelBrowser reboots the kernel between requests by default, which
        // takes the container with it — and with the container, the connection
        // holding this test's transaction and the in-memory transport it is
        // about to inspect. Both have to survive the POST to be worth reading.
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testChoosingTheAssistantIsStoredAndRefilesTheMailbox(): void
    {
        [$client] = $this->signedIn();

        $this->post($client, ['source' => CategorySource::Assistant->value]);

        self::assertResponseRedirects();

        self::assertSame(CategorySource::Assistant->value, $this->reread()->categorySorting->source);

        self::assertCount(1, $this->queued(), 'a changed answer re-files the mail already there');
    }

    public function testOverrulingTheProviderIsStoredAndRefilesTheMailbox(): void
    {
        [$client] = $this->signedIn();

        $this->post($client, ['overrideProvider' => '1']);

        self::assertTrue($this->reread()->categorySorting->overrideProvider);

        self::assertCount(1, $this->queued());
    }

    /**
     * The tabs can be switched off, and that moves no mail (#29).
     *
     * On by default. Off is stored and queues nothing: hiding the tabs changes
     * what is drawn, not which category anything is filed under, so there is no
     * mailbox to re-file — unlike the two controls beside it.
     */
    public function testSwitchingTheTabsOffIsStoredAndRefilesNothing(): void
    {
        [$client] = $this->signedIn();

        self::assertTrue($this->reread()->categorySorting->tabs, 'tabs are on until somebody says otherwise');

        $this->post($client, ['tabs' => '0']);

        self::assertResponseRedirects();
        self::assertFalse($this->reread()->categorySorting->tabs);
        self::assertCount(0, $this->queued());

        // And a post that does not mention them leaves them as they are.
        $this->post($client, ['overrideProvider' => '1']);

        self::assertFalse($this->reread()->categorySorting->tabs);
    }

    /**
     * The account page's tabs (#55): off until switched on, stored in the
     * settings bag, and offered only while the inbox has tabs at all — with One
     * list there is nothing for the switch to show.
     */
    public function testTheAccountTabsSwitchIsOffUntilSwitchedOnAndOnlyOfferedWithTabs(): void
    {
        [$client] = $this->signedIn();

        self::assertFalse($this->reread()->accountInboxTabs);

        $card = $client->request('GET', '/settings/categories');
        self::assertSame('0', $card->filter('input[name="accountTabs"]:checked')->attr('value'));

        $this->post($client, ['accountTabs' => '1']);

        self::assertResponseRedirects();
        self::assertTrue($this->reread()->accountInboxTabs);
        self::assertCount(0, $this->queued(), 'drawing tabs re-files nothing');

        // A post that does not mention it leaves it, and One list hides it.
        $this->post($client, ['tabs' => '0']);

        self::assertTrue($this->reread()->accountInboxTabs);
        self::assertCount(0, $client->request('GET', '/settings/categories')->filter('input[name="accountTabs"]'));

        $this->post($client, ['tabs' => '1']);
        $this->post($client, ['accountTabs' => '0']);

        self::assertFalse($this->reread()->accountInboxTabs);
        self::assertNull($this->reread()->getSetting(User::SETTING_ACCOUNT_INBOX_TABS), 'off is the absent key');
    }

    /** Instant tabs (#1302): the same rules as the switch above it. */
    public function testTheInstantTabsSwitchIsOffUntilSwitchedOnAndOnlyOfferedWithTabs(): void
    {
        [$client] = $this->signedIn();

        self::assertFalse($this->reread()->instantTabs);

        $card = $client->request('GET', '/settings/categories');
        self::assertSame('0', $card->filter('input[name="instantTabs"]:checked')->attr('value'));
        self::assertSame('false', $client->request('GET', '/mail/inbox')->filter('body')->attr('data-mail--mail-pane-keep-tabs-value'));

        $this->post($client, ['instantTabs' => '1']);

        self::assertResponseRedirects();
        self::assertTrue($this->reread()->instantTabs);
        self::assertCount(0, $this->queued(), 'drawing tabs re-files nothing');
        self::assertSame('true', $client->request('GET', '/mail/inbox')->filter('body')->attr('data-mail--mail-pane-keep-tabs-value'));

        $this->post($client, ['tabs' => '0']);

        self::assertTrue($this->reread()->instantTabs);
        self::assertCount(0, $client->request('GET', '/settings/categories')->filter('input[name="instantTabs"]'));

        $this->post($client, ['tabs' => '1']);
        $this->post($client, ['instantTabs' => '0']);

        self::assertFalse($this->reread()->instantTabs);
        self::assertNull($this->reread()->getSetting(User::SETTING_INSTANT_TABS), 'off is the absent key');
    }

    /**
     * Tabs off with the assistant still sorting is said out loud, and only then.
     *
     * It is allowed — the mail is theirs — but every new message then costs a
     * model call to choose a tab nobody is shown, which is worth one sentence.
     */
    public function testTheCardWarnsOnlyWhenTheAssistantSortsIntoTabsThatAreOff(): void
    {
        [$client] = $this->signedIn();

        $settings = $this->em->getRepository(AiSettings::class)->findOneBy([]) ?? new AiSettings();
        $settings->isEnabled             = true;
        $settings->baseUrl               = 'http://model-host.invalid:11434';
        $settings->chatModel             = 'qwen3:4b-instruct';
        $settings->categorisationEnabled = true;
        $this->em->persist($settings);
        $this->em->flush();

        $warning = fn (): int => $client->request('GET', '/settings/categories')
            ->filter('[data-sorting-tabs-warning]')
            ->count();

        self::assertSame(0, $warning(), 'tabs on, rules');

        $this->post($client, ['tabs' => '0']);
        self::assertSame(0, $warning(), 'tabs off, rules: nothing is being asked of the model');

        $this->post($client, ['source' => CategorySource::Assistant->value]);
        self::assertSame(1, $warning(), 'tabs off and the assistant still sorting');

        $this->post($client, ['tabs' => '1']);
        self::assertSame(0, $warning(), 'tabs on, assistant: the ordinary case');
    }

    /**
     * Pressing the option that is already chosen costs nothing.
     *
     * Not a micro-optimisation: these controls submit on change, and a mailbox
     * re-file is minutes of a worker. Dispatching on every save would let a
     * distracted click queue that work to write the same answers back.
     */
    public function testPressingTheOptionAlreadyChosenDispatchesNothing(): void
    {
        [$client] = $this->signedIn();

        $this->post($client, ['source' => CategorySource::Rules->value]);

        self::assertResponseRedirects();
        self::assertCount(0, $this->queued());
    }

    /**
     * A value from nowhere sorts mail the ordinary way rather than 500ing.
     *
     * The field is a radio group, so anything else arrived by hand — and the
     * charitable reading is the one that leaves somebody with a working inbox.
     */
    public function testAnUnknownSourceFallsBackToTheRules(): void
    {
        [$client] = $this->signedIn();

        $this->post($client, ['source' => 'astrology']);

        self::assertSame(CategorySource::Rules->value, $this->reread()->categorySorting->source);
    }

    /**
     * Asking again queues the work, clamped to what one press may cost.
     *
     * The ceiling is the point of the test. Five hundred model calls is the
     * better part of an hour on a host everybody shares, and the field is a
     * `<select>` — so anything else arrived by hand, and the charitable reading
     * is the one that does not let a hand-edited request spend the afternoon.
     */
    public function testAskingAgainQueuesABoundedRun(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', '/settings/sorting/again', [
            '_token' => $this->token($client),
            'limit'  => '99999',
        ]);

        self::assertResponseRedirects();

        $queued = $this->queued(ReclassifyRecentMessage::class);

        self::assertCount(1, $queued);
        self::assertSame(500, $queued[0]->limit, 'clamped to the ceiling, not taken at face value');
    }

    /**
     * A run that finds nothing to do still finishes, rather than sitting queued.
     *
     * An empty mailbox is the ordinary case on a fresh installation, and a job
     * row stuck at "queued" forever is exactly the thing the indicator exists to
     * not do. `begin(0)` then `finish` is the honest shape: it ran, there were
     * none.
     */
    public function testAskingAgainOnAnEmptyMailboxStillCompletes(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', '/settings/sorting/again', [
            '_token' => $this->token($client),
            'limit'  => '100',
        ]);

        $queued = $this->queued(ReclassifyRecentMessage::class);

        self::assertCount(1, $queued);
        self::assertSame(100, $queued[0]->limit, 'a size the form offers is taken as given');
    }

    /** And it is refused without a token, like everything else on this card. */
    public function testAskingAgainWithoutATokenIsRefused(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', '/settings/sorting/again', ['limit' => '200']);

        self::assertSame(403, $client->getResponse()->getStatusCode());
        self::assertCount(0, $this->queued(ReclassifyRecentMessage::class));
    }

    public function testAPostWithoutATokenIsRefused(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', '/settings/sorting', ['source' => CategorySource::Assistant->value]);

        self::assertSame(403, $client->getResponse()->getStatusCode());
        self::assertCount(0, $this->queued());
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    /** @param array<string, string> $fields */
    private function post(KernelBrowser $client, array $fields): void
    {
        $client->request('POST', '/settings/sorting', [
            '_token' => $this->token($client),
            ...$fields,
        ]);
    }

    /**
     * The row as it stands now.
     *
     * Re-read rather than refreshed: the request cycle leaves the object made
     * in the fixture detached, and refresh() on a detached entity is an error
     * rather than a re-read.
     */
    private function reread(): User
    {
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);

        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /**
     * @param class-string $type
     *
     * @return list<object>
     */
    private function queued(string $type = ResortMailboxMessage::class): array
    {
        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.maintenance');

        return array_values(array_filter(
            array_map(static fn (object $envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof $type,
        ));
    }

    private function token(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/settings/categories');

        return (string) $crawler
            ->filter('form[action="/settings/sorting"] input[name="_token"]')
            ->first()
            ->attr('value');
    }

    /** @return array{KernelBrowser} */
    private function signedIn(): array
    {
        $user            = new User();
        $user->email     = self::EMAIL;
        $user->nameFirst = 'Sorting';
        $user->nameLast  = 'Preference';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        $this->client->loginUser($user);

        return [$this->client];
    }
}
