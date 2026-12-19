<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Label\Label;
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
 * A conversation holding an unsent draft says so in the list (#1223).
 *
 * The row's snippet is the newest message's, and when that is the reader's
 * own unsent reply it read as one that had gone: the only "Draft" on a row
 * was in the Drafts list, on a conversation that was nothing but a draft, or
 * in the bin. Gmail ends the sender column in a red "Draft"; so does this.
 *
 * Through the real list routes and the real template rather than a rendered
 * fragment, because which lists draw the mark is the subject: the Drafts list
 * must not, the Inbox must, and a draft in the bin is not a live draft.
 */
final class DraftMarkTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private Label $drafts;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        // Fixtures live in a transaction this test rolls back, and a rebooted
        // kernel takes the connection holding it with them.
        $this->client->disableReboot();

        $container = static::getContainer();

        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
        $this->drafts  = $this->seedLabel('Drafts', LabelRole::Drafts);
        $this->em->flush();

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAConversationWithADraftReplySaysDraftInTheInbox(): void
    {
        $thread = $this->conversationWithDraft();

        $row = $this->row('/mail/inbox', $thread);

        self::assertCount(1, $row->filter('[data-row-draft-mark]'), 'the unsent reply was not marked');
        self::assertStringContainsString('my unsent reply', $row->text(), 'the snippet is still the newest message, as in Gmail');
    }

    public function testAConversationWithoutADraftIsNotMarked(): void
    {
        $thread = $this->thread('Nothing pending', lastMessageAt: '-1 hour', body: 'just mail');
        $id     = (int) $thread->id;

        self::assertCount(0, $this->row('/mail/inbox', $id)->filter('[data-row-draft-mark]'));
    }

    /** Every row in Drafts is one; the column there names who it is for. */
    public function testTheDraftsListDoesNotMarkItsOwnRows(): void
    {
        $thread = $this->conversationWithDraft();

        self::assertCount(0, $this->row('/mail/drafts', $thread)->filter('[data-row-draft-mark]'));
    }

    // ── Scaffolding ───────────────────────────────────────────────────────

    /** A mail in the Inbox and the reader's unsent reply to it, newest. */
    private function conversationWithDraft(): int
    {
        $thread = $this->thread('Opening hours', lastMessageAt: '-1 hour', body: 'what time do you open');
        $draft  = $this->draftIn($thread, 'my unsent reply');

        $draft->addLabel($this->drafts);
        $thread->addLabel($this->drafts);
        $thread->messageCount = 2;
        $this->em->flush();

        return (int) $thread->id;
    }

    private function draftIn(MessageThread $thread, string $body): Message
    {
        $message                 = new Message();
        $message->account        = $this->account;
        $message->thread         = $thread;
        $message->subject        = $thread->subject;
        $message->fromAddress    = $this->account->email;
        $message->bodyText       = $body;
        $message->receivedAt     = null;
        $message->sentAt         = null;
        $message->seenAt         = new DateTimeImmutable();
        $message->flags          = [MessageFlag::DRAFT->value];
        $message->hasAttachments = false;

        $thread->addMessage($message);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function row(string $list, int $thread): Crawler
    {
        $this->em->clear();

        $row = $this->client->request('GET', $list)->filter('#thread_' . $thread);

        self::assertCount(1, $row, sprintf('the conversation is listed in %s', $list));

        return $row;
    }
}
