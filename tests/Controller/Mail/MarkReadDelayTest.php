<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\MessageThread;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Going through unread mail without deciding about it (#901), from the web.
 *
 * Two halves of one complaint: an open message left the unread list the
 * moment it was opened, and the unread list itself could only be reached by
 * clicking a count. So: the reader's mark-as-read choice reaches the open
 * conversation as the delay mail--thread-read waits, and the lists that can be
 * narrowed to unread offer the way in.
 *
 * The waiting itself is the browser's; what is checked here is the number the
 * page hands it — 0 at once, milliseconds for a delay, negative for never.
 */
final class MarkReadDelayTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private MessageThread $unread;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
        $this->unread  = $this->thread('Not decided yet', unread: 1);

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** Unchanged for everybody who never touches the setting: at once, as before. */
    public function testAnOpenConversationIsMarkedAtOnceByDefault(): void
    {
        self::assertSame('0', $this->delay());
    }

    public function testADelayReachesTheOpenConversationInMilliseconds(): void
    {
        $this->user->markReadAfter = 8;
        $this->em->flush();

        self::assertSame('8000', $this->delay());
    }

    /**
     * Never is a negative delay rather than a missing controller: the element
     * is also the conversation's scroller, and code finds it by that name.
     */
    public function testNeverLeavesTheControllerInPlaceWithANegativeDelay(): void
    {
        $this->user->markReadAfter = null;
        $this->em->flush();

        self::assertSame('-1', $this->delay());
    }

    /** The way in keeps the list it was on and starts at its first page. */
    public function testAListThatCanBeNarrowedOffersTheWayIn(): void
    {
        $page   = $this->client->request('GET', '/mail/inbox?page=1');
        $switch = $page->filter('a[data-unread-filter]');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $switch);
        self::assertSame('/mail/inbox?unread=1', $switch->attr('href'));

        $label = $this->seedLabel('Receipts');
        $page  = $this->client->request('GET', sprintf('/mail/label/%d?account=%d', $label->id, $this->account->id));

        self::assertSame(
            sprintf('/mail/label/%d?account=%d&unread=1', $label->id, $this->account->id),
            $page->filter('a[data-unread-filter]')->attr('href'),
            'a label narrowed to one account stays narrowed',
        );
    }

    /** Once narrowed, the switch gives way to the chip that says so and leads back out. */
    public function testANarrowedListShowsTheChipInstead(): void
    {
        $page = $this->client->request('GET', '/mail/inbox?unread=1');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('a[data-unread-filter]'));
        self::assertCount(1, $page->filter('[data-unread-filter-on]'));
        self::assertSame('/mail/inbox', $page->filter('[data-unread-filter-on] a')->attr('href'));
    }

    /**
     * The role views read `unread` too, so they get the switch; Unread and a
     * search do not, and a switch that changed only the URL there would claim
     * a filter that is not there.
     */
    public function testOnlyListsThatCanBeNarrowedHaveTheSwitch(): void
    {
        foreach (['/mail/sent', '/mail/trash', '/mail/starred', '/mail/all'] as $url) {
            self::assertCount(1, $this->client->request('GET', $url)->filter('a[data-unread-filter]'), $url);
        }

        foreach (['/mail/unread', '/mail/search?q=decided'] as $url) {
            $page = $this->client->request('GET', $url);

            self::assertResponseIsSuccessful($url);
            self::assertCount(0, $page->filter('a[data-unread-filter]'), $url);
        }
    }

    private function delay(): string
    {
        $page = $this->client->request('GET', sprintf('/mail/thread/%d', $this->unread->id));

        self::assertResponseIsSuccessful();

        return (string) $this->scroller($page)->attr('data-mail--thread-read-delay-value');
    }

    private function scroller(Crawler $page): Crawler
    {
        $scroller = $page->filter('[data-controller="mail--thread-read"]');

        self::assertCount(1, $scroller);

        return $scroller;
    }
}
