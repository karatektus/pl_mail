<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Mail\SendFailure;
use App\Domain\Exception\OutlookSmtpGrantMissing;
use App\Domain\Exception\SendRefusedException;
use App\Entity\Mail\Account;
use App\Service\Mail\GraphApiClient;
use App\Service\Mail\GraphApiSender;
use App\Service\Mail\OutlookSmtpDelivery;
use App\Service\Mail\SmtpDsnFactory;
use App\Service\Mail\SmtpMailSender;
use App\Service\OAuth\OAuthTokenManager;
use App\Service\OAuth\OutlookSmtpToken;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

/**
 * "Send over SMTP" for a Microsoft account (#1067): Outlook's submission
 * server on 587 with STARTTLS, signed in over XOAUTH2 with an
 * outlook.office.com token, and chosen by the account's switch — Graph
 * otherwise.
 *
 * Read off the transport rather than tried against a server, as
 * GmailSmtpDeliveryTest does and for the same reasons.
 */
final class OutlookSmtpDeliveryTest extends TestCase
{
    public function testItConnectsToOutlookWithStarttlsAsTheLinkedAddress(): void
    {
        $transport = $this->delivery()->transport($this->account());
        $stream    = $transport->getStream();

        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('smtp-mail.outlook.com', $stream->getHost());
        self::assertSame(587, $stream->getPort());
        self::assertFalse($stream->isTLS(), 'STARTTLS on 587, not TLS from the first byte');
        self::assertSame('someone@outlook.com', $transport->getUsername());
        self::assertSame('smtp-token', $transport->getPassword(), 'the outlook.office.com token, not the Graph one');
    }

    public function testItSignsInWithXoauth2Only(): void
    {
        $transport      = $this->delivery()->transport($this->account());
        $authenticators = new \ReflectionProperty($transport, 'authenticators')->getValue($transport);

        self::assertIsArray($authenticators);
        self::assertCount(1, $authenticators);
        self::assertInstanceOf(XOAuth2Authenticator::class, $authenticators[0]);
    }

    public function testAMissingGrantIsARefusalThatSaysWhatToDo(): void
    {
        $tokens = $this->createStub(OutlookSmtpToken::class);
        $tokens->method('accessToken')->willThrowException(new OutlookSmtpGrantMissing(7));

        $delivery = new OutlookSmtpDelivery($tokens, new SmtpMailSender(new SmtpDsnFactory()));

        try {
            $delivery->deliver($this->email(), $this->account());
            self::fail('no token, no send');
        } catch (SendRefusedException $e) {
            self::assertSame(SendFailure::Refused, $e->failure());
            self::assertStringContainsString('Send over SMTP', $e->getMessage());
        }
    }

    public function testTheSwitchSendsOverSmtpAndNeverAsksGraph(): void
    {
        $account = $this->account();
        $account->sendsOverOutlookSmtp = true;

        $smtp = $this->createMock(OutlookSmtpDelivery::class);
        $smtp->expects(self::once())->method('deliver')->with(self::isInstanceOf(Email::class), $account);

        // An empty MockHttpClient throws on the first request it is given.
        self::assertNull($this->graphSender($smtp)->deliver($this->email(), $account));
    }

    public function testGraphIsTheDefault(): void
    {
        $account = $this->account();

        self::assertFalse($account->sendsOverOutlookSmtp, 'off unless switched on');

        $smtp = $this->createMock(OutlookSmtpDelivery::class);
        $smtp->expects(self::never())->method('deliver');

        $this->expectException(\Throwable::class);

        $this->graphSender($smtp)->deliver($this->email(), $account);
    }

    public function testTheSwitchIsOnlyEverOnForAMicrosoftAccount(): void
    {
        $account = $this->account();
        $account->oauthProvider        = 'google';
        $account->sendsOverOutlookSmtp = true;

        self::assertFalse($account->sendsOverOutlookSmtp);
    }

    private function graphSender(OutlookSmtpDelivery $smtp): GraphApiSender
    {
        $tokens = $this->createStub(OAuthTokenManager::class);
        $tokens->method('getValidAccessToken')->willReturn('graph-token');

        return new GraphApiSender(new GraphApiClient(new MockHttpClient([]), $tokens), new NullLogger(), $smtp);
    }

    private function delivery(): OutlookSmtpDelivery
    {
        $tokens = $this->createStub(OutlookSmtpToken::class);
        $tokens->method('accessToken')->willReturn('smtp-token');

        return new OutlookSmtpDelivery($tokens, new SmtpMailSender(new SmtpDsnFactory()));
    }

    private function account(): Account
    {
        $account                = new Account();
        $account->username      = 'someone@outlook.com';
        $account->authType      = 'oauth2';
        $account->oauthProvider = 'microsoft';

        return $account;
    }

    private function email(): Email
    {
        return new Email()->from('someone@outlook.com')->to('friend@example.test')->subject('Hi')->text('Hello');
    }
}
