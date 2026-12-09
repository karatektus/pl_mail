<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\DTO\Mail\ComposeContext;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailboxSpecialUse;
use App\Domain\Enum\Mail\SendFailure;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Exception\SendRefusedException;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\SendMessageHandler;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\Message\MessageSendRepository;
use App\Service\Crypto\AutocryptHeader;
use App\Service\Crypto\SealGuard;
use App\Service\Crypto\SealedDrafts;
use App\Service\Crypto\SendingKey;
use App\Service\Imap\ImapConnector;
use App\Service\Imap\MessageSendService;
use App\Service\Imap\MessageThreader;
use App\Service\Label\LabelResolver;
use App\Service\Label\ThreadLabelSynchronizer;
use App\Service\Mail\AttachmentResolver;
use App\Service\Mail\DraftAttachmentService;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Mail\MailSenderRegistry;
use App\Service\Mail\RawMessageResolver;
use App\Service\Mail\SendAndArchive;
use App\Service\Mail\SendOutcomeNotifier;
use App\Tests\Infrastructure\Messaging\Handler\ScriptedDeliverySender;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Send & archive files the conversation only once the reply has gone.
 *
 * The claim worth pinning is the timing. Archiving at the click would leave a
 * conversation out of the Inbox for a reply that was undone or refused — the
 * mail somebody believes they answered — so the archive rides in the send's
 * own envelope and happens in the handler, after the send succeeded. Each test
 * here was checked against that: moved before the send, the refused case
 * fails; dropped, the first one does.
 *
 * Against the real handler, send service and database, with the sender
 * scripted as SendRetryTest does it: the behaviour is what the handler, the
 * label service and the thread do together.
 */
final class SendAndArchiveTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        // Never committed, so the suite leaves nothing behind.
        $this->connection->beginTransaction();

        $this->account = $this->seedAccount('archive');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testASentReplyArchivesTheConversationItAnswers(): void
    {
        [$thread, $draft] = $this->conversationWithReply($this->account);

        $this->handler(new ScriptedDeliverySender([null]))(new SendMessageMessage($draft, null, $thread));

        self::assertSame(['archive'], $this->roles($thread), 'out of the Inbox, into Archive');
    }

    public function testAPlainSendLeavesTheConversationInTheInbox(): void
    {
        [$thread, $draft] = $this->conversationWithReply($this->account);

        $this->handler(new ScriptedDeliverySender([null]))(new SendMessageMessage($draft));

        self::assertSame(['inbox'], $this->roles($thread));
    }

    public function testARefusedSendArchivesNothing(): void
    {
        [$thread, $draft] = $this->conversationWithReply($this->account);

        $this->handler(new ScriptedDeliverySender([
            new SendRefusedException('550 no such user', SendFailure::Refused),
        ]))(new SendMessageMessage($draft, null, $thread));

        self::assertSame(['inbox'], $this->roles($thread), 'the reply did not go, so the conversation stays');
    }

    public function testAnotherPersonsConversationIsNotArchived(): void
    {
        [, $draft]     = $this->conversationWithReply($this->account);
        [$theirs]      = $this->conversationWithReply($this->seedAccount('other'));

        $this->handler(new ScriptedDeliverySender([null]))(new SendMessageMessage($draft, null, $theirs));

        self::assertSame(['inbox'], $this->roles($theirs), 'an id out of a queue is not proof of ownership');
    }

    public function testAnEnvelopeQueuedBeforeTheFeatureArchivesNothing(): void
    {
        // What unserialize() makes of an envelope written by the previous
        // release: no constructor, so the new property is uninitialised.
        $old = new ReflectionClass(SendMessageMessage::class)->newInstanceWithoutConstructor();

        self::assertNull($old->threadToArchive());
    }

    public function testAForwardFromAConversationOffersThatConversation(): void
    {
        [$thread] = $this->conversationWithReply($this->account);

        $forward = new Message();
        $forward->account = $this->account;

        $offered = $this->service()->conversationFor($forward, $this->context($thread), $this->account->usr);

        self::assertSame($thread, $offered?->id);
    }

    public function testANewMessageOffersNothing(): void
    {
        $draft = new Message();
        $draft->account = $this->account;

        self::assertNull($this->service()->conversationFor($draft, $this->context(null), $this->account->usr));
    }

    public function testAThreadViewOfSomebodyElsesConversationOffersNothing(): void
    {
        [$theirs] = $this->conversationWithReply($this->seedAccount('stranger'));

        $draft = new Message();
        $draft->account = $this->account;

        self::assertNull($this->service()->conversationFor($draft, $this->context($theirs), $this->account->usr));
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function service(): SendAndArchive
    {
        return self::getContainer()->get(SendAndArchive::class);
    }

    private function context(?int $thread): ComposeContext
    {
        return new ComposeContext(inline: false, frame: ComposeContext::DOCK_FRAME, thread: $thread);
    }

    /** @return list<string> the system roles the conversation's received message carries */
    private function roles(int $threadId): array
    {
        $roles = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT DISTINCT l.role
                  FROM message m
                  JOIN message_label ml ON ml.message_id = m.id
                  JOIN label l ON l.id = ml.label_id
                 WHERE m.thread_id = :thread AND m.from_address = 'sender@example.test'
                   AND l.role IS NOT NULL
                 ORDER BY l.role
                SQL,
            ['thread' => $threadId],
        );

        return array_values(array_map('strval', $roles));
    }

    /** @return array{int, int} the conversation's id, and the reply draft's */
    private function conversationWithReply(Account $account): array
    {
        $inbox = self::getContainer()->get(LabelResolver::class)->systemLabel(LabelRole::Inbox, $account);

        $thread = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = 'Question';
        $thread->normalizedSubject = 'question';
        $thread->lastMessageAt     = new \DateTimeImmutable('-1 hour');
        $thread->threadingMethod   = ThreadingMethod::References;
        $this->em->persist($thread);

        $received = new Message();
        $received->account        = $account;
        $received->subject        = 'Question';
        $received->fromAddress    = 'sender@example.test';
        $received->receivedAt     = new \DateTimeImmutable('-1 hour');
        $received->hasAttachments = false;
        $received->flags          = [];
        $received->messageId      = sprintf('<question-%s@example.test>', uniqid('', true));
        $received->addLabel($inbox);
        $thread->addMessage($received);
        $this->em->persist($received);

        $reply = new Message();
        $reply->account        = $account;
        $reply->subject        = 'Re: Question';
        $reply->fromAddress    = $account->email;
        $reply->toAddresses    = [['address' => 'sender@example.test']];
        $reply->bodyText       = 'An answer';
        $reply->hasAttachments = false;
        $reply->flags          = [];
        $reply->inReplyTo      = [$received->messageId];
        $thread->addMessage($reply);
        $this->em->persist($reply);

        $this->em->flush();

        $ids = [(int) $thread->id, (int) $reply->id];
        $this->em->clear();

        return $ids;
    }

    private function seedAccount(string $name): Account
    {
        $user = new User();
        $user->email     = sprintf('%s-%s@example.test', $name, uniqid('', true));
        $user->nameFirst = 'Send';
        $user->nameLast  = 'Archive';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account = new Account();
        $account->usr            = $user;
        $account->email          = sprintf('%s@example.test', $name);
        $account->username       = sprintf('%s@example.test', $name);
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);

        $sent = new Mailbox();
        $sent->account       = $account;
        $sent->name          = 'Sent';
        $sent->fullPath      = 'Sent';
        $sent->specialUse    = MailboxSpecialUse::SENT;
        $sent->isSyncEnabled = true;
        $sent->isIdleEnabled = false;
        $this->em->persist($sent);

        $this->em->flush();

        return $account;
    }

    private function handler(ScriptedDeliverySender $sender): SendMessageHandler
    {
        $container = self::getContainer();

        $service = new MessageSendService(
            $container->get(MailboxRepository::class),
            $this->em,
            new MailSenderRegistry([$sender]),
            $container->get(ImapConnector::class),
            $container->get(AttachmentResolver::class),
            $container->get(LabelResolver::class),
            $container->get(LabelRepository::class),
            $container->get(MailChangeRecorder::class),
            $container->get(MessageThreader::class),
            $container->get(ThreadLabelSynchronizer::class),
            $container->get(SealGuard::class),
            $container->get(SealedDrafts::class),
            $container->get(AutocryptHeader::class),
            $container->get(SendingKey::class),
            $container->get(RawMessageResolver::class),
            $container->get(DraftAttachmentService::class),
        );

        return new SendMessageHandler(
            $container->get(MessageRepository::class),
            $container->get(MessageSendRepository::class),
            $service,
            $this->em,
            $container->get(SendOutcomeNotifier::class),
            $container->get(SendAndArchive::class),
            new NullLogger(),
        );
    }
}
