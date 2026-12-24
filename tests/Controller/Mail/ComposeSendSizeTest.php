<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\RefreshSendSizeLimitMessage;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Tests\Support\Mail\OpensComposeWindow;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What the sending account accepts (#1205), in the compose window.
 *
 * Pinned: Send refuses a message over the account's limit with the sizes
 * in the window, and queues nothing; a message under it goes; an account
 * whose limit is not known is not held to any; the From options carry the
 * limit for the window to measure against; and opening the window asks for a
 * limit nobody has looked up yet — once, not every time.
 */
final class ComposeSendSizeTest extends WebTestCase
{
    use OpensComposeWindow;

    private const int MB = 1024 * 1024;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private Account $account;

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

    public function testAMessageOverTheLimitIsRefusedWithBothSizesAndNotQueued(): void
    {
        $this->limit(10 * self::MB);

        $id = $this->draftWith(30 * self::MB);

        $this->send($id);

        $text = $this->client->getCrawler()->filter('[role=alert]')->each(static fn ($n): string => $n->text(''));

        self::assertStringContainsString('accepts up to 10 MB', implode(' ', $text));
        self::assertStringContainsString('about 41 MB', implode(' ', $text), 'counted as it goes out: base64 and its line breaks');
        self::assertCount(0, $this->queued(SendMessageMessage::class));
        self::assertNull($this->reload($id)->sentAt);
    }

    public function testAMessageUnderTheLimitGoes(): void
    {
        $this->limit(10 * self::MB);

        $this->send($this->draftWith(5 * self::MB));

        self::assertCount(1, $this->queued(SendMessageMessage::class));
    }

    public function testAnAccountWhoseLimitIsNotKnownIsHeldToNone(): void
    {
        $this->send($this->draftWith(60 * self::MB));

        self::assertCount(1, $this->queued(SendMessageMessage::class));
    }

    public function testTheFromOptionCarriesTheLimitAndTheWindowHasItsSizeLine(): void
    {
        $this->limit(35 * self::MB);

        $crawler = $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        $option = $crawler->filter('button[data-value^="' . $this->account->id . '|"]');

        self::assertSame((string) (35 * self::MB), $option->attr('data-send-limit'));
        self::assertCount(1, $crawler->filter('[data-testid="compose-send-size"]'));
    }

    public function testOpeningTheWindowAsksForALimitNobodyHasLookedUpOnce(): void
    {
        $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        $asked = $this->queued(RefreshSendSizeLimitMessage::class);

        self::assertCount(1, $asked);
        self::assertSame($this->account->id, $asked[0]->accountId);

        // Looked up a minute ago, with no number in the answer: not asked again.
        $this->account->sendSizeCheckedAt = new DateTimeImmutable('-1 minute');
        $this->em->flush();
        $maintenance = static::getContainer()->get('messenger.transport.maintenance');
        self::assertInstanceOf(InMemoryTransport::class, $maintenance);
        $maintenance->reset();

        $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        self::assertCount(0, $this->queued(RefreshSendSizeLimitMessage::class));
    }

    private function limit(int $bytes): void
    {
        $this->account->sendSizeLimit     = $bytes;
        $this->account->sendSizeCheckedAt = new DateTimeImmutable();
        $this->em->flush();
    }

    /** A draft carrying one file of that many bytes: only its size is read. */
    private function draftWith(int $bytes): int
    {
        $draft               = new Message();
        $draft->account      = $this->account;
        $draft->subject      = 'Large';
        $draft->fromAddress  = $this->account->email;
        $draft->toAddresses  = [['name' => '', 'address' => 'someone@example.test']];
        $draft->bodyHtml     = '<p>Here it is.</p>';
        $draft->hasAttachments = true;
        $draft->receivedAt   = new DateTimeImmutable();
        $draft->messageId    = sprintf('<send-size-%s@example.test>', uniqid('', true));
        $draft->addFlag(MessageFlag::DRAFT);

        $part              = new MessagePart();
        $part->filename    = 'video.mp4';
        $part->contentType = 'video/mp4';
        $part->disposition = 'attachment';
        $part->size        = $bytes;
        $draft->addMessagePart($part);

        $this->em->persist($draft);
        $this->em->flush();

        return (int) $draft->id;
    }

    private function send(int $id): void
    {
        $crawler = $this->client->request('GET', '/compose/edit/' . $id, server: self::DOCK_FRAME);
        $token   = $crawler->filter('input[name="compose[_token]"]')->attr('value');

        $this->client->request('POST', '/compose/send/' . $id, [
            'compose' => [
                '_token'      => $token,
                'account'     => $this->account->id . '|' . $this->account->email,
                'toAddresses' => ['someone@example.test'],
                'subject'     => 'Large',
                'bodyHtml'    => '<p>Here it is.</p>',
            ],
        ], server: self::DOCK_FRAME);

        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function queued(string $class): array
    {
        $found = [];

        foreach (['export', 'maintenance'] as $name) {
            /** @var InMemoryTransport $transport */
            $transport = static::getContainer()->get('messenger.transport.' . $name);

            foreach ($transport->getSent() as $envelope) {
                if ($envelope->getMessage() instanceof $class) {
                    $found[] = $envelope->getMessage();
                }
            }
        }

        return $found;
    }

    private function reload(int $id): Message
    {
        $this->em->clear();

        $message = $this->em->find(Message::class, $id);
        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    private function seed(): User
    {
        $user            = new User();
        $user->email     = sprintf('send-size-%s@example.test', uniqid('', true));
        $user->nameFirst = 'Send';
        $user->nameLast  = 'Size';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $email = sprintf('send-size-account-%s@example.test', uniqid('', true));

        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'Size test';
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

        $this->account = $account;

        return $user;
    }
}
