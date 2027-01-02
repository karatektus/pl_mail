<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\DraftPersister;
use App\Service\Mail\SendsUnderWay;
use App\Tests\Support\Mail\OpensComposeWindow;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A draft between Send and the mail leaving, and a window left open past it.
 *
 * For the length of the undo window the message is a draft in every column, so
 * Drafts offered it again and a window opened on it. The mail then left
 * underneath that window, which stayed, and Send in it answered as if what had
 * been typed since had gone too.
 */
final class ComposeSendUnderWayTest extends WebTestCase
{
    use OpensComposeWindow;

    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;

    protected function tearDown(): void
    {
        if (true === isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testADraftBeingSentDoesNotOpenAgain(): void
    {
        $draft = $this->draft();

        $this->post($draft, '<p>As written</p>');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->queued());

        $crawler = $this->client->request('GET', '/compose/edit/' . $draft->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form'));
        self::assertStringContainsString('This message is being sent', $crawler->text());
    }

    public function testACalledOffSendOpensAgain(): void
    {
        $draft = $this->draft();
        $sends = static::getContainer()->get(SendsUnderWay::class);

        $this->post($draft, '<p>As written</p>');
        self::assertTrue($sends->has($draft->id));

        $sends->end((int) $draft->id);

        $crawler = $this->client->request('GET', '/compose/edit/' . $draft->id, server: self::DOCK_FRAME);

        self::assertGreaterThan(0, $crawler->filter('form')->count());
    }

    public function testAnOpenWindowIsToldItsMessageWasSent(): void
    {
        $draft = $this->draft();

        self::assertSame(['exists' => true, 'sent' => false], $this->exists($draft));

        $this->markSent($draft);

        self::assertSame(['exists' => false, 'sent' => true], $this->exists($draft));
    }

    public function testSendingASentMessageUnchangedSendsNothing(): void
    {
        $draft = $this->draft();
        $token = $this->token($draft);
        $this->markSent($draft);
        $before = $this->messages($draft);

        $this->post($draft, '<p>As written</p>', $token);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This message has been sent.', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $this->queued());
        self::assertSame($before, $this->messages($draft));
    }

    public function testWhatWasTypedAfterTheMailLeftIsKeptAsANewDraft(): void
    {
        $draft = $this->draft();
        $token = $this->token($draft);
        $this->markSent($draft);
        $before = $this->messages($draft);

        $this->post($draft, '<p>As written, and one more thing</p>', $token);

        self::assertStringContainsString('had already been sent', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $this->queued(), 'nothing is sent a second time');
        self::assertSame($before + 1, $this->messages($draft));

        $this->em->clear();

        $sent = $this->em->find(Message::class, $draft->id);
        $kept = $this->em->getRepository(Message::class)->findOneBy(['account' => $draft->account->id], ['id' => 'DESC']);

        self::assertInstanceOf(Message::class, $sent);
        self::assertInstanceOf(Message::class, $kept);
        self::assertStringNotContainsString('one more thing', (string) $sent->bodyHtml);
        self::assertNotNull($sent->sentAt);
        self::assertStringContainsString('one more thing', (string) $kept->bodyHtml);
        self::assertNull($kept->sentAt);
        self::assertTrue($kept->isDraft());
        self::assertSame($sent->thread?->id, $kept->thread?->id);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function token(Message $draft): string
    {
        $crawler = $this->client->request('GET', '/compose/edit/' . $draft->id, server: self::DOCK_FRAME);

        return (string) $crawler->filter('input[name="compose[_token]"]')->attr('value');
    }

    private function post(Message $draft, string $body, ?string $token = null): void
    {
        $token ??= $this->token($draft);

        $this->client->request('POST', '/compose/send/' . $draft->id, [
            'compose' => [
                '_token'      => $token,
                'account'     => $draft->account->id . '|' . $draft->account->email,
                'toAddresses' => ['reader@example.test'],
                'subject'     => 'Plans',
                'bodyHtml'    => $body,
            ],
        ]);
    }

    /** @return array{exists: bool, sent: bool} */
    private function exists(Message $draft): array
    {
        $this->client->request('GET', '/compose/draft-exists/' . $draft->id);

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function markSent(Message $draft): void
    {
        $message = $this->em->find(Message::class, $draft->id);
        self::assertNotNull($message);

        $message->sentAt = new DateTimeImmutable();
        $message->flags  = ['\\Seen'];
        $this->em->flush();
    }

    private function messages(Message $draft): int
    {
        return $this->em->getRepository(Message::class)->count(['account' => $draft->account->id]);
    }

    /** @return list<SendMessageMessage> */
    private function queued(): array
    {
        $transport = static::getContainer()->get('messenger.transport.export');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof SendMessageMessage,
        ));
    }

    private function draft(): Message
    {
        $this->client     = static::createClient();
        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (null === $user) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->client->loginUser($user);
        $this->client->disableReboot();
        $this->connection->beginTransaction();

        $this->em->createQuery('UPDATE ' . Account::class . ' a SET a.mailEnabled = false WHERE a.usr = :usr')
            ->setParameter('usr', $user)->execute();
        $this->em->clear();

        $account = new Account();
        $account->usr         = $this->em->find(User::class, $user->id);
        $account->name        = 'sending@example.test';
        $account->username    = 'sending@example.test';
        $account->email       = 'sending@example.test';
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->isPrimary   = true;
        $account->sortOrder   = 0;
        $account->imapHost    = 'imap.example.test';
        $this->em->persist($account);
        $this->em->flush();

        $message               = new Message();
        $message->account      = $account;
        $message->subject      = 'Plans';
        $message->toAddresses  = [['name' => null, 'address' => 'reader@example.test']];
        $message->bodyHtml     = '<p>As written</p>';

        $container->get(DraftPersister::class)->save($message, $account, $account->email);

        return $message;
    }
}
