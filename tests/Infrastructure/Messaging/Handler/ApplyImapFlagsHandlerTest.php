<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Messaging\Handler;

use App\Infrastructure\ImapClient\Exception\ImapConnectionException;
use App\Infrastructure\ImapClient\ImapLoop;
use App\Service\Imap\ImapConnector;
use App\Tests\Infrastructure\ImapClient\FakeImapServer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\ApplyImapFlagsHandler;
use App\Infrastructure\Messaging\Message\ApplyImapFlagsMessage;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Imap\ImapFolderProvisioner;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

/**
 * What an outgoing IMAP push does when the server will not take it.
 *
 * The bug behind these: every failure was logged and swallowed, including a
 * failure to reach the server at all. The archive existed only in the local
 * database, and the comment claimed incoming sync would reconcile it — which
 * is false for an outgoing change, because sync reads the server's state *in*.
 * The next pass read the unchanged mailbox and overwrote the local value, so
 * the user watched their action undo itself.
 *
 * The distinction pinned here is the one that makes the fix safe rather than
 * merely louder: a server that is down gets retried, and a password that is
 * wrong does not — five more rejected logins is how a mailbox gets locked or
 * a host banned.
 */
final class ApplyImapFlagsHandlerTest extends KernelTestCase
{
    /** @var list<array{level: string, message: string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->logged = [];
    }

    public function testAnUnreachableServerEscapesTheHandlerSoMessengerRetriesIt(): void
    {
        $handler = $this->handler(false);

        $this->expectException(ImapConnectionException::class);

        $handler(new ApplyImapFlagsMessage('seen', [[1, 10, 4]]));
    }

    public function testTheUnreachableServerIsAnnouncedBeforeItPropagates(): void
    {
        $handler = $this->handler(false);

        try {
            $handler(new ApplyImapFlagsMessage('seen', [[1, 10, 4]]));
        } catch (ImapConnectionException) {
            // The propagation is the previous test's business.
        }

        self::assertSame(
            [['level' => 'warning', 'message' => 'ApplyImapFlagsHandler: server unreachable, will retry']],
            $this->logged,
        );
    }

    /**
     * Credentials are not a transient condition, and retrying them is actively
     * harmful — so this one stops here, exactly as every failure used to.
     */
    public function testABadPasswordIsLoggedAndNotRetried(): void
    {
        $handler = $this->handler(true);

        $handler(new ApplyImapFlagsMessage('seen', [[1, 10, 4]]));

        self::assertSame(
            [['level' => 'error', 'message' => 'ApplyImapFlagsHandler: login refused']],
            $this->logged,
        );
    }

    // ── Fixture ──────────────────────────────────────────────────────────────

    /**
     * A handler whose IMAP connection fails: refused outright, or — with
     * $answers — by a server that is there and turns the password down.
     *
     * Nothing past the login is reached, which is the whole point: these are
     * about the batch never leaving the building, not about what happens to an
     * individual UID once it has.
     */
    private function handler(bool $answers): ApplyImapFlagsHandler
    {
        self::bootKernel();

        $account = new Account();
        $account->usr = new User();

        if (true === $answers) {
            new FakeImapServer(self::getContainer()->get(ImapLoop::class))->pointAt($account);
            $account->password = 'not the password';
        } else {
            $closed = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($closed);

            $account->imapHost = '127.0.0.1';
            $account->imapPort = (int) substr((string) strrchr((string) stream_socket_get_name($closed, false), ':'), 1);
            $account->username = 'user';
            $account->password = 'x';
            $account->authType = 'password';
            fclose($closed);
        }

        $mailbox = new Mailbox();
        $mailbox->account = $account;
        $mailbox->name = 'INBOX';

        $entity = new Message();
        // The handler keys its work by message id, so the entity needs one and
        // Doctrine is not here to assign it.
        new ReflectionProperty(Message::class, 'id')->setValue($entity, 1);

        $messageRepository = $this->createStub(MessageRepository::class);
        $messageRepository->method('findBy')->willReturn([$entity]);

        $mailboxRepository = $this->createStub(MailboxRepository::class);
        $mailboxRepository->method('find')->willReturn($mailbox);

        return new ApplyImapFlagsHandler(
            $messageRepository,
            $mailboxRepository,
            $this->logger(),
            self::getContainer()->get(ImapConnector::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ImapFolderProvisioner::class),
            $this->createStub(AccountRepository::class),
        );
    }

    private function logger(): LoggerInterface
    {
        return new class($this->logged) extends AbstractLogger {
            /** @param list<array{level: string, message: string}> $logged */
            public function __construct(public array &$logged) {}

            /** @param array<mixed> $context */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };
    }
}
