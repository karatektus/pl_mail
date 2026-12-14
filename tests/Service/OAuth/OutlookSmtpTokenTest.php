<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Domain\Enum\Account\MailProvider;
use App\Domain\Exception\OAuthGrantRevokedException;
use App\Domain\Exception\OutlookSmtpGrantMissing;
use App\Entity\Mail\Account;
use App\Service\OAuth\OAuthProviderFactory;
use App\Service\OAuth\OutlookSmtpToken;
use DateTimeImmutable;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\TestCase;

/**
 * The outlook.office.com token an SMTP send signs in with (#1067): asked for
 * with the account's own refresh token and a scope naming SMTP.Send alone,
 * never written over the Graph token, and a missing consent told apart from a
 * dead grant.
 */
final class OutlookSmtpTokenTest extends TestCase
{
    public function testItAsksForSmtpSendWithTheAccountsRefreshTokenAndLeavesTheGraphTokenAlone(): void
    {
        $account = $this->account();
        $expiry  = $account->oauthTokenExpiry;

        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::once())
            ->method('getAccessToken')
            ->with('refresh_token', [
                'refresh_token' => 'the-refresh-token',
                'scope'         => 'offline_access https://outlook.office.com/SMTP.Send',
            ])
            ->willReturn(new AccessToken(['access_token' => 'smtp-token', 'refresh_token' => 'another-refresh-token']));

        self::assertSame('smtp-token', $this->tokens($provider)->accessToken($account));
        self::assertSame('graph-token', $account->oauthAccessToken);
        self::assertSame('the-refresh-token', $account->oauthRefreshToken, 'OAuthTokenManager stays the one writer');
        self::assertSame($expiry, $account->oauthTokenExpiry);
    }

    public function testConsentNotGivenIsNotADeadGrant(): void
    {
        // What Microsoft answers when SMTP.Send was never agreed to: invalid_grant
        // around AADSTS65001, which OAuthGrantRevokedException alone would read
        // as a revoked sign-in and put a red card on a healthy account.
        $refusal = new IdentityProviderException('invalid_grant', 400, [
            'error'             => 'invalid_grant',
            'error_description' => "AADSTS65001: The user or administrator has not consented to use the application with ID '…'.",
        ]);

        $this->expectException(OutlookSmtpGrantMissing::class);

        $this->tokens($this->refusing($refusal))->accessToken($this->account());
    }

    public function testARevokedGrantIsStillOne(): void
    {
        $refusal = new IdentityProviderException('invalid_grant', 400, [
            'error'             => 'invalid_grant',
            'error_description' => 'AADSTS70008: The provided authorization code or refresh token has expired.',
        ]);

        $this->expectException(OAuthGrantRevokedException::class);

        $this->tokens($this->refusing($refusal))->accessToken($this->account());
    }

    public function testNoRefreshTokenMeansSigningInAgain(): void
    {
        $account = $this->account();
        $account->oauthRefreshToken = null;

        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::never())->method('getAccessToken');

        $this->expectException(OAuthGrantRevokedException::class);

        $this->tokens($provider)->accessToken($account);
    }

    private function refusing(IdentityProviderException $refusal): AbstractProvider
    {
        $provider = $this->createStub(AbstractProvider::class);
        $provider->method('getAccessToken')->willThrowException($refusal);

        return $provider;
    }

    private function tokens(AbstractProvider $provider): OutlookSmtpToken
    {
        $factory = $this->createStub(OAuthProviderFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (MailProvider $asked): AbstractProvider => MailProvider::Microsoft === $asked ? $provider : throw new \LogicException('not Microsoft'),
        );

        return new OutlookSmtpToken($factory);
    }

    private function account(): Account
    {
        $account                    = new Account();
        $account->authType          = 'oauth2';
        $account->oauthProvider     = 'microsoft';
        $account->oauthAccessToken  = 'graph-token';
        $account->oauthRefreshToken = 'the-refresh-token';
        $account->oauthTokenExpiry  = new DateTimeImmutable('+1 hour');

        return $account;
    }
}
