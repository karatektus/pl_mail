<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\OrganisationSignIn;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Access tokens from an organisation sign-in (#1083): nobody signs in, and
 * nothing is refreshed — each token is asked for afresh with the stored
 * credentials when the last one runs out.
 *
 * Microsoft: the client-credentials grant against the tenant, for Graph's
 * `.default` scope, which is every application permission the tenant's
 * administrator consented to.
 *
 * Google: a JWT the service account signs (RS256) naming the mailbox as its
 * subject — domain-wide delegation — exchanged at the key's token URI. Signed
 * with openssl here rather than with a library, since this is the whole of it.
 */
class OrganisationTokens
{
    public const string GOOGLE_MAIL_SCOPE = 'https://mail.google.com/';

    /** @var list<string> */
    public const array GOOGLE_COLLECTION_SCOPES = [
        'https://www.googleapis.com/auth/calendar',
        'https://www.googleapis.com/auth/contacts',
    ];

    public const string MICROSOFT_SCOPE = 'https://graph.microsoft.com/.default';

    private const int LIFETIME_SECONDS = 3600;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * A token for the mailbox at $address.
     *
     * @throws OrganisationSignInRefused the provider turned the credentials down
     * @throws ExceptionInterface        the provider could not be reached; worth another try
     */
    public function token(OrganisationSignIn $signIn, string $address): OrganisationToken
    {
        return match ($signIn->provider) {
            MailProvider::Microsoft => $this->microsoft($signIn),
            MailProvider::Google    => $this->google($signIn, $address),
        };
    }

    /**
     * The application permissions an app-only Microsoft token carries, from
     * its `roles` claim, spelled as the delegated scopes plMail checks for:
     * `.default` names none of them, so without this every permission would
     * read as missing (#1085). An unreadable token reads as no roles.
     *
     * @return list<string>
     */
    public static function microsoftRoles(string $accessToken): array
    {
        $parts = explode('.', $accessToken);

        if (3 !== count($parts)) {
            return [];
        }

        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), false), true);
        $roles  = is_array($claims) && is_array($claims['roles'] ?? null) ? $claims['roles'] : [];

        return array_values(array_map(
            static fn (string $role): string => 'https://graph.microsoft.com/' . $role,
            array_filter($roles, static fn (mixed $role): bool => is_string($role) && 1 === preg_match('/^[A-Za-z.]+$/', $role)),
        ));
    }

    /** @return list<string> */
    public static function scopesOf(OrganisationSignIn $signIn): array
    {
        if (MailProvider::Microsoft === $signIn->provider) {
            return [self::MICROSOFT_SCOPE];
        }

        return true === $signIn->collections
            ? [self::GOOGLE_MAIL_SCOPE, ...self::GOOGLE_COLLECTION_SCOPES]
            : [self::GOOGLE_MAIL_SCOPE];
    }

    private function microsoft(OrganisationSignIn $signIn): OrganisationToken
    {
        $tenant = trim((string) $signIn->tenant);

        if ('' === $tenant || 1 !== preg_match('/^[A-Za-z0-9.-]+$/', $tenant)) {
            throw new OrganisationSignInRefused('invalid_request', 'The tenant is missing or not a tenant ID or domain.');
        }

        $token = $this->exchange(sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/token', $tenant), [
            'grant_type'    => 'client_credentials',
            'client_id'     => $signIn->clientId,
            'client_secret' => $signIn->secret,
            'scope'         => self::MICROSOFT_SCOPE,
        ]);

        return new OrganisationToken($token->accessToken, $token->expiresAt, self::microsoftRoles($token->accessToken));
    }

    private function google(OrganisationSignIn $signIn, string $address): OrganisationToken
    {
        $key = OrganisationSignIn::parseGoogleKey($signIn->secret);

        if (null === $key) {
            throw new OrganisationSignInRefused('invalid_request', 'The stored service account key is not a service account JSON key.');
        }

        $now       = time();
        $assertion = self::jwt([
            'iss'   => $key['clientEmail'],
            'sub'   => $address,
            'scope' => implode(' ', self::scopesOf($signIn)),
            'aud'   => $key['tokenUri'],
            'iat'   => $now,
            'exp'   => $now + self::LIFETIME_SECONDS,
        ], $key['privateKey']);

        $token = $this->exchange($key['tokenUri'], [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $assertion,
        ]);

        return new OrganisationToken($token->accessToken, $token->expiresAt, self::scopesOf($signIn));
    }

    /**
     * @param array<string, int|string> $claims
     */
    public static function jwt(array $claims, #[SensitiveParameter] string $privateKey): string
    {
        $encode  = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $payload = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES));

        $key = openssl_pkey_get_private($privateKey);

        if (false === $key || false === openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new OrganisationSignInRefused('invalid_request', 'The service account key could not sign.');
        }

        return $payload . '.' . $encode((string) $signature);
    }

    /**
     * @param array<string, string> $form
     */
    private function exchange(string $url, #[SensitiveParameter] array $form): OrganisationToken
    {
        $response = $this->httpClient->request('POST', $url, ['body' => $form, 'timeout' => 10]);
        $status   = $response->getStatusCode();
        $body     = $response->toArray(false);

        $token = $body['access_token'] ?? null;

        if (200 === $status && is_string($token) && '' !== $token) {
            $expiresIn = $body['expires_in'] ?? self::LIFETIME_SECONDS;

            return new OrganisationToken($token, new \DateTimeImmutable(sprintf('+%d seconds', max(60, (int) $expiresIn))));
        }

        $error       = is_string($body['error'] ?? null) ? $body['error'] : 'http_' . $status;
        $description = is_string($body['error_description'] ?? null) ? $body['error_description'] : '';

        if ($status >= 500 || 429 === $status) {
            throw new OrganisationSignInUnavailable(sprintf('The provider answered %d: %s', $status, $error));
        }

        throw new OrganisationSignInRefused($error, '' !== $description ? $description : $error);
    }

}
