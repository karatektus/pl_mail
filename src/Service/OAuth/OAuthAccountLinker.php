<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Domain\Enum\Account\AccountService;
use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Exception\AccountIdentityMismatch;
use App\Domain\Exception\MailboxRefused;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SubscribeAccountContactsMessage;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Label\MailboxLabels;
use App\Service\Mail\AccountCreator;
use App\Service\Mail\AccountServiceSwitch;
use App\Service\Mail\AliasSeeder;
use App\Service\Mail\GmailApiClient;
use App\Service\Policy\MailboxCreationGuard;
use App\Service\Push\PushSubscriptionRegistry;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Everything that turns a completed OAuth handshake into a usable mail account.
 *
 * The counterpart to AccountCreator, which does the same job for a
 * password-authenticated account: find-or-create the row, seed its aliases, and
 * leave it in a state the sync layer can work with. The two are kept apart
 * because almost nothing in the middle is shared — an OAuth account has no
 * credentials to probe and gets its host settings from the provider enum.
 */
final readonly class OAuthAccountLinker
{
    public function __construct(
        private AccountRepository        $accounts,
        private EntityManagerInterface   $em,
        private PushSubscriptionRegistry $pushRegistry,
        private AliasSeeder              $aliasSeeder,
        private AccountCreator           $accountCreator,
        private MessageBusInterface      $bus,
        private AccountServiceSwitch     $switch,
        private GmailApiClient           $gmail,
        private MailboxCreationGuard     $guard,
        private MailboxLabels            $mailboxLabels,
    ) {
    }

    /**
     * Attach the freshly authorised mailbox to the user, and make it live.
     *
     * Ordering is deliberate: the account is flushed before push and aliases,
     * both of which read a persisted account.
     *
     * $services is what the grant was asked for (#575), and the account's
     * switches end up exactly there: a Google account connected for its
     * calendar holds no mail scope, and a mail switch left on would sync
     * nothing but refusals. On an account that already existed — the same
     * mailbox added again — the switches go through AccountServiceSwitch, so
     * what each one means (push handed back, a sync asked for) happens too.
     * Push and aliases are mail's, and only set up when mail is wanted.
     *
     * With $signIn, an administrator adds a managed mailbox reached through
     * an organisation sign-in (#1084): the person's own-mailbox policy is not
     * asked, the account is managed, and its tokens come from the sign-in.
     *
     * @param list<AccountService> $services
     *
     * @throws MailboxRefused when the person's policy does not allow a new mailbox (#596)
     */
    public function link(
        User                 $user,
        MailProvider         $provider,
        string               $email,
        AccessTokenInterface $token,
        array                $services = [],
        ?OrganisationSignIn  $signIn = null,
    ): Account {
        $services = [] === $services ? AccountService::cases() : $services;
        $account  = $this->upsert($user, $provider, $email, $token, $services, $signIn);

        foreach (AccountService::cases() as $service) {
            $this->switch->set($account, $service, true === in_array($service, $services, true));
        }

        if (true === $account->mailEnabled) {
            $this->registerPush($account);
        }

        // The send-as addresses are what sending offers in From, so an
        // account connected to send only needs them as much as one that
        // also receives (#628).
        if (true === $account->mailEnabled || true === $account->sendEnabled) {
            $this->aliasSeeder->seed($account);
        }

        $this->bringContacts($account, $provider);

        return $account;
    }

    /**
     * Write a freshly authorised token onto an account that already exists,
     * keeping everything else about it.
     *
     * This is the repair for a dead grant, and the whole point of it is what it
     * does NOT do: no row is created, none is deleted, and nothing that hangs
     * off the account id is touched. Mail, threads, mailboxes, labels, rules,
     * aliases, calendars and per-account settings all key on that id and all
     * survive, which is what makes this lighter than removing the account and
     * adding it back — the operation people otherwise resort to, and the one
     * that costs them their mail.
     *
     * ── The identity guard ───────────────────────────────────────────────────
     * The one thing that must never happen is this account quietly coming to
     * point at a DIFFERENT mailbox. A user with two Google accounts who is
     * signed into the wrong one in their browser will sail through the consent
     * screen without noticing, and the tokens that come back would be perfectly
     * valid — for somebody else's mail. Every later sync would then write that
     * mailbox's messages into this account's threads, and there is no undo for
     * that short of a restore.
     *
     * So the address is compared before anything is written, and a mismatch is
     * refused outright rather than resolved cleverly. Case-insensitively,
     * because providers do not agree with themselves about capitalisation
     * across the id_token and the profile response, and a refusal over `A`
     * versus `a` would be a wall with no way through it.
     *
     * The provider must match too. The same address can legitimately exist as
     * both a Google and a Microsoft account (see upsert()), and re-pointing one
     * at the other would be the same corruption by a slower route.
     *
     * One way through for Google (#823). The address a sign-in reports is the
     * Google account's PRIMARY address, and that can change while the mailbox
     * stays the same one: a Workspace domain renamed, a Gmail address added to
     * a Google account that had none. The account then could never be
     * reconnected at all. So when the sign-in names another address, Gmail
     * itself is asked, with the new token, which mailbox it opens — and if
     * that is this account's, it is the same mailbox and the reconnect goes
     * ahead. Not the account's aliases instead: a Gmail account can hold a
     * verified send-as for an address that is a different Google account's
     * primary, which is exactly the wrong-account case this guard is for.
     * $email is left as it is either way. It is what Gmail's push
     * notifications are matched on (GmailPushController), and those name the
     * mailbox, not the sign-in.
     *
     * $services are switched on once the grant is written (#575) — the ones a
     * reconnect asked for, which is how a switch that needed a wider grant
     * ends up on. Services not named are left as they were: a reconnect is a
     * repair, not a reconfiguration.
     *
     * @param list<AccountService> $services
     *
     * @throws AccountIdentityMismatch when the authorised mailbox is not this one
     */
    public function relink(
        Account              $account,
        MailProvider         $provider,
        string               $email,
        AccessTokenInterface $token,
        array                $services = [],
    ): Account {
        if ($provider->value !== $account->oauthProvider) {
            throw new AccountIdentityMismatch($account->email, $email);
        }

        if (false === $this->isSameMailbox($account, $provider, $email, $token)) {
            throw new AccountIdentityMismatch($account->email, $email);
        }

        $account->oauthAccessToken   = $token->getToken();
        $account->oauthGrantedScopes = $this->grantedScopes($token);

        $refreshToken = $token->getRefreshToken();

        if (null !== $refreshToken && '' !== $refreshToken) {
            $account->oauthRefreshToken = $refreshToken;
            // The moment the GRANT begins, which is the only thing that can
            // later say how long it lasted. See WeeklyGrantExpiry.
            $account->oauthGrantedAt    = new DateTimeImmutable();
        }

        $expires = $token->getExpires();

        if (null !== $expires) {
            $account->oauthTokenExpiry = new DateTimeImmutable()->setTimestamp($expires);
        }

        // The two lines this whole feature turned on. OAuthTokenManager writes
        // the error and clears it only on a successful REFRESH — but a
        // reconnect never goes through refresh(), so without this the account
        // would work again while still reporting itself broken, and the health
        // page would keep insisting on a repair that had already happened.
        $account->oauthLastRefreshError = null;
        $account->oauthLastRefreshAt    = new DateTimeImmutable();

        $this->em->flush();

        // Reconnecting is an unambiguous "I want this working", so what it was
        // for is switched on. A reconnect from the health page names what the
        // account already does — or everything, for one switched off entirely
        // — so it turns back on what a dead grant had left off.
        foreach ([] === $services ? AccountService::cases() : $services as $service) {
            $this->switch->set($account, $service, true);
        }

        // Aliases are seeded rather than reseeded: AliasSeeder is idempotent,
        // and a mailbox that gained a send-as address while the grant was dead
        // would otherwise never pick it up.
        $this->aliasSeeder->seed($account);

        // A reconnect is how an account connected before contact sync gets
        // the scope, so it is also when its address book first appears.
        $this->bringContacts($account, $provider);

        return $account;
    }

    /**
     * The account's address book, mirrored without anybody having to ask:
     * the contacts scope rides the mail grant (MailProvider::scopes()), so a
     * Google or Microsoft account brings its contacts with it, as it brings
     * its calendars.
     *
     * Queued, not done here: finding the books is a call to the provider, and
     * this is the OAuth callback somebody is waiting on. Skipped when the
     * grant came back without the scope — the health card says what to do.
     */
    private function bringContacts(Account $account, MailProvider $provider): void
    {
        if (false === $account->contactsEnabled || false === $provider->grantsContactsAccess($account->oauthGrantedScopes) || null === $account->id) {
            return;
        }

        $this->bus->dispatch(new SubscribeAccountContactsMessage((int) $account->id));
    }

    /**
     * Resolve the mailbox address from the provider's resource-owner payload.
     *
     * Order matters. For Microsoft the Azure resource owner merges the id_token
     * claims with the Graph /me response: the OIDC `email` claim is the *sign-in*
     * identity , while Graph `mail` is the actual mailbox
     * SMTP address — the one that matches synced
     * messages' to_address. We want the mailbox, so `mail` is tried first.
     * `userPrincipalName` stays last for org accounts exposing no distinct `mail`.
     * Google has no `mail` key, so it falls through to `email` unchanged.
     *
     * @param array<string,mixed> $ownerData
     */
    public function mailboxAddress(array $ownerData): ?string
    {
        foreach (['mail', 'email', 'userPrincipalName'] as $key) {
            if (
                true === array_key_exists($key, $ownerData)
                && true === is_string($ownerData[$key])
                && '' !== $ownerData[$key]
            ) {
                return $ownerData[$key];
            }
        }

        return null;
    }

    /**
     * The end of "Send over SMTP" being switched on (#1067): Microsoft has
     * just agreed to SMTP.Send for this account, so it sends over SMTP from
     * now on.
     *
     * Not relink(). The token that came back is for outlook.office.com, not
     * for Graph, and writing it over the account's stored token would break
     * every Graph call — sync, calendars, contacts — until the next refresh.
     * Nothing of the token is kept: the consent is recorded at Microsoft,
     * and OutlookSmtpToken asks for a token with the refresh token the account
     * already holds whenever it sends.
     *
     * The identity is checked all the same. Consent given while signed in as
     * another Microsoft account would be consent for that one, and the switch
     * would turn on for a mailbox that still cannot send over SMTP.
     *
     * @throws AccountIdentityMismatch when the consent came from another mailbox
     */
    public function allowSmtpSend(Account $account, string $email, AccessTokenInterface $token): void
    {
        if (false === $account->isMicrosoft() || false === $this->isSameMailbox($account, MailProvider::Microsoft, $email, $token)) {
            throw new AccountIdentityMismatch((string) $account->email, $email);
        }

        $account->sendsOverOutlookSmtp = true;

        $this->em->flush();
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Whether a reconnect's token is for this account's mailbox. See relink().
     */
    private function isSameMailbox(Account $account, MailProvider $provider, string $email, AccessTokenInterface $token): bool
    {
        $expected = trim((string) $account->email);

        if (0 === strcasecmp(trim($email), $expected)) {
            return true;
        }

        if (MailProvider::Google !== $provider) {
            return false;
        }

        $mailbox = $this->gmail->mailboxAddressForToken($token->getToken());

        return null !== $mailbox && 0 === strcasecmp($mailbox, $expected);
    }

    /**
     * @param list<AccountService> $services empty for all of them, as link() reads it
     */
    private function upsert(
        User                 $user,
        MailProvider         $provider,
        string               $email,
        AccessTokenInterface $token,
        array                $services = [],
        ?OrganisationSignIn  $signIn = null,
    ): Account {
        $services = [] === $services ? AccountService::cases() : $services;

        // Email alone does NOT identify an account: an OAuth provider's login
        // address is independent of where the mail is hosted, so the same
        // address can legitimately exist as both an IMAP account and an OAuth
        // one. Adopting by email would silently convert the IMAP account and
        // null its password. Match on the full identity instead.
        $account = $this->accounts->findOneBy([
            'usr'           => $user,
            'email'         => $email,
            'authType'      => AuthType::OAuth2->value,
            'oauthProvider' => $provider->value,
        ]);

        if (null === $account) {
            // Only a mailbox that is new to the person is asked about (#596):
            // the same one connected again is a reconnect, which a policy that
            // came later must not turn into a way to lose it.
            // Nor one an administrator sets up for the organisation (#1093):
            // the policies limit what a person adds, and a holder is nobody.
            if (null === $signIn && false === $user->mailboxHolder) {
                $this->guard->assertMayAdd($user, $email, true);
            }

            $duplicate = $this->accounts->count(['usr' => $user, 'email' => $email]) > 0;

            $account = new Account();
            $account->usr = $user;
            $account->email = $email;
            $account->name = $duplicate ? sprintf('%s (%s)', $email, ucfirst($provider->value)) : $email;

            // Set before the first flush on a new row, so nothing ever sees it
            // switched on for a service the grant does not cover. link() puts
            // an existing row's switches in place through the switch service.
            foreach (AccountService::cases() as $service) {
                $account->enable($service, true === in_array($service, $services, true));
            }

            // AccountCreator hands the colour out at creation and this path
            // does not go through it, so without this every OAuth account kept
            // the column default of 0 and wore the same dot as the others.
            $account->colorIndex = $this->accountCreator->freeColorIndex(
                $this->accounts->findForUserOrdered($user),
            );
        }

        $account->username = $email;
        $account->authType = AuthType::OAuth2->value;
        $account->oauthProvider = $provider->value;
        $account->password = null;
        $account->oauthAccessToken   = $token->getToken();
        $account->oauthGrantedScopes = $this->grantedScopes($token);

        $imapHost = $provider->imapHost();

        if (null !== $imapHost) {
            $account->imapHost = $imapHost;
            $account->imapPort = $provider->imapPort();
            $account->imapEncryption = $provider->imapEncryption();
        }

        // An organisation mailbox (#1093) is managed, and shared by nature,
        // so its labels are its own from the start.
        if (true === $user->mailboxHolder) {
            $account->managed    = true;
            $account->ownsLabels = true;
        }

        if (null !== $signIn) {
            $account->organisationSignIn = $signIn;
            $account->managed            = true;
            $account->oauthRefreshToken  = null;
            $account->oauthLastRefreshError = null;
        }

        $refreshToken = $token->getRefreshToken();
        if (null !== $refreshToken) {
            $account->oauthRefreshToken = $refreshToken;
            // The moment the GRANT begins, which is the only thing that can
            // later say how long it lasted. See WeeklyGrantExpiry.
            $account->oauthGrantedAt    = new DateTimeImmutable();
        }

        $expires = $token->getExpires();
        if (null !== $expires) {
            $account->oauthTokenExpiry = new DateTimeImmutable()->setTimestamp($expires);
        }

        $this->em->persist($account);
        $this->em->flush();

        // isPrimary is a stored choice now, not "whichever account sits at
        // position 0" — so a path that creates an account without going through
        // AccountCreator has to say who the primary is, or a user whose only
        // account is an OAuth one ends up with none at all and no badge saying
        // which address their mail goes out from. Existing primaries are never
        // stolen; this only fills a gap.
        $this->accountCreator->ensurePrimary($this->accounts->findForUserOrdered($user));
        $this->em->flush();

        // Every mailbox owns its labels and filters (#1347). Also on a
        // reconnect: one the upgrade task has not reached yet is done now.
        $this->mailboxLabels->adopt($account);

        return $account;
    }

    /**
     * Establish push for a freshly connected account.
     *
     * On by default at connect time, because that is the one moment we know the
     * token is fresh and the user is present. Failure is non-fatal: the account
     * falls back to scheduled polling and the settings pane shows it as such.
     */
    private function registerPush(Account $account): void
    {
        $manager = $this->pushRegistry->resolve($account);

        if (null === $manager) {
            return;
        }

        $account->pushEnabled = true;
        $this->em->flush();

        if (false === $manager->subscribe($account)) {
            $account->pushEnabled = false;
            $this->em->flush();
        }
    }
    /**
     * What the provider says it actually granted, or null when it did not say.
     *
     * OAuth 2.0 requires the `scope` member only when the grant DIFFERS from
     * the request, so its absence means "you got what you asked for". Recorded
     * as-is, in the provider's own spelling; MailProvider::grantsCalendarAccess()
     * is what knows how to read it, because how a scope is spelled is a
     * property of the provider rather than of this.
     */
    private function grantedScopes(AccessTokenInterface $token): ?string
    {
        $granted = $token->getValues()['scope'] ?? null;

        if (false === is_string($granted) || '' === trim($granted)) {
            return null;
        }

        return trim($granted);
    }
}
