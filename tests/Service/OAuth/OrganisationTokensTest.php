<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Exception\OAuthGrantRevokedException;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Service\OAuth\OAuthProviderFactory;
use App\Service\OAuth\OAuthTokenManager;
use App\Service\OAuth\OrganisationSignInRefused;
use App\Service\OAuth\OrganisationSignInUnavailable;
use App\Service\OAuth\OrganisationTokens;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tokens from an organisation sign-in (#1083): the client-credentials grant
 * for Microsoft, a delegated service-account JWT for Google, and an account
 * tied to one never needing a refresh token.
 */
final class OrganisationTokensTest extends TestCase
{
    public function testMicrosoftAsksForGraphWithTheClientCredentials(): void
    {
        $seen   = [];
        $tokens = new OrganisationTokens(new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = [$method, $url, $options['body']];

            return new MockResponse((string) json_encode(['access_token' => 'graph-token', 'expires_in' => 3599]));
        }));

        $token = $tokens->token($this->microsoft(), 'support@contoso.com');

        self::assertSame('graph-token', $token->accessToken);
        self::assertGreaterThan(new \DateTimeImmutable('+3500 seconds'), $token->expiresAt);
        self::assertSame(['POST', 'https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token'], [$seen[0], $seen[1]]);
        parse_str((string) $seen[2], $form);
        self::assertSame(['grant_type' => 'client_credentials', 'client_id' => 'app-id', 'client_secret' => 's3cret', 'scope' => 'https://graph.microsoft.com/.default'], $form);
    }

    public function testGoogleSignsAJwtForTheMailbox(): void
    {
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($private);
        openssl_pkey_export($private, $pem);
        $public = openssl_pkey_get_details($private)['key'];

        $signIn              = new OrganisationSignIn(MailProvider::Google, 'Workspace');
        $signIn->secret      = (string) json_encode(['type' => 'service_account', 'client_email' => 'plmail@project.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']);
        $signIn->collections = true;

        $seen   = [];
        $tokens = new OrganisationTokens(new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = [$url, $options['body']];

            return new MockResponse((string) json_encode(['access_token' => 'google-token', 'expires_in' => 3600]));
        }));

        self::assertSame('google-token', $tokens->token($signIn, 'support@example.com')->accessToken);
        self::assertSame('https://oauth2.googleapis.com/token', $seen[0]);

        parse_str((string) $seen[1], $form);
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);

        [$header, $claims, $signature] = explode('.', (string) $form['assertion']);
        $decode = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true);
        self::assertSame(1, openssl_verify($header . '.' . $claims, $decode($signature . str_repeat('=', (4 - strlen($signature) % 4) % 4)), $public, OPENSSL_ALGO_SHA256));

        $payload = json_decode($decode($claims . str_repeat('=', (4 - strlen($claims) % 4) % 4)), true);
        self::assertSame('plmail@project.iam.gserviceaccount.com', $payload['iss']);
        self::assertSame('support@example.com', $payload['sub'], 'acts as the mailbox');
        self::assertSame('https://mail.google.com/ https://www.googleapis.com/auth/calendar https://www.googleapis.com/auth/contacts', $payload['scope']);
        self::assertSame(3600, $payload['exp'] - $payload['iat']);
    }

    public function testARefusalAndAnOutageAreToldApart(): void
    {
        $refusing = new OrganisationTokens(new MockHttpClient(new MockResponse((string) json_encode(['error' => 'invalid_client', 'error_description' => 'AADSTS7000215: Invalid client secret.']), ['http_code' => 401])));

        try {
            $refusing->token($this->microsoft(), 'a@b.c');
            self::fail('refused');
        } catch (OrganisationSignInRefused $e) {
            self::assertSame(['invalid_client', 'AADSTS7000215: Invalid client secret.'], [$e->error, $e->getMessage()]);
        }

        $this->expectException(OrganisationSignInUnavailable::class);
        new OrganisationTokens(new MockHttpClient(new MockResponse('{}', ['http_code' => 503])))->token($this->microsoft(), 'a@b.c');
    }

    public function testAnAccountOnASignInTakesItsTokenFromThereWithoutARefreshToken(): void
    {
        $account                     = new Account();
        $account->authType           = AuthType::OAuth2->value;
        $account->oauthProvider      = 'microsoft';
        $account->username           = 'support@contoso.com';
        $account->organisationSignIn = $this->microsoft();

        $manager = new OAuthTokenManager(
            $this->createStub(OAuthProviderFactory::class),
            $this->createStub(EntityManagerInterface::class),
            new OrganisationTokens(new MockHttpClient(new MockResponse((string) json_encode(['access_token' => 'graph-token', 'expires_in' => 3600])))),
        );

        self::assertSame('graph-token', $manager->getValidAccessToken($account));
        self::assertSame('https://graph.microsoft.com/.default', $account->oauthGrantedScopes);
        self::assertNull($account->oauthLastRefreshError);
    }

    public function testARefusedSignInIsRecordedOnTheAccountAndNotRetried(): void
    {
        $account                     = new Account();
        $account->authType           = AuthType::OAuth2->value;
        $account->oauthProvider      = 'microsoft';
        $account->username           = 'support@contoso.com';
        $account->organisationSignIn = $this->microsoft();

        $manager = new OAuthTokenManager(
            $this->createStub(OAuthProviderFactory::class),
            $this->createStub(EntityManagerInterface::class),
            new OrganisationTokens(new MockHttpClient(new MockResponse((string) json_encode(['error' => 'unauthorized_client', 'error_description' => 'No consent']), ['http_code' => 400]))),
        );

        try {
            $manager->getValidAccessToken($account);
            self::fail('refused');
        } catch (OAuthGrantRevokedException) {
        }

        self::assertSame('unauthorized_client: No consent', $account->oauthLastRefreshError);
    }

    public function testAGoogleKeyIsRecognised(): void
    {
        self::assertNull(OrganisationSignIn::parseGoogleKey('{"type":"authorized_user"}'));
        self::assertNull(OrganisationSignIn::parseGoogleKey('not json'));
        self::assertSame(
            ['clientEmail' => 'a@b.iam.gserviceaccount.com', 'privateKey' => "-----BEGIN PRIVATE KEY-----\nx", 'tokenUri' => 'https://oauth2.googleapis.com/token'],
            OrganisationSignIn::parseGoogleKey((string) json_encode(['type' => 'service_account', 'client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => "-----BEGIN PRIVATE KEY-----\nx"])),
        );
    }

    private function microsoft(): OrganisationSignIn
    {
        $signIn           = new OrganisationSignIn(MailProvider::Microsoft, 'Contoso');
        $signIn->tenant   = 'contoso.onmicrosoft.com';
        $signIn->clientId = 'app-id';
        $signIn->secret   = 's3cret';

        return $signIn;
    }
}
