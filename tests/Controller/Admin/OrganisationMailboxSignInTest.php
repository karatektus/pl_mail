<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Mail\MailRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Mail\MailboxHolders;
use App\Service\OAuth\OAuthProviderFactory;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Google and Microsoft sign-in for organisation mailboxes (#1093): an
 * administrator signs in once as the mailbox and it is linked to a holder
 * of its own; signing it in again is for administrators and whoever has
 * Manage on it, nobody else.
 *
 * The provider is a stand-in that hands out a token for one address, and
 * Gmail answers nothing in particular.
 */
final class OrganisationMailboxSignInTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    private string $address;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container     = static::getContainer();
        $this->address = 'team-' . uniqid() . '@gmail.com';

        $container->set('gmail.client', new MockHttpClient(static fn (): MockResponse => new MockResponse('{}')));
        $container->set('graph.client', new MockHttpClient(static fn (): MockResponse => new MockResponse('{"value":[]}')));
        $container->set(OAuthProviderFactory::class, new class ($this->address) extends OAuthProviderFactory {
            public function __construct(private readonly string $address)
            {
            }

            public function create(MailProvider $provider): AbstractProvider
            {
                return new class ($this->address) extends GenericProvider {
                    public function __construct(private readonly string $address)
                    {
                        parent::__construct([
                            'clientId'                => 'client',
                            'clientSecret'            => 'secret',
                            'redirectUri'             => 'http://localhost/oauth/google/callback',
                            'urlAuthorize'            => 'https://provider.test/authorize',
                            'urlAccessToken'          => 'https://provider.test/token',
                            'urlResourceOwnerDetails' => 'https://provider.test/me',
                        ]);
                    }

                    /** @param mixed $grant */
                    public function getAccessToken($grant, array $options = []): AccessTokenInterface
                    {
                        return new AccessToken(['access_token' => 'access', 'refresh_token' => 'refresh', 'expires' => time() + 3600]);
                    }

                    public function getResourceOwner(AccessToken $token): ResourceOwnerInterface
                    {
                        return new GenericResourceOwner(['email' => $this->address], 'id');
                    }
                };
            }
        });

        $this->em = $container->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testAnAdministratorSignsInAsTheMailboxAndItBelongsToNobody(): void
    {
        $admin = $this->person('admin', true);
        $this->client->loginUser($admin);

        $form = $this->client->request('GET', '/admin/mailboxes/new');
        self::assertCount(2, $form->filter('[data-organisation-oauth-provider]'));

        $this->signIn('/oauth/google/connect?organisation=1&services[]=mail&services[]=send');

        self::assertResponseRedirects('/admin?section=mailboxes');

        $accounts = static::getContainer()->get(AccountRepository::class)->findBy(['email' => $this->address]);
        self::assertCount(1, $accounts);
        $account = $accounts[0];

        self::assertTrue($account->isOrganisation);
        self::assertTrue($account->managed);
        self::assertTrue($account->ownsLabels);
        self::assertSame('oauth2', $account->authType);
        self::assertNotSame($admin->id, $account->usr?->id, 'linked to the administrator who signed in');

        // The same mailbox again is refused, not doubled.
        $this->signIn('/oauth/google/connect?organisation=1&services[]=mail&services[]=send');
        self::assertCount(1, static::getContainer()->get(AccountRepository::class)->findBy(['email' => $this->address]));
    }

    public function testOnlyAnAdministratorSetsOneUp(): void
    {
        $this->client->loginUser($this->person('member'));

        $this->client->request('GET', '/oauth/google/connect?organisation=1');
        self::assertResponseStatusCodeSame(403);
    }

    public function testWhoeverManagesItSignsItInAgainAndNobodyElse(): void
    {
        $account = $this->organisationMailbox();
        $manager = $this->person('manager');
        $reader  = $this->person('reader');
        $this->share($account, $manager, true);
        $this->share($account, $reader, false);

        $this->client->loginUser($reader);
        $this->client->request('GET', '/oauth/google/connect?reconnect=' . $account->id);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($manager);
        $this->signIn('/oauth/google/connect?reconnect=' . $account->id);
        self::assertResponseRedirects('/settings/accounts');

        $this->em->clear();
        $account = $this->em->find(Account::class, $account->id);
        self::assertSame('access', $account?->oauthAccessToken);
        self::assertTrue($account->isOrganisation, 'still nobody\'s');
    }

    /** Connect, then come back from the provider with the state it was given. */
    private function signIn(string $connect): void
    {
        $this->client->request('GET', $connect);
        self::assertResponseRedirects();

        $location = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->client->request('GET', '/oauth/google/callback?code=c&state=' . rawurlencode((string) ($query['state'] ?? '')));
    }

    private function organisationMailbox(): Account
    {
        $holder = static::getContainer()->get(MailboxHolders::class)->holder($this->address);

        $account                   = new Account();
        $account->usr              = $holder;
        $account->email            = $this->address;
        $account->username         = $this->address;
        $account->authType         = 'oauth2';
        $account->oauthProvider    = 'google';
        $account->oauthAccessToken = 'dead';
        $account->managed          = true;
        $account->ownsLabels       = true;
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function share(Account $account, User $member, bool $manage): void
    {
        $row            = AccountAccess::forUser($account, $member);
        $row->mailRight = MailRight::Organize;
        $row->manage    = $manage;
        $this->em->persist($row);
        $this->em->flush();
    }

    private function person(string $tag, bool $admin = false): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'SignIn';
        $user->roles     = true === $admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
