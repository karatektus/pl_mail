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
 * #896: the conversation view folds the middle of a long conversation into
 * one card. ConversationFoldTest has the rules; this is the page.
 */
final class ConversationFoldViewTest extends WebTestCase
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

    public function testTheMiddleOfALongConversationIsOneCard(): void
    {
        $page = $this->open($this->conversation(6));

        self::assertCount(1, $page->filter('.conversation-fold'));
        // The first, the folded three, the last two: every message is still on
        // the page, the three inside the card.
        self::assertCount(6, $page->filter('[id^="thread_message_"]'));
        self::assertCount(3, $page->filter('.conversation-fold [id^="thread_message_"]'));
        self::assertStringContainsString('3 earlier messages', $page->filter('.conversation-fold button')->text());
    }

    public function testAShortConversationHasNoCard(): void
    {
        self::assertCount(0, $this->open($this->conversation(4))->filter('.conversation-fold'));
    }

    public function testAnUnreadMessageIsNotInsideTheCard(): void
    {
        $page = $this->open($this->conversation(9, unread: [4]));

        // The first; three folded; the unread one; two folded; the last two.
        self::assertCount(2, $page->filter('.conversation-fold'));
        self::assertCount(5, $page->filter('.conversation-fold [id^="thread_message_"]'));
    }

    private function open(int $thread): Crawler
    {
        return $this->client->request('GET', '/mail/thread/' . $thread, server: ['HTTP_X_REQUESTED_WITH' => 'fetch']);
    }

    /**
     * A thread of $length messages from different senders, read except
     * those at the indexes in $unread.
     *
     * @param list<int> $unread
     */
    private function conversation(int $length, array $unread = []): int
    {
        $thread                    = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = sprintf('fold %d', $length);
        $thread->normalizedSubject = mb_strtolower($thread->subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable();
        $thread->messageCount      = $length;
        $thread->addLabel($this->inbox);
        $this->em->persist($thread);

        for ($m = 0; $m < $length; ++$m) {
            $message                 = new Message();
            $message->account        = $this->account;
            $message->thread         = $thread;
            $message->subject        = $thread->subject;
            $message->fromAddress    = sprintf('sender%d@example.test', $m);
            $message->fromName       = sprintf('Sender %d', $m);
            $message->receivedAt     = new DateTimeImmutable(sprintf('-%d minutes', $length - $m));
            $message->seenAt         = true === in_array($m, $unread, true) ? null : $message->receivedAt;
            $message->flags          = [];
            $message->hasAttachments = false;
            $message->bodyText       = 'Hello';
            $message->bodyHtmlSafe   = '<p>Hello</p>';
            $message->addLabel($this->inbox);

            $thread->addMessage($message);
            $this->em->persist($message);
        }

        $this->em->flush();

        return (int) $thread->id;
    }
}
