<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Entity\Mail\Message;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Jmap\Method\Mail\EmailGetMethod;
use App\Jmap\Method\Mail\EmailReactMethod;
use App\Jmap\Method\Mail\EmailUnreactMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;
use DateTimeImmutable;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Reactions over JMAP (#1151), `urn:plmail:params:jmap:reactions`: the four
 * Email/get properties a phone draws them from, and Email/react, which sends
 * one. The phone holds no rule of its own, so the answers here are the web's.
 */
final class EmailReactionsTest extends JmapTestCase
{
    private EmailGetMethod $get;
    private EmailReactMethod $react;
    private EmailUnreactMethod $unreact;
    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->get   = $container->get(EmailGetMethod::class);
        $this->react   = $container->get(EmailReactMethod::class);
        $this->unreact = $container->get(EmailUnreactMethod::class);

        $transport = $container->get('messenger.transport.export');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->transport = $transport;
        $this->transport->reset();
    }

    public function testTheCapabilityAndTheSwitchAreInTheSession(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertContains(Capability::REACTIONS, Capability::SUPPORTED);
        self::assertSame(['sendReactions' => false], $session['capabilities'][Capability::REACTIONS]);
    }

    /** A reaction names its target; the target carries the chip. */
    public function testGetDrawsReactionsOnTheirEmail(): void
    {
        [$target, $reaction] = $this->conversation();

        $emails = $this->emails([$target, $reaction], ['reaction', 'reactionTo', 'reactions', 'canReact']);

        self::assertNull($emails[$target->id]['reaction']);
        self::assertNull($emails[$target->id]['reactionTo']);
        self::assertSame([['emoji' => '👍', 'count' => 1, 'people' => ['Elena'], 'mine' => false]], $emails[$target->id]['reactions']);
        self::assertFalse($emails[$target->id]['canReact'], 'sending is off by default');

        self::assertSame('👍', $emails[$reaction->id]['reaction']);
        self::assertSame((string) $target->id, $emails[$reaction->id]['reactionTo']);
    }

    /** Nothing new in a get that did not ask: installed apps read every Email. */
    public function testNothingAppearsUnlessAskedFor(): void
    {
        [$target] = $this->conversation();

        $emails = $this->emails([$target], ['subject']);

        self::assertArrayNotHasKey('reactions', $emails[$target->id]);
        self::assertArrayNotHasKey('canReact', $emails[$target->id]);
    }

    public function testReactRefusesWhileTheSettingIsOff(): void
    {
        [$target] = $this->conversation();

        try {
            $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => '❤️'], $this->context());
            self::fail('a reaction was sent with the setting off');
        } catch (MethodException $e) {
            self::assertSame('forbidden', $e->errorType);
            self::assertSame('settingOff', $e->extra['reason']);
        }
    }

    public function testReactSendsAndTheChipIsMine(): void
    {
        [$target] = $this->conversation();
        $this->user->sendReactions = true;
        $this->em->flush();

        $answer = $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => '❤️'], $this->context());

        self::assertSame($this->accountId(), $answer['accountId']);

        $sent = array_filter(
            $this->transport->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof SendMessageMessage
                && (string) $envelope->getMessage()->messageId === $answer['emailId'],
        );
        self::assertCount(1, $sent);

        $this->em->refresh($target->thread);
        $emails = $this->emails([$target], ['reactions', 'canReact']);
        $mine   = array_values(array_filter($emails[$target->id]['reactions'], static fn (array $chip): bool => $chip['mine']));

        self::assertSame('❤️', $mine[0]['emoji'] ?? null);
        self::assertTrue($emails[$target->id]['canReact']);
    }

    /**
     * Held like a written mail, and the answer says for how long Undo may be
     * offered (#1155): the apps offer what the server will honour.
     */
    public function testReactHoldsTheSendAndSaysForHowLongItCanBeUndone(): void
    {
        [$target] = $this->conversation();
        $this->user->sendReactions = true;
        $this->em->flush();

        $answer = $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => '❤️'], $this->context());

        // The ten seconds everybody has until they choose (#1228), with Undo
        // ending two seconds before the send.
        self::assertSame(8_000, $answer['undoWindow']);

        $envelope = $this->sendFor($answer['emailId']);
        self::assertSame(10_000, $envelope?->last(DelayStamp::class)?->getDelay());
    }

    /**
     * The person's undo send time holds a reaction too (#1228), and with it
     * Off the reaction goes at once and the answer offers no Undo.
     */
    public function testReactFollowsTheUndoSendSetting(): void
    {
        [$target] = $this->conversation();
        $this->user->sendReactions   = true;
        $this->user->undoSendSeconds = 30;
        $this->em->flush();

        $answer = $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => '❤️'], $this->context());

        self::assertSame(28_000, $answer['undoWindow']);
        self::assertSame(30_000, $this->sendFor($answer['emailId'])?->last(DelayStamp::class)?->getDelay());

        $this->user->undoSendSeconds = 0;
        $this->em->flush();

        $answer = $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => '🎉'], $this->context());

        self::assertSame(0, $answer['undoWindow'], 'nothing to undo');

        $envelope = $this->sendFor($answer['emailId']);
        self::assertNotNull($envelope, 'sent all the same');
        self::assertNull($envelope->last(DelayStamp::class), 'and not held');
    }

    /** Taken back in time: the reaction is gone, and so is the chip it made. */
    public function testUnreactTakesTheReactionBack(): void
    {
        [$target] = $this->conversation();
        $this->user->sendReactions = true;
        $this->em->flush();

        $sent = $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => '❤️'], $this->context());
        $id   = (int) $sent['emailId'];

        $answer = $this->unreact->handle(['accountId' => $this->accountId(), 'emailId' => $sent['emailId']], $this->context());

        self::assertSame($sent['emailId'], $answer['emailId']);
        $this->em->clear();
        self::assertNull($this->em->find(Message::class, $id), 'the reaction is erased');

        $target = $this->em->find(Message::class, $target->id);
        self::assertNotNull($target);
        $emails = $this->emails([$target], ['reactions']);
        self::assertSame([], array_values(array_filter($emails[$target->id]['reactions'], static fn (array $chip): bool => $chip['mine'])));
    }

    /** Too late: it has left, nothing changes, and the answer says so. */
    public function testUnreactAfterTheSendIsTooLate(): void
    {
        [$target] = $this->conversation();
        $this->user->sendReactions = true;
        $this->em->flush();

        $sent     = $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => '❤️'], $this->context());
        $reaction = $this->em->find(Message::class, (int) $sent['emailId']);
        self::assertNotNull($reaction);
        $reaction->sentAt = new DateTimeImmutable();
        $this->em->flush();

        try {
            $this->unreact->handle(['accountId' => $this->accountId(), 'emailId' => $sent['emailId']], $this->context());
            self::fail('a sent reaction was taken back');
        } catch (MethodException $e) {
            self::assertSame('cannotUnsend', $e->errorType);
        }

        self::assertNotNull($this->em->find(Message::class, (int) $sent['emailId']));
    }

    /** Somebody else's reaction is theirs to keep. */
    public function testUnreactRefusesAReactionTheUserDidNotSend(): void
    {
        [, $reaction] = $this->conversation();

        try {
            $this->unreact->handle(['accountId' => $this->accountId(), 'emailId' => (string) $reaction->id], $this->context());
            self::fail('another person\'s reaction was taken back');
        } catch (MethodException $e) {
            self::assertSame('invalidArguments', $e->errorType);
        }

        self::assertNotNull($this->em->find(Message::class, $reaction->id));
    }

    public function testReactRefusesWhatIsNotOneEmoji(): void
    {
        [$target] = $this->conversation();
        $this->user->sendReactions = true;

        $this->expectException(MethodException::class);
        $this->expectExceptionMessageIsOrContains('exactly one emoji');

        $this->react->handle(['accountId' => $this->accountId(), 'emailId' => (string) $target->id, 'emoji' => 'yes'], $this->context());
    }

    private function sendFor(string $emailId): ?Envelope
    {
        foreach ($this->transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof SendMessageMessage && (string) $message->messageId === $emailId) {
                return $envelope;
            }
        }

        return null;
    }

    /** @return array{Message, Message} */
    private function conversation(): array
    {
        $target = $this->receivedMessage();
        $target->toAddresses = [['name' => null, 'address' => (string) $this->account->email]];

        $reaction = $this->receivedMessage();
        $reaction->fromAddress = 'elena@example.test';
        $reaction->fromName    = 'Elena';
        $reaction->reaction    = '👍';
        $reaction->inReplyTo   = [(string) $target->messageId];
        $reaction->toAddresses = [['name' => null, 'address' => (string) $this->account->email]];

        // Into the target's conversation: each fixture comes with its own.
        $reaction->thread?->messages->removeElement($reaction);
        $target->thread?->addMessage($reaction);
        $this->em->flush();

        return [$target, $reaction];
    }

    /**
     * @param list<Message> $messages
     * @param list<string>  $properties
     *
     * @return array<int, array<string, mixed>>
     */
    private function emails(array $messages, array $properties): array
    {
        $result = $this->get->handle(
            ['accountId' => $this->accountId(), 'ids' => array_map(static fn (Message $m): string => (string) $m->id, $messages), 'properties' => $properties],
            $this->context(),
        );

        $byId = [];

        foreach ($result['list'] as $email) {
            $byId[(int) $email['id']] = $email;
        }

        return $byId;
    }
}
