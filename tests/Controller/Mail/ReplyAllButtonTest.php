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
 * Reply all where an open conversation offers it (#1139): drawn only when it
 * would reach someone Reply does not, first for a reader who made it their
 * default, and opening with the people it copies in on view.
 *
 * The report was "sometimes Reply all shows up, but it acts like a regular
 * Reply". Both halves are here: a button counted from the addresses on the
 * mail, the reader's own included, and an inline card that folded the Cc
 * away, so a reply-all looked exactly like a reply.
 */
final class ReplyAllButtonTest extends WebTestCase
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

    public function testReplyComesFirstAndReplyAllBesideItWhenSomeoneIsCopiedIn(): void
    {
        $message = $this->mail([(string) $this->account->email], ['tanja@example.test']);

        $page = $this->open($message);

        self::assertSame(['reply', 'reply-all', 'forward'], $this->replyZone($page));
        self::assertSame(['reply', 'reply-all'], $this->menu($page, $message));
    }

    /**
     * Two entries in To, both the reader's. The count the buttons used drew
     * Reply all here, and the draft it opened copied nobody in.
     */
    public function testReplyAllIsNotOfferedForAMailThatOnlyReachedTheReaderTwice(): void
    {
        $own     = (string) $this->account->email;
        $message = $this->mail([$own, strtoupper($own)], []);

        $page = $this->open($message);

        self::assertSame(['reply', 'forward'], $this->replyZone($page));
        self::assertSame(['reply'], $this->menu($page, $message));
    }

    public function testAReaderWhoAnswersEveryoneGetsReplyAllFirst(): void
    {
        $this->user->replyAllByDefault = true;
        $message                       = $this->mail([(string) $this->account->email], ['tanja@example.test']);

        $page = $this->open($message);

        self::assertSame(['reply-all', 'reply', 'forward'], $this->replyZone($page));
        self::assertSame(['reply-all', 'reply'], $this->menu($page, $message));
    }

    /** The default changes the order, not what is offered: one person, one answer. */
    public function testTheDefaultDoesNotConjureReplyAllWhereItAddsNobody(): void
    {
        $this->user->replyAllByDefault = true;
        $message                       = $this->mail([(string) $this->account->email], []);

        self::assertSame(['reply', 'forward'], $this->replyZone($this->open($message)));
    }

    /**
     * The other half of the report. The card written inside the conversation
     * folds From, Cc, Bcc and Subject behind a chevron; a reply-all's Cc sat
     * in there, and the card looked like a plain reply's.
     */
    public function testAnInlineReplyAllOpensWithItsCcOnView(): void
    {
        $message = $this->mail([(string) $this->account->email], ['tanja@example.test']);

        $replyAll = $this->inline('reply-all', $message);
        $reply    = $this->inline('reply', $message);

        self::assertStringNotContainsString('hidden', (string) $replyAll->filter('[data-compose--compose-target="fields"]')->attr('class'));
        self::assertStringNotContainsString('hidden', (string) $replyAll->filter('[data-compose--compose-target="ccField"]')->attr('class'));
        self::assertStringContainsString('tanja@example.test', $replyAll->filter('[data-compose--compose-target="ccField"]')->html());

        // A reply copies nobody in, and keeps the quiet header.
        self::assertStringContainsString('hidden', (string) $reply->filter('[data-compose--compose-target="fields"]')->attr('class'));
    }

    /**
     * One received mail in a thread of its own, from someone else.
     *
     * @param list<string> $to
     * @param list<string> $cc
     */
    private function mail(array $to, array $cc): Message
    {
        $thread                    = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = 'Team lunch';
        $thread->normalizedSubject = 'team lunch';
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable();
        $thread->messageCount      = 1;
        $thread->addLabel($this->inbox);
        $this->em->persist($thread);

        $message                 = new Message();
        $message->account        = $this->account;
        $message->thread         = $thread;
        $message->subject        = $thread->subject;
        $message->fromAddress    = 'katharina@example.test';
        $message->fromName       = 'Katharina';
        $message->toAddresses    = array_map(static fn (string $address): array => ['name' => '', 'address' => $address], $to);
        $message->ccAddresses    = array_map(static fn (string $address): array => ['name' => '', 'address' => $address], $cc);
        $message->receivedAt     = new DateTimeImmutable('-1 minute');
        $message->seenAt         = $message->receivedAt;
        $message->flags          = [];
        $message->hasAttachments = false;
        $message->bodyText       = 'Thursday?';
        $message->bodyHtmlSafe   = '<p>Thursday?</p>';
        $message->addLabel($this->inbox);

        $thread->addMessage($message);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function open(Message $message): Crawler
    {
        $page = $this->client->request('GET', '/mail/thread/' . $message->thread?->id, server: ['HTTP_X_REQUESTED_WITH' => 'fetch']);

        self::assertResponseIsSuccessful();

        return $page;
    }

    private function inline(string $route, Message $message): Crawler
    {
        $page = $this->client->request(
            'GET',
            sprintf('/compose/%s/%d?frame=compose_inline&thread=%d', $route, $message->id, $message->thread?->id),
            server: ['HTTP_TURBO_FRAME' => 'compose_inline'],
        );

        self::assertResponseIsSuccessful();

        return $page;
    }

    /** @return list<string> the reply zone's buttons, by shortcut, in the order drawn */
    private function replyZone(Crawler $page): array
    {
        return $page->filter('[data-reply-actions] a[data-shortcut]')
            ->each(static fn (Crawler $link): string => (string) $link->attr('data-shortcut'));
    }

    /** @return list<string> the reply entries of the message's ⋮ menu, in the order drawn */
    private function menu(Crawler $page, Message $message): array
    {
        $entries = $page
            ->filter(sprintf('[data-mail--message-actions-entity-id-value="%d"] a[href*="/compose/reply"]', $message->id))
            ->each(static fn (Crawler $link): string => (string) $link->attr('href'));

        return array_map(
            static fn (string $href): string => true === str_contains($href, '/compose/reply-all/') ? 'reply-all' : 'reply',
            $entries,
        );
    }
}
