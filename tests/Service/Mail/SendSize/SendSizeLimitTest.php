<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\SendSize;

use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\Account;
use App\Infrastructure\JmapClient\JmapClient;
use App\Infrastructure\Messaging\Message\RefreshSendSizeLimitMessage;
use App\Service\Mail\GmailSmtpDelivery;
use App\Service\Mail\GraphApiSender;
use App\Service\Mail\OutlookSmtpDelivery;
use App\Service\Mail\SendSize\SendSizeLimit;
use App\Service\Mail\SendSize\SmtpSizeProbe;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Where each account's send limit comes from (#1205), and when it is asked.
 *
 * Pinned: the SMTP server each way out really uses is the one asked — the
 * account's own, Gmail's for Gmail, Outlook's for Outlook over SMTP — Graph's
 * 4 MB stands without asking anyone, the answer is kept with when it was
 * had, and it is asked again only once it is a week old.
 */
final class SendSizeLimitTest extends TestCase
{
    /** @var list<array{string, int, ?string}> */
    private array $probed = [];

    /** @var list<object> */
    private array $dispatched = [];

    public function testAPasswordAccountAsksItsOwnSmtpServerAndKeepsTheAnswer(): void
    {
        $account                 = $this->account();
        $account->smtpHost       = 'smtp.example.test';
        $account->smtpPort       = 465;
        $account->smtpEncryption = 'ssl';

        self::assertSame(20_000_000, $this->limits(20_000_000)->refresh($account));
        self::assertSame([['smtp.example.test', 465, 'ssl']], $this->probed);
        self::assertSame(20_000_000, $account->sendSizeLimit);
        self::assertNotNull($account->sendSizeCheckedAt);
        self::assertSame(20_000_000, $this->limits(null)->limitFor($account), 'read from the account, nothing asked');
    }

    public function testGmailAsksGmailsSmtpServer(): void
    {
        $account                = $this->account();
        $account->authType      = 'oauth2';
        $account->oauthProvider = MailProvider::Google->value;

        $this->limits(35_882_577)->refresh($account);

        self::assertSame([[GmailSmtpDelivery::HOST, GmailSmtpDelivery::PORT, 'ssl']], $this->probed);
    }

    public function testOutlookOverGraphIsHeldToGraphsFourMegabytesWithoutAsking(): void
    {
        $account = $this->microsoft();

        $limits = $this->limits(null);
        $limits->refreshIfStale($account);

        self::assertSame(GraphApiSender::MAX_MIME_BYTES, $limits->limitFor($account));
        self::assertSame([], $this->dispatched, 'nothing to ask');
    }

    public function testOutlookOverSmtpAsksOutlooksSmtpServer(): void
    {
        $account                       = $this->microsoft();
        $account->sendsOverOutlookSmtp = true;

        $limits = $this->limits(36_700_160);
        $limits->refresh($account);

        self::assertSame([[OutlookSmtpDelivery::HOST, OutlookSmtpDelivery::PORT, 'tls']], $this->probed);
        self::assertSame(36_700_160, $limits->limitFor($account));
    }

    public function testAnAnswerIsAskedForWhenMissingAndAgainOnlyOnceAWeekOld(): void
    {
        $account = $this->account();
        $limits  = $this->limits(null);

        $limits->refreshIfStale($account);
        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(RefreshSendSizeLimitMessage::class, $this->dispatched[0]);

        $account->sendSizeCheckedAt = new DateTimeImmutable('-6 days');
        $limits->refreshIfStale($account);
        self::assertCount(1, $this->dispatched, 'six days old: kept');

        $account->sendSizeCheckedAt = new DateTimeImmutable('-8 days');
        $limits->refreshIfStale($account);
        self::assertCount(2, $this->dispatched, 'eight days old: asked again');
    }

    private function limits(?int $answer): SendSizeLimit
    {
        $probe = $this->createStub(SmtpSizeProbe::class);
        $probe->method('probe')->willReturnCallback(function (string $host, int $port, ?string $encryption) use ($answer): ?int {
            $this->probed[] = [$host, $port, $encryption];

            return $answer;
        });

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        return new SendSizeLimit(
            $probe,
            new \ReflectionClass(JmapClient::class)->newInstanceWithoutConstructor(),
            $this->createStub(EntityManagerInterface::class),
            $bus,
            new NullLogger(),
        );
    }

    private function account(): Account
    {
        $account           = new Account();
        $account->email    = 'me@example.test';
        $account->authType = 'password';

        new ReflectionProperty(Account::class, 'id')->setValue($account, 42);

        return $account;
    }

    private function microsoft(): Account
    {
        $account                = $this->account();
        $account->authType      = 'oauth2';
        $account->oauthProvider = MailProvider::Microsoft->value;

        return $account;
    }
}
