<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Controller\Mail\ComposeController;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\User\User\UserRepository;
use App\Service\Label\LabelResolver;
use App\Tests\Support\Mail\OpensComposeWindow;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The Send pill's two halves reach the send queue as what they say.
 *
 * Between the button and the worker there is one place the choice can be lost:
 * the controller turning the posted `archive_after_send` into the envelope's
 * conversation. These tests stop at the queued envelope — SendAndArchiveTest
 * takes it from there — and cover the three ways in: the chevron entry, the
 * pill that a person made Send & archive, and the keyboard shortcut, which
 * posts no button at all and must still do what the pill does.
 */
final class ComposeSendAndArchiveTest extends WebTestCase
{
    use OpensComposeWindow;

    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';
    private const string FIELD       = ComposeController::ARCHIVE_AFTER_SEND;

    private EntityManagerInterface $em;
    private Connection $connection;

    protected function tearDown(): void
    {
        if (true === isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAReplyOffersSendAndArchiveBehindTheChevron(): void
    {
        $client = static::createClient();
        [$user, $original] = $this->conversation($client);

        $crawler = $client->request('GET', '/compose/reply/' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        // Two pills, the header's and the bar's, each with Send and its entry.
        self::assertCount(2, $crawler->filter(sprintf('button[name="%s"][value="1"]', self::FIELD)));
        self::assertCount(2, $crawler->filter(sprintf('button[name="%s"][value="0"]', self::FIELD)));
    }

    public function testWithSendAndArchiveAsTheButtonTheChevronOffersPlainSend(): void
    {
        $client = static::createClient();
        [$user, $original] = $this->conversation($client);

        $user->sendAndArchiveByDefault = true;
        $this->em->flush();

        $crawler = $client->request('GET', '/compose/reply/' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        $other = $crawler->filter('[data-compose-send-other]');
        self::assertCount(2, $other);
        self::assertSame('0', $other->first()->attr('value'));
        self::assertSame('Send', trim($other->first()->text()));
    }

    public function testANewMessageOffersNoSendAndArchive(): void
    {
        $client = static::createClient();
        $this->conversation($client);

        $crawler = $client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(sprintf('[name="%s"]', self::FIELD)));
    }

    public function testSendAndArchiveQueuesTheConversationWithTheSend(): void
    {
        $client = static::createClient();
        [, $original] = $this->conversation($client);

        $this->reply($client, $original, '1');

        self::assertSame($original->thread?->id, $this->queued()->threadToArchive());
    }

    public function testPlainSendQueuesNoConversation(): void
    {
        $client = static::createClient();
        [, $original] = $this->conversation($client);

        $this->reply($client, $original, '0');

        self::assertNull($this->queued()->threadToArchive());
    }

    public function testASendWithNoButtonBehindItFollowsTheDefault(): void
    {
        $client = static::createClient();
        [$user, $original] = $this->conversation($client);

        $user->sendAndArchiveByDefault = true;
        $this->em->flush();

        $this->reply($client, $original, null);

        self::assertSame($original->thread?->id, $this->queued()->threadToArchive());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function reply(KernelBrowser $client, Message $original, ?string $archive): void
    {
        $crawler = $client->request('GET', '/compose/reply/' . $original->id, server: self::DOCK_FRAME);
        $token   = $crawler->filter('input[name="compose[_token]"]')->attr('value');
        $account = $original->account;

        $fields = [
            'compose' => [
                '_token'      => $token,
                'account'     => $account->id . '|' . $account->email,
                'toAddresses' => ['sender@example.test'],
                'subject'     => 'Re: Question',
                'bodyHtml'    => '<p>An answer</p>',
            ],
        ];

        if (null !== $archive) {
            $fields[self::FIELD] = $archive;
        }

        $client->request('POST', '/compose/send?reply_to=' . $original->id, $fields);

        self::assertResponseIsSuccessful();
    }

    private function queued(): SendMessageMessage
    {
        $transport = static::getContainer()->get('messenger.transport.export');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $sends = array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof SendMessageMessage,
        ));

        self::assertCount(1, $sends, 'one send queued');

        return $sends[0];
    }

    /** @return array{User, Message} the signed-in user, and the message a reply answers */
    private function conversation(KernelBrowser $client): array
    {
        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (null === $user) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $client->loginUser($user);
        $client->disableReboot();

        $this->connection->beginTransaction();

        // Only this test's account sends, so the sender picker has one answer.
        $this->em->createQuery(
            'UPDATE ' . Account::class . ' a SET a.mailEnabled = false WHERE a.usr = :usr',
        )->setParameter('usr', $user)->execute();
        $this->em->clear();

        $user = $this->em->find(User::class, $user->id);

        $account = new Account();
        $account->usr         = $user;
        $account->name        = 'archive@example.test';
        $account->username    = 'archive@example.test';
        $account->email       = 'archive@example.test';
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->isPrimary   = true;
        $account->sortOrder   = 0;
        $account->imapHost    = 'imap.example.test';
        $this->em->persist($account);
        $this->em->flush();

        $thread = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = 'Question';
        $thread->normalizedSubject = 'question';
        $thread->lastMessageAt     = new \DateTimeImmutable('-1 hour');
        $thread->threadingMethod   = ThreadingMethod::References;
        $this->em->persist($thread);

        $original = new Message();
        $original->account        = $account;
        $original->subject        = 'Question';
        $original->fromAddress    = 'sender@example.test';
        $original->toAddresses    = [['address' => 'archive@example.test']];
        $original->receivedAt     = new \DateTimeImmutable('-1 hour');
        $original->hasAttachments = false;
        $original->flags          = [];
        $original->messageId      = sprintf('<question-%s@example.test>', uniqid('', true));
        $original->addLabel($container->get(LabelResolver::class)->systemLabel(LabelRole::Inbox, $account));
        $thread->addMessage($original);
        $this->em->persist($original);
        $this->em->flush();

        return [$user, $original];
    }
}
