<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Helper\RawMessageStorage;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Mail\AttachmentResolver;
use App\Service\Mail\ForwardAsAttachment;
use App\Tests\Support\Mail\OpensComposeWindow;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Forward as attachment (#1199): a window with the original attached as an
 * .eml, byte for byte, from the message menu or from the list.
 *
 * What is pinned is that the file IS the original — not a reconstruction —
 * that a conversation row stands for its newest real message (not a draft
 * that sits after it), that an original that cannot be had is said in the
 * window rather than silently left off or swapped for a rebuild, that there
 * is no 25 MB upload ceiling on it, and that it takes reading the mail.
 */
final class ComposeForwardAttachedTest extends WebTestCase
{
    use OpensComposeWindow;

    private const string ORIGINAL = "Message-ID: <original@example.test>\r\n"
        . "From: Sender <sender@example.test>\r\n"
        . "Subject: Abuse report\r\n"
        . "Received: from mx.example.test by mx.plmail.test\r\n"
        . "\r\n"
        . "The body.\r\n";

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private Account $account;
    private Mailbox $mailbox;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->client->loginUser($this->seed());
    }

    protected function tearDown(): void
    {
        if (true === isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheMessageMenuAttachesTheOriginalBytes(): void
    {
        $original = $this->received('Abuse report', self::ORIGINAL);

        $crawler = $this->client->request('GET', '/compose/forward-attached?messages[]=' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertSame('Fwd: Abuse report', $crawler->filter('[data-compose--compose-target="subject"]')->attr('value'));

        $chip = $crawler->filter('[data-compose-part]');
        self::assertCount(1, $chip);
        self::assertSame('message/rfc822', $chip->attr('data-part-type'));
        self::assertSame('Abuse report.eml', $chip->attr('data-part-name'));

        $part = $this->em->find(MessagePart::class, (int) $chip->attr('data-compose-part'));
        self::assertSame(self::ORIGINAL, file_get_contents(static::getContainer()->get(AttachmentResolver::class)->absolutePathFor($part)));
        self::assertTrue($part->message->hasAttachments);
    }

    public function testAConversationRowAttachesItsNewestMessageAndNotADraftAfterIt(): void
    {
        $thread = $this->thread();
        $older  = $this->received('First', "Subject: First\r\n\r\nold\r\n", $thread, '-2 hours');
        $newest = $this->received('Second', "Subject: Second\r\n\r\nnew\r\n", $thread, '-1 hour');
        $draft  = $this->received('Unsent reply', "Subject: Unsent reply\r\n\r\ndraft\r\n", $thread, '-1 minute');
        $draft->addFlag(MessageFlag::DRAFT);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/compose/forward-attached?conversations[]=' . $thread->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertSame(['Second.eml'], $crawler->filter('[data-compose-part]')->each(
            static fn ($chip): string => (string) $chip->attr('data-part-name'),
        ));
        self::assertNotSame($older->id, $newest->id);
    }

    /** Several rows: one file each, and no subject made up from the first. */
    public function testSeveralRowsAttachOneFileEach(): void
    {
        $one = $this->received('One', "Subject: One\r\n\r\n1\r\n");
        $two = $this->received('Two', "Subject: Two\r\n\r\n2\r\n");

        $crawler = $this->client->request(
            'GET',
            sprintf('/compose/forward-attached?messages[]=%d&messages[]=%d', $one->id, $two->id),
            server: self::DOCK_FRAME,
        );

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-compose-part][data-part-type="message/rfc822"]'));
        self::assertSame('', (string) $crawler->filter('[data-compose--compose-target="subject"]')->attr('value'));
    }

    /**
     * No original on disk, and an IMAP message that no provider can fetch it
     * for: the window says which mail is missing and attaches nothing in its
     * place — not the reconstruction "Show original" would fall back to.
     */
    public function testAMissingOriginalIsSaidAndNotReplacedByAReconstruction(): void
    {
        $original = $this->received('Lost original', null);

        $crawler = $this->client->request('GET', '/compose/forward-attached?messages[]=' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-compose-part]'));
        self::assertStringContainsString('Lost original', implode(' ', $crawler->filter('[role="alert"]')->each(
            static fn ($alert): string => $alert->text(),
        )));
    }

    /**
     * The 25 MB ceiling is on uploads from a browser; a server-side copy of a
     * message is not one. Too large for the sending account is a question for
     * send time.
     */
    public function testAnOriginalOverTheUploadCeilingIsStillAttached(): void
    {
        $body     = str_repeat(str_repeat('x', 998) . "\r\n", 26 * 1024);
        $original = $this->received('Large', "Subject: Large\r\n\r\n" . $body);

        $crawler = $this->client->request('GET', '/compose/forward-attached?messages[]=' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-compose-part]'));
        self::assertGreaterThan(25 * 1024 * 1024, (int) $crawler->filter('[data-compose-part]')->attr('data-part-size'));
    }

    public function testSomeoneElsesMailIsRefused(): void
    {
        $stranger = $this->person('stranger');
        $theirs   = $this->accountFor($stranger);
        $original = $this->received('Not yours', self::ORIGINAL, account: $theirs);

        $this->client->request('GET', '/compose/forward-attached?messages[]=' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseStatusCodeSame(403);
    }

    public function testALinkNamingNothingIsNotFound(): void
    {
        $this->client->request('GET', '/compose/forward-attached', server: self::DOCK_FRAME);

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheFileIsNamedForTheSubjectWithoutWhatAFileSystemRefuses(): void
    {
        $message          = new Message();
        $message->subject = "Re: a/b\\c: \"d\" <e>?\t|f.";

        self::assertSame('Re a b c d e f.eml', ForwardAsAttachment::filename($message));

        $message->subject = '  ';
        self::assertSame('message.eml', ForwardAsAttachment::filename($message));
    }

    // ---------------------------------------------------------------- helpers

    private function received(
        string $subject,
        ?string $raw,
        ?MessageThread $thread = null,
        string $at = '-1 hour',
        ?Account $account = null,
    ): Message {
        $account ??= $this->account;

        $message                 = new Message();
        $message->account        = $account;
        $message->subject        = $subject;
        $message->fromAddress    = 'sender@example.test';
        $message->hasAttachments = false;
        $message->receivedAt     = new DateTimeImmutable($at);
        $message->messageId      = sprintf('<fwd-attached-%s@example.test>', uniqid('', true));
        $message->thread         = $thread ?? $this->thread($account);

        if ($account === $this->account) {
            $message->addLocation($this->mailbox, null);
        }

        $this->em->persist($message);
        $this->em->flush();

        if (null !== $raw) {
            $message->rawPath = static::getContainer()->get(RawMessageStorage::class)
                ->store((int) $account->id, (int) $message->id, $raw);
            $this->em->flush();
        }

        return $message;
    }

    private function thread(?Account $account = null): MessageThread
    {
        $thread                    = new MessageThread();
        $thread->account           = $account ?? $this->account;
        $thread->subject           = 'Forward as attachment fixture';
        $thread->normalizedSubject = 'forward as attachment fixture';
        $thread->threadingMethod   = ThreadingMethod::References;
        $thread->lastMessageAt     = new DateTimeImmutable();
        $thread->unreadCount       = 0;

        $this->em->persist($thread);
        $this->em->flush();

        return $thread;
    }

    private function seed(): User
    {
        $user          = $this->person('owner');
        $this->account = $this->accountFor($user);

        $this->mailbox                = new Mailbox();
        $this->mailbox->account       = $this->account;
        $this->mailbox->name          = 'INBOX';
        $this->mailbox->fullPath      = 'INBOX';
        $this->mailbox->isSyncEnabled = true;
        $this->mailbox->isIdleEnabled = false;
        $this->em->persist($this->mailbox);
        $this->em->flush();

        return $user;
    }

    private function person(string $tag): User
    {
        $user            = new User();
        $user->email     = sprintf('fwd-attached-%s-%s@example.test', $tag, uniqid('', true));
        $user->nameFirst = 'Forward';
        $user->nameLast  = ucfirst($tag);
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function accountFor(User $user): Account
    {
        $email = sprintf('fwd-attached-account-%s@example.test', uniqid('', true));

        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = $email;
        $account->email          = $email;
        $account->username       = $email;
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $account->isPrimary      = true;
        $account->sortOrder      = 0;

        $this->em->persist($account);
        $this->em->flush();

        $user->addAccount($account);

        return $account;
    }
}
