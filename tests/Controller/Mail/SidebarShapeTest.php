<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Label\LabelResolver;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The sidebar learns that a row came or went without a reload (#1142).
 *
 * Snoozing the first conversation sent `role:snoozed = 1` to every open tab,
 * and every tab patched it onto a Snoozed row it had never drawn: whether the
 * row exists was decided when the page was rendered. The counts answer now
 * carries the sidebar's shape (SidebarCounts::shape()), the page is drawn
 * with it, and a tab that finds them different asks for the sidebar again.
 * What breaks without each test:
 *
 *   - the page and the counts hash different things, and every counts
 *     request redraws the sidebar;
 *   - the first snooze, or the last wake, leaves the hash as it was, and the
 *     row never appears, or never goes;
 *   - a read moves the hash, and every change redraws the sidebar;
 *   - an email snoozed on its own (#615) is not counted, and the Snoozed row
 *     never appears for somebody who snoozes from the email list;
 *   - the open conversation keeps saying nothing about being snoozed.
 */
final class SidebarShapeTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private LabelResolver $labelResolver;
    private Account $account;

    protected function tearDown(): void
    {
        if (isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheCountsCarryTheShapeThePageWasDrawnWith(): void
    {
        $client = $this->signIn();
        $this->inboxThread();

        $crawler = $client->request('GET', '/mail/inbox');
        $drawn   = (string) $crawler->filter('aside#sidebar')->attr('data-ui--sidebar-shape-value');

        self::assertNotSame('', $drawn, 'the sidebar was drawn without its shape');
        self::assertSame($drawn, $this->countedShape($client), 'a page that has just been drawn would redraw its sidebar at once');
    }

    public function testSnoozingTheFirstConversationChangesTheShapeAndTheRedrawHasTheRow(): void
    {
        $client   = $this->signIn();
        $threadId = (int) $this->inboxThread()->id;
        $before   = $this->countedShape($client);

        self::assertStringNotContainsString('href="/mail/snoozed"', $this->sidebarStream($client), 'nothing is snoozed yet, so there is no Snoozed row');

        $this->snooze($client, $threadId, new \DateTimeImmutable('+1 day'));

        $snoozed = $this->countedShape($client);

        self::assertNotSame($before, $snoozed, 'the first snooze left the shape as it was, so no tab learns of the Snoozed row');
        self::assertStringContainsString('href="/mail/snoozed"', $this->sidebarStream($client), 'the redrawn sidebar has no Snoozed row');

        $this->snooze($client, $threadId, null);

        // Not back to $before: the first snooze made the Snoozed label, which
        // is part of the shape (rows take drops by label id), and it stays.
        self::assertNotSame($snoozed, $this->countedShape($client), 'waking the last snoozed conversation left the shape as it was, so the Snoozed row stays');
        self::assertStringNotContainsString('href="/mail/snoozed"', $this->sidebarStream($client), 'the redrawn sidebar kept a Snoozed row with nothing in it');
    }

    public function testReadingMailLeavesTheShapeAlone(): void
    {
        $client = $this->signIn();
        $thread = $this->inboxThread();
        $before = $this->countedShape($client);

        $thread->unreadCount = 1;
        $this->em->flush();

        self::assertSame($before, $this->countedShape($client), 'a read changed the shape, and every change would redraw the sidebar');
    }

    public function testAnEmailSnoozedOnItsOwnBringsTheSnoozedRow(): void
    {
        $client  = $this->signIn();
        $thread  = $this->inboxThread();
        $before  = $this->countedShape($client);

        $message = $thread->messages->first();
        self::assertInstanceOf(Message::class, $message);

        $message->snoozedUntil = new \DateTimeImmutable('+1 day');
        $this->em->flush();

        self::assertNotSame($before, $this->countedShape($client), 'an email snoozed on its own did not count as something snoozed');
    }

    public function testAnOpenSnoozedConversationSaysUntilWhen(): void
    {
        $client   = $this->signIn();
        $threadId = (int) $this->inboxThread()->id;
        $until    = new \DateTimeImmutable('tomorrow 09:00');

        $crawler = $client->request('GET', sprintf('/mail/thread/%d', $threadId));
        self::assertCount(0, $crawler->filter('[data-snooze-note]'), 'a conversation that is not snoozed says it is');

        $this->snooze($client, $threadId, $until);

        $crawler = $client->request('GET', sprintf('/mail/thread/%d', $threadId));
        $note    = $crawler->filter('[data-snooze-note]');

        self::assertCount(1, $note, 'the open snoozed conversation says nothing about it');
        // The words, not the time: how the time reads is the reader's clock
        // and zone (the intl_date filter and clock.time), tested where those are.
        self::assertStringContainsString('Snoozed until', $note->text());
        self::assertCount(1, $crawler->filter('[data-shortcut="snooze"][data-snoozed]'), 'the Snooze button is not pressed');
        self::assertCount(1, $crawler->filter('[data-snooze-unsnooze]'), 'the note\'s Unsnooze has nothing to press');
    }

    // ── Private ──────────────────────────────────────────────────────────────

    private function countedShape(KernelBrowser $client): string
    {
        $client->request('GET', '/mail/sidebar/counts');

        self::assertResponseIsSuccessful();

        $counts = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($counts);
        self::assertArrayHasKey('state:shape', $counts);

        return (string) $counts['state:shape'];
    }

    private function sidebarStream(KernelBrowser $client): string
    {
        $client->request('GET', '/mail/sidebar/stream');

        self::assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    private function snooze(KernelBrowser $client, int $threadId, ?\DateTimeImmutable $until): void
    {
        $crawler = $client->request('GET', '/mail/inbox');

        $client->request(
            'POST',
            sprintf('/status/thread/%d/snooze', $threadId),
            server: [
                'CONTENT_TYPE'      => 'application/json',
                'HTTP_X_CSRF_TOKEN' => (string) $crawler->filter('meta[name="csrf-token"]')->attr('content'),
            ],
            content: json_encode(['until' => $until?->format(DATE_ATOM)], JSON_THROW_ON_ERROR),
        );

        self::assertResponseIsSuccessful();

        $this->em->clear();
    }

    private function signIn(): KernelBrowser
    {
        $client = static::createClient();

        // One kernel and one transaction across the test's requests, rolled
        // back in tearDown, as ThreadSnoozeEndpointTest does and for its reason.
        $client->disableReboot();

        $container           = static::getContainer();
        $this->em            = $container->get(EntityManagerInterface::class);
        $this->connection    = $container->get(Connection::class);
        $this->labelResolver = $container->get(LabelResolver::class);

        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = 'sidebar-shape-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Sidebar';
        $user->nameLast  = 'Shape';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $this->account                 = new Account();
        $this->account->usr            = $user;
        $this->account->email          = 'Sidebar Shape';
        $this->account->username       = 'sidebar-shape-' . uniqid('', true) . '@example.test';
        $this->account->imapHost       = 'localhost';
        $this->account->imapPort       = 993;
        $this->account->imapEncryption = 'ssl';
        $this->account->smtpHost       = 'localhost';
        $this->account->smtpPort       = 587;
        $this->account->smtpEncryption = 'starttls';
        $this->account->password       = 'x';
        $this->account->authType       = 'password';
        $this->account->mailEnabled    = true;
        $this->em->persist($this->account);
        $this->em->flush();

        $client->loginUser($user);

        return $client;
    }

    private function inboxThread(): MessageThread
    {
        $mailbox                = new Mailbox();
        $mailbox->account       = $this->account;
        $mailbox->name          = 'INBOX';
        $mailbox->fullPath      = 'INBOX';
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;
        $this->em->persist($mailbox);

        $thread                    = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = 'Shape fixture';
        $thread->normalizedSubject = 'shape fixture';
        $thread->lastMessageAt     = new \DateTimeImmutable('-1 hour');
        $thread->threadingMethod   = ThreadingMethod::References;
        $thread->unreadCount       = 0;
        $this->em->persist($thread);

        $message                 = new Message();
        $message->account        = $this->account;
        $message->subject        = 'Shape fixture';
        $message->fromAddress    = 'sender@example.test';
        $message->receivedAt     = new \DateTimeImmutable('-1 hour');
        $message->hasAttachments = false;
        $message->messageId      = sprintf('<sidebar-shape-%s@example.test>', uniqid('', true));
        $message->mailbox        = $mailbox;
        $message->imapUid        = 4243;
        $message->addLabel($this->labelResolver->systemLabel(LabelRole::Inbox, $this->account));

        $thread->addMessage($message);
        $this->em->persist($message);
        $this->em->flush();

        return $thread;
    }
}
