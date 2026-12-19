<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Domain\Enum\Account\AuthType;
use App\Entity\Mail\Account;
use App\Service\OAuth\OAuthProviderFactory;
use App\Service\OAuth\OAuthTokenManager;
use App\Service\OAuth\OrganisationTokens;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * A token the provider has refused is replaced, though its expiry says it is
 * fine (#843): every later request would have carried the same dead token.
 */
final class OAuthTokenManagerRejectedTokenTest extends TestCase
{
    public function testARefusedTokenIsRefreshedBeforeItsExpiry(): void
    {
        $account = $this->account('refused');
        $tokens  = $this->manager($this->createStub(EntityManagerInterface::class), 'old-refresh');

        self::assertSame('refused', $tokens->getValidAccessToken($account));
        self::assertSame('refreshed', $tokens->replaceRejectedToken($account, 'refused'));
        self::assertSame('refreshed', $account->oauthAccessToken);
    }

    /** The user reconnected, or another worker refreshed, while the job was running. */
    public function testATokenReplacedMeanwhileIsUsedInsteadOfRefreshingWithTheOldOne(): void
    {
        $account = $this->account('refused');
        $em      = $this->rereading('reconnected', 'new-refresh');

        self::assertSame('reconnected', $this->manager($em, null)->replaceRejectedToken($account, 'refused'));
        self::assertNull($account->oauthLastRefreshError);
    }

    public function testTheRefreshUsesTheRefreshTokenAsItIsNow(): void
    {
        $account = $this->account('refused');
        $em      = $this->rereading('refused', 'new-refresh');

        self::assertSame('refreshed', $this->manager($em, 'new-refresh')->replaceRejectedToken($account, 'refused'));
    }

    /** An entity manager whose row says this. */
    private function rereading(string $accessToken, string $refreshToken): EntityManagerInterface
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('contains')->willReturn(true);
        $em->method('refresh')->willReturnCallback(static function (Account $account) use ($accessToken, $refreshToken): void {
            $account->oauthAccessToken  = $accessToken;
            $account->oauthRefreshToken = $refreshToken;
        });

        return $em;
    }

    /** @param string|null $expected the refresh token it must be refreshed with; null for not at all */
    private function manager(EntityManagerInterface $em, ?string $expected): OAuthTokenManager
    {
        $provider = $this->createStub(AbstractProvider::class);
        $provider->method('getAccessToken')->willReturnCallback(static function (mixed $grant, array $options) use ($expected): AccessToken {
            self::assertSame($expected, $options['refresh_token']);

            return new AccessToken(['access_token' => 'refreshed', 'expires' => time() + 3600]);
        });

        $factory = $this->createStub(OAuthProviderFactory::class);
        $factory->method('create')->willReturn($provider);

        return new OAuthTokenManager($factory, $em, new OrganisationTokens(new MockHttpClient()));
    }

    private function account(string $token): Account
    {
        $account                    = new Account();
        $account->authType          = AuthType::OAuth2->value;
        $account->oauthProvider     = 'google';
        $account->oauthAccessToken  = $token;
        $account->oauthRefreshToken = 'old-refresh';
        $account->oauthTokenExpiry  = new DateTimeImmutable('+1 hour');

        return $account;
    }
}
