<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Domain\Enum\Account\MailProvider;
use App\Domain\Exception\OAuthGrantRevokedException;
use App\Domain\Exception\OutlookSmtpGrantMissing;
use App\Entity\Mail\Account;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;

/**
 * An access token for Outlook's SMTP submission, for a Microsoft account that
 * sends over SMTP (#1067).
 *
 * Microsoft issues a token for ONE resource at a time. The account's stored
 * token is for Microsoft Graph, and smtp-mail.outlook.com does not take it: it
 * wants a token for outlook.office.com. A Microsoft refresh token is not bound
 * to a resource, though — it is good for whatever the account has consented
 * to — so the SMTP token is asked for with the account's own refresh token and
 * a scope naming the other resource. Nothing about the Graph token changes:
 * the stored access token, its expiry and the recorded scopes stay as they
 * are, because writing an outlook.office.com token over them would break every
 * Graph call until the next refresh.
 *
 * Not kept between sends. A send is rare next to a sync, one token request
 * more is cheap, and keeping it would mean a second stored secret with its
 * own expiry to get wrong.
 *
 * A refresh token that comes back is not stored either. Microsoft does not
 * invalidate the one it was asked with, and OAuthTokenManager remains the one
 * place that writes an account's tokens.
 */
class OutlookSmtpToken
{
    /** The permission, on the Exchange Online resource rather than on Graph. */
    public const string SCOPE = 'https://outlook.office.com/SMTP.Send';

    /**
     * What Microsoft says when the account has not consented to the scope it
     * asks for: AADSTS65001 (consent_required, sent as invalid_grant), 70000
     * (the scope is unauthorised or expired) and 70011 (invalid_scope). Checked
     * before OAuthGrantRevokedException::isTerminal(), which would read the
     * invalid_grant around 65001 as a dead grant.
     */
    private const array CONSENT_CODES = ['aadsts65001', 'aadsts70000', 'aadsts70011', 'consent_required', 'invalid_scope'];

    public function __construct(
        private readonly OAuthProviderFactory $providerFactory,
    ) {}

    /**
     * @throws OutlookSmtpGrantMissing   the account has not allowed SMTP.Send
     * @throws OAuthGrantRevokedException the grant itself is gone; the account needs a new sign-in
     */
    public function accessToken(Account $account): string
    {
        $refreshToken = $account->oauthRefreshToken;

        if (null === $refreshToken || '' === $refreshToken) {
            throw new OAuthGrantRevokedException(sprintf(
                'Account %d has no refresh token; the account must be reconnected.',
                $account->id,
            ));
        }

        $provider = $this->providerFactory->create(MailProvider::Microsoft);

        try {
            $token = $provider->getAccessToken('refresh_token', [
                'refresh_token' => $refreshToken,
                'scope'         => 'offline_access ' . self::SCOPE,
            ]);
        } catch (IdentityProviderException $e) {
            if (true === self::isConsentMissing($e)) {
                throw new OutlookSmtpGrantMissing((int) $account->id, $e);
            }

            if (true === OAuthGrantRevokedException::isTerminal($e)) {
                throw new OAuthGrantRevokedException(
                    sprintf('The sign-in for account %d has been revoked or has expired.', $account->id),
                    0,
                    $e,
                );
            }

            throw $e;
        }

        return $token->getToken();
    }

    public static function isConsentMissing(IdentityProviderException $e): bool
    {
        $body     = $e->getResponseBody();
        $haystack = strtolower($e->getMessage() . ' ' . (is_string($body) ? $body : (string) json_encode($body)));

        foreach (self::CONSENT_CODES as $code) {
            if (true === str_contains($haystack, $code)) {
                return true;
            }
        }

        return false;
    }
}
