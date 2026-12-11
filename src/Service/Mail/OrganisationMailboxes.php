<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Account\AccountService;
use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\User\User;
use App\Service\OAuth\OAuthAccountLinker;
use App\Service\OAuth\OrganisationSignInRefused;
use App\Service\OAuth\OrganisationTokens;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Managed mailboxes reached through an organisation sign-in (#1084, #1085):
 * an administrator names the mailbox, plMail asks the provider for a token as
 * it, and the account is connected as a Gmail or Microsoft account would be —
 * push, send-as addresses, contacts — with its tokens from the sign-in.
 *
 * Calendars and contacts are switched on only when the sign-in says the
 * organisation granted them; tasks never are, since no Workspace delegation
 * or app-only permission in plMail's scopes covers them.
 */
final readonly class OrganisationMailboxes
{
    public function __construct(
        private OrganisationTokens $tokens,
        private OAuthAccountLinker $linker,
    ) {
    }

    /** Which providers can be added this way in this build. */
    public static function supports(OrganisationSignIn $signIn): bool
    {
        return MailProvider::Google === $signIn->provider;
    }

    /**
     * @throws OrganisationSignInRefused the provider would not hand out a token for this address
     * @throws ExceptionInterface|\RuntimeException the provider could not be reached
     */
    public function add(User $user, OrganisationSignIn $signIn, string $address): Account
    {
        if (false === self::supports($signIn)) {
            throw new \LogicException(sprintf('Mailboxes cannot be added through a %s sign-in yet.', $signIn->provider->value));
        }

        $address = mb_strtolower(trim($address));
        $token   = $this->tokens->token($signIn, $address);

        $services = [AccountService::Mail, AccountService::Send];

        if (true === $signIn->collections) {
            $services[] = AccountService::Calendar;
            $services[] = AccountService::Contacts;
        }

        return $this->linker->link($user, $signIn->provider, $address, new AccessToken([
            'access_token' => $token->accessToken,
            'expires'      => $token->expiresAt->getTimestamp(),
            'scope'        => implode(' ', OrganisationTokens::scopesOf($signIn)),
        ]), $services, $signIn);
    }
}
