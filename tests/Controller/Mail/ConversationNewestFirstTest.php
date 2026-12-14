<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * An open conversation drawn newest first (#976), for a reader who chose it.
 *
 * The claim is that only the drawing turns round. Which message is the newest
 * — the one opened expanded, the one the reply buttons answer — and which
 * messages the fold of a long conversation keeps out are decided on the list in
 * conversation order, and a template that reversed that list instead of what
 * it draws would expand the OLDEST message and fold a different middle.
 */
final class ConversationNewestFirstTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOldestFirstIsTheDefaultWithTheReplyButtonsAtTheFoot(): void
    {
        [$thread, $ids] = $this->conversation(3);

        $page = $this->open($thread);

        self::assertSame($ids, $this->drawnOrder($page));
        self::assertCount(0, $page->filter('[data-newest-first]'));
        self::assertTrue($this->replyZoneIsAfterTheMessages($page), 'the reply buttons should follow the messages');
    }

    public function testNewestFirstDrawsTheMessagesTheOtherWayRound(): void
    {
        [$thread, $ids] = $this->conversation(3);
        $this->chooseNewestFirst();

        $page = $this->open($thread);

        self::assertSame(array_reverse($ids), $this->drawnOrder($page));
        self::assertCount(1, $page->filter('#thread_messages_' . $thread . '[data-newest-first]'));
        self::assertFalse($this->replyZoneIsAfterTheMessages($page), 'the reply buttons should be above the messages');
    }

    public function testTheNewestMessageIsStillTheOneOpenedExpanded(): void
    {
        [$thread, $ids] = $this->conversation(3);
        $this->chooseNewestFirst();

        $page = $this->open($thread);

        // The reply buttons answer the newest message, not the first one drawn
        // by accident of a reversed list.
        self::assertMatchesRegularExpression(
            sprintf('#/%d(\?|$)#', $ids[2]),
            (string) $page->filter('[data-reply-actions] a')->first()->attr('href'),
        );
        self::assertSame(
            [$ids[2]],
            $this->drawnOrder($page, '[data-mail--thread-message-expanded-value="true"]'),
            'only the newest message should open expanded',
        );
    }

    public function testALongConversationFoldsTheSameMessagesNewestFirst(): void
    {
        [$thread, $ids] = $this->conversation(6);
        $this->chooseNewestFirst();

        $page = $this->open($thread);

        // Oldest first is: the first, three folded, the last two. Turned round:
        // the last two, the three folded (newest of them first), the first.
        self::assertSame(array_reverse($ids), $this->drawnOrder($page));
        self::assertSame(
            [$ids[3], $ids[2], $ids[1]],
            $this->drawnOrder($page->filter('.conversation-fold')),
        );
    }

    private function chooseNewestFirst(): void
    {
        $this->user->conversationNewestFirst = true;
        $this->em->flush();
    }

    private function open(int $thread): Crawler
    {
        return $this->client->request('GET', '/mail/thread/' . $thread, server: ['HTTP_X_REQUESTED_WITH' => 'fetch']);
    }

    /** @return list<int> the ids of the messages $within draws, matching $also too, in that order */
    private function drawnOrder(Crawler $within, string $also = ''): array
    {
        return array_values(array_map(
            static fn (string $id): int => (int) substr($id, strlen('thread_message_')),
            $within->filter('[id^="thread_message_"]' . $also)->each(static fn (Crawler $node): string => (string) $node->attr('id')),
        ));
    }

    private function replyZoneIsAfterTheMessages(Crawler $page): bool
    {
        $html = $page->html();

        return strpos($html, 'data-reply-zone') > strpos($html, 'class="thread-messages"');
    }

    /**
     * A read thread of $length messages, a minute apart, oldest first.
     *
     * @return array{int, list<int>} the thread id, and its message ids oldest first
     */
    private function conversation(int $length): array
    {
        $thread                    = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = sprintf('order %d', $length);
        $thread->normalizedSubject = mb_strtolower($thread->subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable();
        $thread->messageCount      = $length;
        $thread->addLabel($this->inbox);
        $this->em->persist($thread);

        $messages = [];

        for ($m = 0; $m < $length; ++$m) {
            $message                 = new Message();
            $message->account        = $this->account;
            $message->thread         = $thread;
            $message->subject        = $thread->subject;
            $message->fromAddress    = sprintf('sender%d@example.test', $m);
            $message->fromName       = sprintf('Sender %d', $m);
            $message->receivedAt     = new DateTimeImmutable(sprintf('-%d minutes', $length - $m));
            $message->seenAt         = $message->receivedAt;
            $message->flags          = [];
            $message->hasAttachments = false;
            $message->bodyText       = 'Hello';
            $message->bodyHtmlSafe   = '<p>Hello</p>';
            $message->addLabel($this->inbox);

            $thread->addMessage($message);
            $this->em->persist($message);
            $messages[] = $message;
        }

        $this->em->flush();

        return [(int) $thread->id, array_map(static fn (Message $message): int => (int) $message->id, $messages)];
    }
}
