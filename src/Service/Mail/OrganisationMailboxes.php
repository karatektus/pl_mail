<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Account\AccountService;
use App\Domain\Enum\Account\MailProvider;
use App\Service\Graph\GraphRoot;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\User\User;
use App\Service\OAuth\OAuthAccountLinker;
use App\Service\OAuth\OrganisationSignInRefused;
use App\Service\OAuth\OrganisationTokens;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Managed mailboxes reached through an organisation sign-in (#1084, #1085):
 * an administrator names the mailbox, plMail asks the provider for a token as
 * it, and the account is connected as a Gmail or Microsoft account would be —
 * push, send-as addresses, contacts — with its tokens from the sign-in.
 *
 * Calendars and contacts are switched on only when the token grants them;
 * tasks never are, since To Do and Google Tasks are a person's.
 */
final readonly class OrganisationMailboxes
{
    public function __construct(
        private OrganisationTokens  $tokens,
        private OAuthAccountLinker  $linker,
        #[Target('graph.client')]
        private HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @throws OrganisationSignInRefused the provider would not hand out a token for this address
     * @throws ExceptionInterface|\RuntimeException the provider could not be reached
     */
    public function add(User $user, OrganisationSignIn $signIn, string $address): Account
    {
        $address = mb_strtolower(trim($address));
        $token   = $this->tokens->token($signIn, $address);

        // A Microsoft token is the app's, whatever the address: whether it
        // reaches this mailbox is only known by asking for it.
        if (MailProvider::Microsoft === $signIn->provider) {
            $this->assertReachable($address, $token->accessToken);
        }

        // What the token grants decides the rest: for Google the scopes the
        // sign-in asks for, for Microsoft the app's roles in the token.
        $granted  = implode(' ', [] !== $token->scopes ? $token->scopes : OrganisationTokens::scopesOf($signIn));
        $services = [AccountService::Mail, AccountService::Send];

        if (true === $signIn->provider->grantsCalendarAccess($granted)) {
            $services[] = AccountService::Calendar;
        }

        if (true === $signIn->provider->grantsContactsAccess($granted)) {
            $services[] = AccountService::Contacts;
        }

        return $this->linker->link($user, $signIn->provider, $address, new AccessToken([
            'access_token' => $token->accessToken,
            'expires'      => $token->expiresAt->getTimestamp(),
            'scope'        => $granted,
        ]), $services, $signIn);
    }

    /**
     * @throws OrganisationSignInRefused the mailbox does not exist, or the app may not reach it
     */
    private function assertReachable(string $address, string $accessToken): void
    {
        $response = $this->httpClient->request('GET', GraphRoot::BASE . '/users/' . rawurlencode($address) . '/mailFolders/inbox', [
            'auth_bearer' => $accessToken,
            'query'       => ['$select' => 'id'],
            'timeout'     => 10,
        ]);
        $status = $response->getStatusCode();

        if (200 === $status) {
            return;
        }

        if ($status >= 500 || 429 === $status) {
            throw new \RuntimeException(sprintf('Microsoft Graph answered %d.', $status));
        }

        $error = $response->toArray(false)['error'] ?? [];

        throw new OrganisationSignInRefused(
            is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : 'http_' . $status,
            is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : 'The mailbox could not be read.',
        );
    }
}
