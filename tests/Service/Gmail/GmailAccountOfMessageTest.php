<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\RawMessageStorage;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\PurgeRemoteMessagesMessage;
use App\Service\Gmail\GmailQuotaPacer;
use App\Service\Mail\AttachmentResolver;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\GraphApiClient;
use App\Service\Mail\MessagePurger;
use App\Service\Mail\RawMessageResolver;
use App\Service\OAuth\OAuthTokenManager;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Gmail is asked for a message's attachment and source, and told to delete it,
 * as the mailbox that issued the message's Gmail id (#844).
 *
 * All three asked as the account the message is stored under. Where another
 * Gmail mailbox carries it, that account has no Google grant, or one for a
 * mailbox the id means nothing to: attachments failed, the source was a
 * reconstruction, and mail deleted for good stayed in Gmail.
 */
final class GmailAccountOfMessageTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    /** @var list<string> the Authorization header of every request made of Gmail */
    private array $authorizations = [];

    /** @var list<string> files a test left behind */
    private array $files = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user            = new User();
        $this->user->email     = 'gmail-account-' . uniqid('', true) . '@example.test';
        $this->user->nameFirst = 'Gmail';
        $this->user->nameLast  = 'Account';
        $this->user->roles     = ['ROLE_USER'];
        $this->user->password  = 'x';
        $this->em->persist($this->user);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string|null, string|null}> owner, carrier, whose token Gmail is asked with */
    public static function accounts(): iterable
    {
        yield 'its own Gmail account'                => ['gmail', null, 'owner'];
        yield 'a password account Gmail collects for' => ['password', 'gmail', 'carrier'];
        yield 'another Gmail account'                => ['gmail', 'gmail', 'carrier'];
        // The column is set null when the Gmail account is disconnected, and
        // the Gmail id stays on the row.
        yield 'a carrier that was disconnected'      => ['password', null, null];
        // Not the owner instead: the id was never its mailbox's.
        yield 'a carrier no longer a Gmail account'  => ['gmail', 'password', null];
    }

    #[DataProvider('accounts')]
    public function testAnAttachmentIsFetchedFromTheMailboxThatHasIt(string $owner, ?string $carrier, ?string $asked): void
    {
        $message = $this->message($owner, $carrier);
        $part    = $this->lazyPart($message);

        $resolver = new AttachmentResolver(
            self::getContainer()->get(AttachmentStorageHelper::class),
            $this->gmailClient(['size' => 5, 'data' => self::base64Url('%PDF-')]),
            self::getContainer()->get(GraphApiClient::class),
            $this->em,
            new NullLogger(),
        );

        if (null === $asked) {
            $refusal = null;

            try {
                $resolver->absolutePathFor($part);
            } catch (RuntimeException $e) {
                $refusal = $e->getMessage();
            }

            self::assertStringContainsString('the Gmail account that has the message is not connected', (string) $refusal);
            self::assertSame([], $this->authorizations);
            self::assertSame('gmail://attachment-1', $part->storagePath);

            return;
        }

        $path          = $resolver->absolutePathFor($part);
        $this->files[] = $path;

        self::assertSame('%PDF-', file_get_contents($path));
        self::assertSame([self::bearer($asked)], $this->authorizations);
        self::assertStringContainsString(
            sprintf('/%d/', (int) $message->account->id),
            (string) $part->storagePath,
            'the file is stored under the account the message is in',
        );
    }

    #[DataProvider('accounts')]
    public function testTheSourceIsFetchedFromTheMailboxThatHasIt(string $owner, ?string $carrier, ?string $asked): void
    {
        $raw = "From: sender@example.test\r\nSubject: Invoice\r\n\r\nHello\r\n";

        $resolver = new RawMessageResolver(
            self::getContainer()->get(RawMessageStorage::class),
            $this->gmailClient(['id' => 'gmail-1', 'raw' => self::base64Url($raw)]),
            self::getContainer()->get(GraphApiClient::class),
            $this->em,
            new NullLogger(),
        );

        $path = $resolver->absolutePathFor($this->message($owner, $carrier));

        if (null === $asked) {
            self::assertNull($path);
            self::assertSame([], $this->authorizations);

            return;
        }

        self::assertNotNull($path);
        $this->files[] = $path;

        self::assertSame($raw, file_get_contents($path));
        self::assertSame([self::bearer($asked)], $this->authorizations);
    }

    #[DataProvider('accounts')]
    public function testDeletingForGoodDeletesItInTheMailboxThatHasIt(string $owner, ?string $carrier, ?string $asked): void
    {
        $message  = $this->message($owner, $carrier);
        $expected = match ($asked) {
            'owner'   => [(int) $message->account->id => ['gmail-1']],
            'carrier' => [(int) $message->gmailCarrierAccount?->id => ['gmail-1']],
            default   => [],
        };

        self::getContainer()->get(MessagePurger::class)->purge([$message]);

        self::assertSame($expected, array_column($this->purges(), 'gmailIds', 'accountId'));
    }

    /**
     * An IMAP account's own copy, merged with Gmail's: both servers are told,
     * each in a job of its own, since a job signs in as one account.
     */
    public function testAMergedCopyIsDeletedOnBothServers(): void
    {
        $message = $this->message('password', 'gmail');
        $ownerId = (int) $message->account->id;
        $gmailId = (int) $message->gmailCarrierAccount?->id;

        $inbox                = new Mailbox();
        $inbox->account       = $message->account;
        $inbox->name          = 'INBOX';
        $inbox->fullPath      = 'INBOX';
        $inbox->isSyncEnabled = true;
        $inbox->isIdleEnabled = false;
        $this->em->persist($inbox);

        $message->mailbox = $inbox;
        $message->imapUid = 7;
        $this->em->flush();

        self::getContainer()->get(MessagePurger::class)->purge([$message]);

        $jobs = $this->purges();

        self::assertCount(2, $jobs);
        self::assertSame([$ownerId => ['INBOX' => [7]], $gmailId => []], array_column($jobs, 'imapUids', 'accountId'));
        self::assertSame([$ownerId => [], $gmailId => ['gmail-1']], array_column($jobs, 'gmailIds', 'accountId'));
    }

    // ── fixture ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $answer what Gmail answers to every request */
    private function gmailClient(array $answer): GmailApiClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $this->authorizations[] = $options['normalized_headers']['authorization'][0] ?? '';

            return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR), [
                'response_headers' => ['content-type' => 'application/json'],
            ]);
        });

        return new GmailApiClient(
            $http,
            self::getContainer()->get(OAuthTokenManager::class),
            new GmailQuotaPacer(new MockClock()),
        );
    }

    /** @return list<PurgeRemoteMessagesMessage> */
    private function purges(): array
    {
        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.export');
        $purges    = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof PurgeRemoteMessagesMessage) {
                $purges[] = $message;
            }
        }

        return $purges;
    }

    private static function bearer(string $whose): string
    {
        return sprintf('Authorization: Bearer %s-token', $whose);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function message(string $owner, ?string $carrier): Message
    {
        $account = $this->account($owner, 'owner-token');

        $thread                    = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = 'Invoice';
        $thread->normalizedSubject = 'invoice';
        $thread->threadingMethod   = ThreadingMethod::References;
        $thread->lastMessageAt     = new DateTimeImmutable('-1 hour');
        $thread->unreadCount       = 0;
        $thread->messageCount      = 1;
        $this->em->persist($thread);

        $message                      = new Message();
        $message->account             = $account;
        $message->gmailCarrierAccount = null === $carrier ? null : $this->account($carrier, 'carrier-token');
        $message->gmailId             = 'gmail-1';
        $message->subject             = 'Invoice';
        $message->fromAddress         = 'sender@example.test';
        $message->messageId           = 'invoice@example.test';
        $message->receivedAt          = new DateTimeImmutable('-1 hour');
        $message->hasAttachments      = true;
        $message->flags               = [];
        $thread->addMessage($message);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function lazyPart(Message $message): MessagePart
    {
        $part              = new MessagePart();
        $part->message     = $message;
        $part->filename    = 'invoice.pdf';
        $part->contentType = 'application/pdf';
        $part->disposition = 'attachment';
        $part->isInline    = false;
        $part->storagePath = 'gmail://attachment-1';
        $part->size        = 5;
        $message->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }

    private function account(string $kind, string $token): Account
    {
        $email = $kind . '-' . uniqid('', true) . '@example.test';

        $account                 = new Account();
        $account->usr            = $this->user;
        $account->email          = $email;
        $account->username       = $email;
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = AuthType::Password->value;
        $account->mailEnabled    = true;

        if ('gmail' === $kind) {
            $account->authType         = AuthType::OAuth2->value;
            $account->oauthProvider    = 'google';
            $account->oauthAccessToken = $token;
            $account->oauthTokenExpiry = new DateTimeImmutable('+1 day');
        }

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}
