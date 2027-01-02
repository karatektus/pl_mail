<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Domain\Enum\Account\AccountService;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Exception\AccountIdentityMismatch;
use App\Domain\Exception\MailboxRefused;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\MailboxHolders;
use App\Service\Mail\UnifiedInboxes;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\OAuth\MicrosoftOAuthErrorTranslator;
use App\Service\OAuth\OAuthAccountLinker;
use App\Service\OAuth\OAuthProviderFactory;
use App\Service\OAuth\OAuthStateStore;
use App\Service\OAuth\OutlookSmtpToken;
use App\Service\Onboarding\OnboardingFlow;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_USER')]
#[Route('/oauth', name: 'app_oauth_')]
class OAuthController extends AbstractController
{
    private const string SESSION_NAMESPACE = 'oauth2';

    public function __construct(
        private readonly OAuthProviderFactory   $providerFactory,
        private readonly OAuthStateStore        $stateStore,
        private readonly OAuthAccountLinker     $accountLinker,
        private readonly OnboardingFlow $onboarding,
        private readonly MicrosoftOAuthErrorTranslator $microsoftErrorTranslator,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly AccountRepository $accounts,
        private readonly UnifiedInboxes $unifiedInboxes,
        private readonly MailboxHolders $holders,
        private readonly InstanceSwitches $switches,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    /**
     * "This handshake sets up an organisation mailbox" (#1093): an
     * administrator signs in once as the mailbox, and it is linked to a
     * holder of its own rather than to them. Kept beside the state for the
     * reconnect id's reason, and asked for again in the callback.
     */
    private const string SESSION_ORGANISATION = 'oauth2_organisation_mailbox';

    /**
     * The session key holding "this handshake is a repair, not a new account".
     *
     * Kept beside the state rather than passed through the provider's redirect:
     * anything sent to the provider comes back under the user's control, and an
     * account id that could be edited in the address bar is an invitation to
     * write somebody else's tokens onto a row of your choosing. The id never
     * leaves the server, and ownership is re-checked when it is read back.
     */
    private const string SESSION_RECONNECT = 'oauth2_reconnect_account';

    /**
     * The services the handshake is for (#575), kept beside the state for the
     * reconnect id's reason: what comes back from the provider is the user's
     * to edit, and the scopes asked for and the switches set afterwards have
     * to be the same list.
     */
    private const string SESSION_SERVICES = 'oauth2_account_services';

    /** The account groups ticked on the add-account panel (#783), for the account this handshake makes. */
    private const string SESSION_GROUPS = 'oauth2_account_groups';

    /**
     * The Microsoft account whose "Send over SMTP" switch this handshake turns
     * on (#1067), ownership proven, as SESSION_RECONNECT is. A handshake of its
     * own kind: it asks for SMTP.Send and nothing else, and its token is not
     * the account's — see OAuthAccountLinker::allowSmtpSend().
     */
    private const string SESSION_SMTP = 'oauth2_smtp_account';

    #[Route('/{provider}/connect', name: 'connect', methods: ['GET'])]
    public function connect(string $provider, Request $request): RedirectResponse
    {
        $mailProvider = $this->resolveProvider($provider);
        $client       = $this->providerFactory->create($mailProvider);
        $reconnecting = $this->reconnectTarget($request);

        if (true === $request->query->getBoolean('smtp')) {
            return $this->connectForSmtp($request, $client, $mailProvider, $reconnecting);
        }

        // What the account is for: the ticks on the add-account panel, or the
        // switch being turned on that needs a wider grant. A reconnect that
        // names nothing keeps the account to what it already does — or, for
        // one switched off entirely, to everything, which is what a reconnect
        // meant before there was a choice.
        $services = $request->query->all('services');

        if ([] === $services && null !== $reconnecting && [] !== $reconnecting->services) {
            $services = $reconnecting->services;
        } else {
            $services = AccountService::fromList($services);
        }

        $options = array_merge(
            ['scope' => $mailProvider->scopesFor($services)],
            $mailProvider->authorizationUrlOptions(),
        );

        // A reconnect knows which mailbox it means (#1334): the provider's
        // picker opens on it, or goes straight through when it is the one
        // signed in. A pick of another one is still refused in the callback.
        if (null !== $reconnecting && '' !== (string) $reconnecting->email) {
            $options['login_hint'] = (string) $reconnecting->email;
        }

        $authUrl = $client->getAuthorizationUrl($options);

        $this->stateStore->remember($request->getSession(), self::SESSION_NAMESPACE, $client->getState());

        $request->getSession()->set(
            self::SESSION_SERVICES,
            array_map(static fn (AccountService $service): string => $service->value, $services),
        );

        // Only when the panel showed the groups: otherwise the account goes
        // where a new account always went.
        if ($request->query->has('groups_shown')) {
            $request->getSession()->set(self::SESSION_GROUPS, array_map(intval(...), $request->query->all('groups')));
        } else {
            $request->getSession()->remove(self::SESSION_GROUPS);
        }

        // Reconnect mode. The health page sends the account it wants repaired;
        // everything else omits it and gets the original find-or-create
        // behaviour unchanged.
        //
        // The id is stored only after ownership has been proven, so the value
        // read back in the callback is known to be this user's — the callback
        // still re-checks, because a session outlives a login in ways that are
        // not worth reasoning about at a distance.
        $session = $request->getSession();
        $session->remove(self::SESSION_RECONNECT);
        $session->remove(self::SESSION_SMTP);
        $session->remove(self::SESSION_ORGANISATION);

        // A new organisation mailbox (#1093), from Admin → Team → Mailboxes.
        if (null === $reconnecting && true === $request->query->getBoolean('organisation')) {
            $this->assertMayAddOrganisationMailbox();
            $session->set(self::SESSION_ORGANISATION, true);
        }

        if (null !== $reconnecting) {
            $session->set(self::SESSION_RECONNECT, (int) $reconnecting->id);
        }

        return new RedirectResponse($authUrl);
    }

    /**
     * Where to land after the round trip through the provider.
     *
     * Settings, normally. But a user still in setup started this from the
     * wizard, and dropping them on the settings page means the wizard reopens
     * over a page they never asked for. The mail shell is where they were.
     */
    private function landingRoute(): string
    {
        $user = $this->getUser();

        if ($user instanceof User && true === $this->onboarding->isPending($user)) {
            return 'app_default_index';
        }

        return 'app_settings_index';
    }

    #[Route('/{provider}/callback', name: 'callback', methods: ['GET'])]
    public function callback(string $provider, Request $request): Response
    {
        $mailProvider = $this->resolveProvider($provider);

        $state         = $request->query->get('state');
        $expectedState = $this->stateStore->consume($request->getSession(), self::SESSION_NAMESPACE)['state'];
        $error = $request->query->get('error');

        if (null !== $error) {
            $description = (string) $request->query->get('error_description', '');
            $translated  = $this->microsoftErrorTranslator->translate($description);

            $this->logger->warning('OAuth callback returned an error', [
                'provider'    => $provider,
                'error'       => $error,
                'aadstsCode'  => $translated['code'],
                'description' => $description,
            ]);

            $this->addFlash('error', $this->translator->trans($translated['key']));

            return $this->redirectToRoute($this->landingRoute());
        }

        if (null === $state || $state !== $expectedState) {
            throw $this->createAccessDeniedException('Invalid OAuth state.');
        }

        $code = $request->query->get('code');

        if (null === $code) {
            throw $this->createAccessDeniedException('Missing authorization code.');
        }

        $client = $this->providerFactory->create($mailProvider);

        try {
            $token = $client->getAccessToken('authorization_code', ['code' => $code]);
        } catch (IdentityProviderException $e) {
            $raw        = $e->getMessage() . ' ' . json_encode($e->getResponseBody());
            $translated = $this->microsoftErrorTranslator->translate($raw);

            $this->logger->warning('OAuth token exchange failed', [
                'provider'   => $provider,
                'error'      => $e->getMessage(),
                'exception'  => $e,
                'aadstsCode' => $translated['code'],
            ]);

            $this->addFlash('error', $this->translator->trans($translated['key']));

            return $this->redirectToRoute($this->landingRoute());
        }

        $ownerData = $client->getResourceOwner($token)->toArray();
        $email     = $this->accountLinker->mailboxAddress($ownerData);

        if (null === $email) {
            throw $this->createAccessDeniedException(
                'Could not determine the account email from the provider.'
            );
        }

        /** @var User $user */
        $user = $this->getUser();

        $session   = $request->getSession();
        $smtpFor   = $session->get(self::SESSION_SMTP);
        $session->remove(self::SESSION_SMTP);

        if (true === is_int($smtpFor)) {
            return $this->finishSmtpConsent($smtpFor, $email, $token);
        }

        $reconnect    = $session->get(self::SESSION_RECONNECT);
        $services     = AccountService::fromList((array) $session->get(self::SESSION_SERVICES, []));
        $organisation = true === $session->get(self::SESSION_ORGANISATION);

        // Single-use, like the state itself: a repair intent left in the
        // session would be picked up by the next ordinary "add an account"
        // handshake and silently turn it into an overwrite.
        $groups = $session->get(self::SESSION_GROUPS);

        $session->remove(self::SESSION_RECONNECT);
        $session->remove(self::SESSION_SERVICES);
        $session->remove(self::SESSION_GROUPS);
        $session->remove(self::SESSION_ORGANISATION);

        if (false === is_int($reconnect) && true === $organisation) {
            return $this->linkOrganisationMailbox($mailProvider, $email, $token, $services);
        }

        if (false === is_int($reconnect)) {
            try {
                $linked = $this->accountLinker->link($user, $mailProvider, $email, $token, $services);
            } catch (MailboxRefused $refused) {
                $this->addFlash('error', $this->translator->trans($refused->messageKey, $refused->parameters));

                return $this->redirectToRoute($this->landingRoute());
            }

            if (is_array($groups)) {
                $this->unifiedInboxes->placeNew($user, $linked, $groups);
            }

            $this->warnIfCalendarWasDeclined($mailProvider, $token, $services);
            $this->warnAboutGraphSending($linked);

            return $this->redirectToRoute($this->landingRoute());
        }

        $account = $this->accounts->find($reconnect);

        if (null === $account || false === $this->mayReconnect($account, $user)) {
            throw $this->createAccessDeniedException();
        }

        // Where whoever repaired an organisation mailbox came from (#1093):
        // it is on nobody's health page.
        $back = true === $account->isOrganisation
            ? (true === $this->isGranted('ROLE_ADMIN')
                ? $this->redirectToRoute('app_admin_dashboard', ['section' => 'mailboxes'])
                : $this->redirectToRoute('app_settings_page', ['page' => 'accounts']))
            : $this->redirectToRoute('app_settings_page', ['page' => 'health']);

        try {
            $this->accountLinker->relink($account, $mailProvider, $email, $token, $services);
        } catch (AccountIdentityMismatch $e) {
            // Refused, not resolved. Falling back to link() here would create a
            // second account for the address they actually signed in as, which
            // is a surprising thing to do to somebody who pressed "Reconnect"
            // — and it would leave the broken one broken.
            $this->logger->warning('Reconnect refused: the authorised mailbox is not this account', [
                'accountId' => $account->id,
                'provider'  => $provider,
            ]);

            $this->addFlash('error', $this->translator->trans('settings.health.reconnect.wrong_account', [
                '%expected%' => $e->expected,
                '%actual%'   => $e->actual,
            ]));

            return $back;
        }

        $this->addFlash('success', $this->translator->trans('settings.health.reconnect.done', [
            '%account%' => $account->email,
        ]));

        $this->warnIfCalendarWasDeclined($mailProvider, $token, $services);

        return $back;
    }

    /**
     * The organisation mailbox an administrator just signed in as (#1093):
     * a holder of its own, the account linked to it, managed and owning its
     * labels. Nobody has access yet; the administrator gives it next.
     *
     * @param list<AccountService> $services
     */
    private function linkOrganisationMailbox(MailProvider $mailProvider, string $email, AccessTokenInterface $token, array $services): Response
    {
        $this->assertMayAddOrganisationMailbox();

        // The same mailbox twice would be two lists of the same mail: one
        // already here is signed in again from its line instead.
        foreach ($this->accounts->findBy(['email' => $email, 'managed' => true]) as $existing) {
            if (true === $existing->isOrganisation) {
                $this->addFlash('error', $this->translator->trans('admin.mailboxes.organisation.already', ['%mailbox%' => $email]));

                return $this->redirectToRoute('app_admin_dashboard', ['section' => 'mailboxes']);
            }
        }

        $holder = $this->holders->holder($email);
        $this->entityManager->flush();

        $this->accountLinker->link($holder, $mailProvider, $email, $token, $services);

        $this->addFlash('success', $this->translator->trans('admin.mailboxes.organisation.signed_in', ['%mailbox%' => $email]));
        $this->warnIfCalendarWasDeclined($mailProvider, $token, $services);

        return $this->redirectToRoute('app_admin_dashboard', ['section' => 'mailboxes']);
    }

    private function assertMayAddOrganisationMailbox(): void
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    /**
     * Who may sign a mailbox in again: its owner; and for an organisation
     * mailbox (#1093), which has none, an administrator or whoever has
     * Manage on it, while team features are on.
     */
    private function mayReconnect(Account $account, User $user): bool
    {
        if (false === $account->isOrganisation) {
            return $account->usr === $user;
        }

        if (false === $this->switches->teamFeatures()) {
            return false;
        }

        return $this->isGranted('ROLE_ADMIN') || $this->isGranted(MailboxVoter::MANAGE, $account);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Ask Microsoft for SMTP.Send alone, for one account (#1067).
     *
     * Only the sign-in scopes beside it, and no Graph scope: Microsoft issues
     * a token for one resource, and a request naming two is refused at the
     * token endpoint (AADSTS28000). Graph was consented to when the account
     * was connected, and asking again here would gain nothing. Microsoft shows
     * the consent screen only for what is new; an account that already agreed
     * comes straight back.
     */
    private function connectForSmtp(Request $request, AbstractProvider $client, MailProvider $mailProvider, ?Account $account): RedirectResponse
    {
        if (MailProvider::Microsoft !== $mailProvider || null === $account || false === $account->isMicrosoft()) {
            throw $this->createNotFoundException('Sending over SMTP is a choice for a Microsoft account only.');
        }

        $authUrl = $client->getAuthorizationUrl([
            'scope'      => ['offline_access', 'openid', 'email', 'profile', OutlookSmtpToken::SCOPE],
            'login_hint' => (string) $account->email,
        ]);

        $this->stateStore->remember($request->getSession(), self::SESSION_NAMESPACE, $client->getState());

        $session = $request->getSession();
        $session->remove(self::SESSION_RECONNECT);
        $session->remove(self::SESSION_SERVICES);
        $session->remove(self::SESSION_GROUPS);
        $session->set(self::SESSION_SMTP, (int) $account->id);

        return new RedirectResponse($authUrl);
    }

    /** The callback half of connectForSmtp(). */
    private function finishSmtpConsent(int $accountId, string $email, AccessTokenInterface $token): Response
    {
        $account = $this->accounts->find($accountId);

        if (null === $account || $account->usr !== $this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->accountLinker->allowSmtpSend($account, $email, $token);
        } catch (AccountIdentityMismatch $e) {
            $this->addFlash('error', $this->translator->trans('settings.health.reconnect.wrong_account', [
                '%expected%' => $e->expected,
                '%actual%'   => $e->actual,
            ]));

            return $this->redirectToRoute('app_settings_page', ['page' => 'accounts']);
        }

        $this->addFlash('success', $this->translator->trans('settings.accounts.smtp_send.allowed', [
            '%account%' => $account->displayAddress,
        ]));

        return $this->redirectToRoute('app_settings_page', ['page' => 'accounts']);
    }

    /**
     * The account a reconnect names, ownership proven, or null for an
     * ordinary connect.
     */
    private function reconnectTarget(Request $request): ?Account
    {
        $reconnect = $request->query->getInt('reconnect');

        if (0 === $reconnect) {
            return null;
        }

        $account = $this->accounts->find($reconnect);

        if (null === $account) {
            throw $this->createAccessDeniedException();
        }

        $user = $this->getUser();

        if (false === $user instanceof User || false === $this->mayReconnect($account, $user)) {
            throw $this->createAccessDeniedException();
        }

        // Its tokens come from an organisation sign-in (#1084): a person's
        // sign-in would replace them, and an administrator fixes the sign-in.
        if (null !== $account->organisationSignIn) {
            throw $this->createNotFoundException();
        }

        return $account;
    }

    /**
     * Say so NOW when the calendar permission was asked for and not given.
     *
     * The durable half of this is the health card built from
     * Account::$oauthGrantedScopes — a flash is gone on the next click, and the
     * shortfall lasts until somebody fixes it. This is the immediate half, said
     * at the one moment the user remembers the consent screen they just saw.
     *
     * Google's consent screen offers sensitive scopes as individual tick boxes,
     * so a user can grant mail and decline calendar and still come back with a
     * perfectly valid token. Nothing about the handshake fails. The account
     * connects, the app says so, and the missing permission surfaces days later
     * as three calendars that "stopped syncing" with a 403 — by which time the
     * consent screen is a distant memory and the message reads like a fault in
     * plMail.
     *
     * The token response is where the truth is: OAuth 2.0 requires the
     * authorization server to return the granted `scope` whenever it differs
     * from the requested one, and Google returns it every time. It was being
     * discarded.
     *
     * A warning rather than a refusal, and the account is linked either way:
     * mail works, that is most of what people connect an account for, and
     * throwing the whole connection away over a permission somebody may not
     * want to give would be worse than telling them what they will be missing.
     *
     * Google only. Microsoft consents to the requested set as a whole — see
     * MailProvider::scopes(), which says so — and its token response spells
     * scopes differently enough that comparing them would invent a warning
     * where there is no problem.
     *
     * Only when the calendar was asked for (#575): an account connected for
     * mail alone was never meant to get it, and telling its owner the
     * calendar was "declined" would be telling them off for their own choice.
     *
     * @param list<AccountService> $services
     */
    private function warnIfCalendarWasDeclined(MailProvider $provider, AccessTokenInterface $token, array $services): void
    {
        if (false === in_array(AccountService::Calendar, $services, true)) {
            return;
        }

        $granted = $token->getValues()['scope'] ?? null;

        if (false !== $provider->grantsCalendarAccess(is_string($granted) ? $granted : null)) {
            return;
        }

        $this->logger->warning('Account connected without calendar access', [
            'provider' => $provider->value,
            'granted'  => $granted,
        ]);

        $this->addFlash('warning', $this->translator->trans('account.oauth.calendar_declined'));
    }

    /**
     * Tell somebody who has just added a Microsoft account that its mail may
     * not arrive (#1045). Microsoft has been accepting mail sent through Graph,
     * filing it in Sent Items and never delivering it, with no bounce — so
     * nothing in plMail can notice, and the person finds out when somebody
     * says they never got it. The warning says to check with a test mail, or
     * to switch to SMTP (#1067).
     *
     * Only when an account is added, not on a reconnect: the person repairing
     * a grant has had the account for a while and already knows whether its
     * mail arrives. A warning flash stays up until it is closed (the layout's
     * toast region), because this one has to be read.
     */
    private function warnAboutGraphSending(Account $account): void
    {
        if (false === $account->sendsThroughGraph()) {
            return;
        }

        $this->addFlash('warning', $this->translator->trans('account.oauth.microsoft_graph_send', [
            '%account%' => $account->displayAddress,
        ]));
    }

    private function resolveProvider(string $provider): MailProvider
    {
        $mailProvider = MailProvider::tryFrom($provider);

        if (null === $mailProvider) {
            throw $this->createNotFoundException(
                sprintf('Unknown OAuth provider "%s".', $provider)
            );
        }

        return $mailProvider;
    }
}
