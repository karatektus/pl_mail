<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\DTO\Mail\IngestedMessage;
use App\Domain\DTO\Push\NotifyScope;
use App\Domain\Enum\Mail\ArrivalPlace;
use App\Domain\Enum\Mail\SyncTrigger;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Jmap\State\StateManager;
use App\Repository\Mail\Contact\ContactRepository;
use App\Service\Imap\MessageThreader;
use App\Service\Mail\ClassificationHold;
use App\Service\Mail\InitialImportState;
use App\Service\Mail\MailBodySanitizer;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Mail\MessageCategorizer;
use App\Service\Mail\NotifyScopes;
use App\Service\Mail\PostIngestPipeline;
use App\Service\Mail\RawMessageResolver;
use App\Service\Mail\SyncOrigin;
use App\Service\Rule\MailRuleEngine;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The arrival event a doorbell subscription is told from, followed from
 * persist to the buffer PushDispatcher drains: mail the provider delivered
 * without a usable `Received:` header must still be announced, and a mailbox
 * import must stay silent however many such messages it is bringing in.
 */
final class ArrivalNotificationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private SyncOrigin $origin;
    private Account $account;
    private Mailbox $mailbox;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->origin     = $container->get(SyncOrigin::class);

        // Never committed, so the suite leaves nothing behind.
        $this->connection->beginTransaction();

        $this->account = $this->seedAccount();
        $this->mailbox = $this->seedMailbox();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAFoldedReceivedDateIsReadAndTheArrivalIsAnnounced(): void
    {
        $state = $this->liveState();

        $message = $this->syncMessage(['received' => "from a.example.test by smtp.provider.example with ESMTPS;\r\n Mon, 14 Dec 2026\r\n 14:58:35 +0000"]);

        self::assertNotNull($message->providerAcceptedAt);
        self::assertSame('2026-12-14 14:58:35', gmdate('Y-m-d H:i:s', $message->providerAcceptedAt->getTimestamp()));
        self::assertSame(ArrivalPlace::Inbox, $message->arrivedIn);

        $this->pipeline()->run($this->account, [new IngestedMessage($message, $this->account)]);

        self::assertSame([(int) $this->account->id => [NotifyScope::PRIMARY]], $state->drainArrivals());
    }

    public function testAMessageDeliveredWithoutAReceivedHeaderIsStillAnnounced(): void
    {
        $state = $this->liveState();

        $message = $this->syncMessage(['subject' => 'Delivered without a Received header']);

        self::assertNull($message->providerAcceptedAt);
        self::assertSame(ArrivalPlace::Inbox, $message->arrivedIn, 'the arrival is known even when the time is not');

        $this->pipeline()->run($this->account, [new IngestedMessage($message, $this->account)]);

        self::assertSame([(int) $this->account->id => [NotifyScope::PRIMARY]], $state->drainArrivals());
    }

    public function testAMessageWithAnUnreadableReceivedDateIsStillAnnounced(): void
    {
        $state = $this->liveState();

        $message = $this->syncMessage(['received' => 'by mx.example.test; some time last week, probably']);

        self::assertNull($message->providerAcceptedAt);
        self::assertSame(ArrivalPlace::Inbox, $message->arrivedIn);

        $this->pipeline()->run($this->account, [new IngestedMessage($message, $this->account)]);

        self::assertSame([(int) $this->account->id => [NotifyScope::PRIMARY]], $state->drainArrivals());
    }

    /**
     * An import brings in a mailbox history nobody is watching. However many
     * of its messages the provider handed over without a Received header, the
     * now-independent arrival column must not turn that into a storm.
     */
    public function testAnImportOfMessagesWithoutReceivedHeadersAnnouncesNothing(): void
    {
        $state = self::getContainer()->get(StateManager::class);
        $state->drainArrivals();

        // Still importing: the mailbox is sync-enabled and its importFloorUid is 0.
        $ingested = [];

        for ($i = 0; $i < 25; ++$i) {
            $ingested[] = new IngestedMessage(
                $this->syncMessage(['subject' => 'Imported without Received ' . $i]),
                $this->account,
            );
        }

        self::assertSame(ArrivalPlace::Inbox, $ingested[0]->message->arrivedIn, 'the column is written during an import too');
        self::assertNull($ingested[0]->message->providerAcceptedAt);

        $this->pipeline()->run($this->account, $ingested);

        self::assertSame([], $state->drainArrivals(), 'an import is not new mail');
    }

    /**
     * Puts the mailbox in live state for MailboxRepository::findImporting():
     * it is sync-enabled and its importFloorUid is 0.
     */
    private function liveState(): StateManager
    {
        $state = self::getContainer()->get(StateManager::class);
        $state->drainArrivals();

        $this->mailbox->importFloorUid = 0;
        $this->em->flush();

        return $state;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private function syncMessage(array $headers): Message
    {
        $message = new Message();
        $message->account = $this->account;
        $message->addLocation($this->mailbox, null);
        $message->subject = 'Arrival notification fixture';
        $message->fromAddress = 'sender@example.test';
        $message->receivedAt = new \DateTimeImmutable('-1 hour');
        $message->hasAttachments = false;
        $message->bodyHtml = '<p>hello</p>';
        $message->messageId = sprintf('<arrival-notification-%s@example.test>', uniqid('', true));
        $message->headers = $headers;
        $message->gmailLabelIds = ['INBOX'];

        $this->origin->during(SyncTrigger::Poll, fn () => $this->em->persist($message));
        $this->em->flush();

        return $message;
    }

    /**
     * Built by hand rather than pulled from the container so the test can pass
     * its own steps — the real service takes them from a tagged iterator.
     */
    private function pipeline(): PostIngestPipeline
    {
        $container = self::getContainer();

        return new PostIngestPipeline(
            $container->get(ContactRepository::class),
            $container->get(MailBodySanitizer::class),
            $container->get(RawMessageResolver::class),
            $container->get(MessageCategorizer::class),
            $container->get(InitialImportState::class),
            $container->get(ClassificationHold::class),
            $container->get(MessageThreader::class),
            $container->get(MailRuleEngine::class),
            $container->get(MailChangeRecorder::class),
            $container->get(NotifyScopes::class),
            $this->em,
            $container->get(LoggerInterface::class),
            [],
        );
    }

    private function seedAccount(): Account
    {
        $user = new User();
        $user->email = 'arrival-notification-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Arrival';
        $user->nameLast = 'Notification';
        $user->roles = ['ROLE_USER'];
        $user->password = 'x';
        $this->em->persist($user);

        $account = new Account();
        $account->usr = $user;
        $account->email = 'Arrival Notification Fixture';
        $account->username = 'arrival-notification-fixture@example.test';
        $account->imapHost = 'localhost';
        $account->imapPort = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost = 'localhost';
        $account->smtpPort = 587;
        $account->smtpEncryption = 'starttls';
        $account->password = 'x';
        $account->authType = 'password';
        $account->mailEnabled = true;
        $this->em->persist($account);

        $this->em->flush();

        return $account;
    }

    private function seedMailbox(): Mailbox
    {
        $mailbox = new Mailbox();
        $mailbox->account = $this->account;
        $mailbox->name = 'INBOX';
        $mailbox->fullPath = 'INBOX';
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;

        $this->em->persist($mailbox);
        $this->em->flush();

        return $mailbox;
    }
}
