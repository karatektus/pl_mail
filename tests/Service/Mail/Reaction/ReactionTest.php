<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Reaction;

use App\Domain\Enum\Mail\ReactionRefusal;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Exception\ReactionRefused;
use App\Domain\Interface\MailSenderInterface;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Service\Crypto\AutocryptHeader;
use App\Service\Crypto\SealedDrafts;
use App\Service\Crypto\SealGuard;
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
use App\Service\Mail\Reaction\ConversationReactionResolver;
use App\Service\Mail\Reaction\ReactionPolicy;
use App\Service\Mail\Reaction\ReactionSender;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email as SymfonyEmail;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\TextPart;

/**
 * Reactions in a conversation (#1151): where they are drawn, when one may be
 * sent, and what goes out.
 *
 * Against the real container, like ReadReceiptTest: the resolver, the policy
 * and the send pipeline decide together what the reader sees and what leaves,
 * and the last step — the MIME — is the one Gmail has to recognise.
 */
final class ReactionTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private ConversationReactionResolver $resolver;
    private ReactionPolicy $policy;

    private User $user;
    private Account $account;
    private MessageThread $thread;
    private Message $target;

    private ?SymfonyEmail $lastOutgoing = null;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->resolver   = $container->get(ConversationReactionResolver::class);
        $this->policy     = $container->get(ReactionPolicy::class);

        $this->connection->beginTransaction();

        $this->seed();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    // ── Drawing ──────────────────────────────────────────────────────────────

    /**
     * Two people, one emoji, and the same person twice: one chip, two names.
     * The reactions themselves leave the list of messages, because they are
     * drawn on the one they answer.
     */
    public function testReactionsBecomeChipsOnTheirMessage(): void
    {
        $elena  = $this->incomingReaction('❤️', 'elena@example.test', 'Elena');
        $again  = $this->incomingReaction('❤️', 'Elena@Example.test', 'Elena');
        $tom    = $this->incomingReaction('❤️', 'tom@example.test', 'Tom');
        $party  = $this->incomingReaction('🎉', 'tom@example.test', 'Tom');

        $reactions = $this->resolver->of($this->thread->messages);
        $chips     = $reactions->chipsOf($this->target);

        self::assertCount(2, $chips);
        self::assertSame('❤️', $chips[0]->emoji);
        self::assertSame(['Elena', 'Tom'], $chips[0]->people);
        self::assertSame(2, $chips[0]->count());
        self::assertFalse($chips[0]->mine);
        self::assertSame('🎉', $chips[1]->emoji);

        foreach ([$elena, $again, $tom, $party] as $reaction) {
            self::assertTrue($reactions->isShownElsewhere($reaction));
            self::assertSame($this->target->id, $reactions->targetIdOf($reaction));
        }

        self::assertSame([$this->target], $reactions->withoutReactions($this->thread->messages->toArray()));
    }

    /**
     * A reaction whose message is not in the conversation is shown as what
     * Gmail made it: a mail with a line of text. Hiding it would lose it.
     */
    public function testAReactionWithoutItsMessageStaysAMessage(): void
    {
        $orphan = $this->incomingReaction('👍', 'elena@example.test', 'Elena', inReplyTo: '<elsewhere@example.test>');

        $reactions = $this->resolver->of($this->thread->messages);

        self::assertFalse($reactions->isShownElsewhere($orphan));
        self::assertSame([], $reactions->chipsOf($this->target));
    }

    // ── Whether one may be sent ──────────────────────────────────────────────

    public function testSendingIsOffByDefault(): void
    {
        self::assertFalse($this->user->sendReactions);
        self::assertSame(ReactionRefusal::SettingOff, $this->refusal($this->target));

        $this->user->sendReactions = true;

        self::assertNull($this->refusal($this->target));
    }

    /** Google's limits, which Gmail's own client keeps. */
    public function testGooglesLimitsAreKept(): void
    {
        $this->user->sendReactions = true;

        $this->target->headers = ['list-id' => '<team.example.test>'];
        self::assertSame(ReactionRefusal::MailingList, $this->refusal($this->target));
        $this->target->headers = null;

        $this->target->toAddresses = array_map(
            static fn (int $i): array => ['name' => null, 'address' => sprintf('p%d@example.test', $i)],
            range(1, 21),
        );
        self::assertSame(ReactionRefusal::TooManyRecipients, $this->refusal($this->target));

        $this->target->toAddresses = [['name' => null, 'address' => 'somebody-else@example.test']];
        self::assertSame(ReactionRefusal::NotAddressed, $this->refusal($this->target));

        $reaction = $this->incomingReaction('👍', 'tom@example.test', 'Tom');
        self::assertSame(ReactionRefusal::IsReaction, $this->refusal($reaction));
    }

    // ── Sending ──────────────────────────────────────────────────────────────

    public function testSendingRefusesWhileTheSettingIsOff(): void
    {
        try {
            $this->sender()->react($this->user, $this->target, '👍');
            self::fail('a reaction was sent with the setting off');
        } catch (ReactionRefused $refused) {
            self::assertSame(ReactionRefusal::SettingOff, $refused->refusal);
        }
    }

    public function testSendingRefusesWhatIsNotOneEmoji(): void
    {
        $this->user->sendReactions = true;

        $this->expectException(\InvalidArgumentException::class);

        $this->sender()->react($this->user, $this->target, '👍👍');
    }

    /**
     * A reply to everybody, queued at once, with the user's own chip on the
     * message — and on the wire the three parts in Google's order, with the
     * reaction neither first nor an attachment.
     */
    public function testAReactionIsSentAsGmailsThreePartReply(): void
    {
        $this->user->sendReactions = true;
        $this->user->locale        = 'en';

        $reaction = $this->sender()->react($this->user, $this->target, '❤️');

        self::assertSame('❤️', $reaction->reaction);
        self::assertSame(['<m1@example.test>'], array_map(static fn (string $id): string => '<' . trim($id, '<>') . '>', (array) $reaction->inReplyTo));
        self::assertContains('tom@example.test', array_column((array) $reaction->ccAddresses, 'address'));

        $queued = array_filter(
            $this->exportQueue()->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof SendMessageMessage && $envelope->getMessage()->messageId === $reaction->id,
        );
        self::assertCount(1, $queued);

        $this->em->refresh($this->thread);
        $chips = $this->resolver->of($this->thread->messages)->chipsOf($this->target);
        self::assertCount(1, $chips);
        self::assertTrue($chips[0]->mine);

        self::assertTrue($this->sendService()->send($reaction));

        $body = $this->outgoing()->getBody();
        self::assertInstanceOf(AbstractMultipartPart::class, $body);
        self::assertSame('alternative', $body->getMediaSubtype());

        $types = array_map(static fn ($part): string => $part->getMediaType() . '/' . $part->getMediaSubtype(), $body->getParts());
        self::assertSame(['text/plain', 'text/vnd.google.email-reaction+json', 'text/html'], $types);

        $json = $body->getParts()[1];
        self::assertInstanceOf(TextPart::class, $json);
        self::assertSame(['emoji' => '❤️', 'version' => 1], json_decode($json->getBody(), true));
        self::assertStringNotContainsString('attachment', $json->getPreparedHeaders()->toString());
        self::assertStringContainsString('reacted with ❤️', (string) $reaction->bodyHtml);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function refusal(Message $message): ?ReactionRefusal
    {
        return $this->policy->refusal($this->user, $message, $this->resolver->of($this->thread->messages));
    }

    private function seed(): void
    {
        $this->user = new User();
        $this->user->email     = 'reaction-' . uniqid('', true) . '@example.test';
        $this->user->nameFirst = 'Rea';
        $this->user->nameLast  = 'Ction';
        $this->user->roles     = ['ROLE_USER'];
        $this->user->password  = 'x';
        $this->em->persist($this->user);

        $this->account = new Account();
        $this->account->usr            = $this->user;
        $this->account->email          = 'me@example.test';
        $this->account->username       = 'me@example.test';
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

        $this->thread = new MessageThread();
        $this->thread->account           = $this->account;
        $this->thread->subject           = 'Plans';
        $this->thread->normalizedSubject = 'plans';
        $this->thread->lastMessageAt     = new DateTimeImmutable('-1 hour');
        $this->thread->threadingMethod   = ThreadingMethod::References;
        $this->em->persist($this->thread);

        $this->target = new Message();
        $this->target->account        = $this->account;
        $this->target->subject        = 'Plans';
        $this->target->bodyText       = 'Dinner on Friday?';
        $this->target->bodyHtml       = '<p>Dinner on Friday?</p>';
        $this->target->messageId      = '<m1@example.test>';
        $this->target->fromAddress    = 'elena@example.test';
        $this->target->fromName       = 'Elena';
        $this->target->toAddresses    = [['name' => null, 'address' => 'me@example.test']];
        $this->target->ccAddresses    = [['name' => 'Tom', 'address' => 'tom@example.test']];
        $this->target->receivedAt     = new DateTimeImmutable('-2 hours');
        $this->target->sentAt         = new DateTimeImmutable('-2 hours');
        $this->target->hasAttachments = false;
        $this->thread->addMessage($this->target);
        $this->em->persist($this->target);

        $this->em->flush();
    }

    private function incomingReaction(string $emoji, string $from, string $name, string $inReplyTo = '<m1@example.test>'): Message
    {
        static $n = 0;

        $reaction = new Message();
        $reaction->account        = $this->account;
        $reaction->subject        = 'Re: Plans';
        $reaction->bodyText       = $name . ' reacted via Gmail';
        $reaction->messageId      = sprintf('<r%d-%s@example.test>', ++$n, uniqid());
        $reaction->inReplyTo      = [$inReplyTo];
        $reaction->fromAddress    = $from;
        $reaction->fromName       = $name;
        $reaction->toAddresses    = [['name' => null, 'address' => 'me@example.test']];
        $reaction->receivedAt     = new DateTimeImmutable(sprintf('-%d minutes', 60 - $n));
        $reaction->sentAt         = $reaction->receivedAt;
        $reaction->hasAttachments = false;
        $reaction->reaction       = $emoji;
        $this->thread->addMessage($reaction);
        $this->em->persist($reaction);
        $this->em->flush();

        return $reaction;
    }

    private function sender(): ReactionSender
    {
        return self::getContainer()->get(ReactionSender::class);
    }

    private function exportQueue(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.export');

        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /** The real pipeline with a stand-in transport, as in ReadReceiptTest. */
    private function sendService(): MessageSendService
    {
        $container = self::getContainer();

        return new MessageSendService(
            $container->get(MailboxRepository::class),
            $this->em,
            new MailSenderRegistry([$this->capturingSender()]),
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
    }

    private function capturingSender(): MailSenderInterface
    {
        return new class ($this) implements MailSenderInterface {
            public function __construct(private readonly ReactionTest $test)
            {
            }

            public function supports(Account $account): bool
            {
                return true;
            }

            public function send(SymfonyEmail $email, Account $account): bool
            {
                $this->test->captureOutgoing($email);

                return true;
            }

            public function filesSentCopy(): bool
            {
                return true;
            }
        };
    }

    /** @internal called by the stand-in sender above */
    public function captureOutgoing(SymfonyEmail $email): void
    {
        $this->lastOutgoing = $email;
    }

    private function outgoing(): SymfonyEmail
    {
        self::assertNotNull($this->lastOutgoing, 'nothing was handed to a transport');

        return $this->lastOutgoing;
    }
}
