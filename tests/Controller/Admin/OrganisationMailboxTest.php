<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Health\HealthIssueKind;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use App\Service\Health\AccountHealthInspector;
use App\Service\OAuth\OrganisationTokens;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A Google Workspace mailbox added for somebody through an organisation
 * sign-in (#1084): asked for as the address first, then a managed Gmail
 * account whose tokens come from the sign-in, with no reconnect of its own.
 *
 * Skips itself without the seeded admin, as the admin tests next door do.
 */
final class OrganisationMailboxTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $person;
    private OrganisationSignIn $signIn;

    /** @var list<array{url: string, body: string}> */
    private array $tokenRequests = [];

    /** @var list<MockResponse> */
    private array $tokenAnswers = [];

    /** @var list<string> Graph URLs asked for */
    private array $graph = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container = static::getContainer();

        // Graph, before anything builds it: a mailbox the app may not read
        // is refused, anything else answers.
        $container->set('graph.client', new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->graph[] = $url;

            return str_contains($url, 'nobody%40contoso.com')
                ? new MockResponse((string) json_encode(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access to OData is disabled.']]), ['http_code' => 403])
                : new MockResponse((string) json_encode(['id' => 'inbox', 'value' => []]));
        }));
        $this->em  = $container->get(EntityManagerInterface::class);

        $admin = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->client->loginUser($admin);

        $container->set(OrganisationTokens::class, new OrganisationTokens(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->tokenRequests[] = ['url' => $url, 'body' => (string) $options['body']];

            return array_shift($this->tokenAnswers) ?? new MockResponse('{}', ['http_code' => 500]);
        })));
        // Send-as addresses and push: Gmail answers nothing in particular.
        $container->set('gmail.client', new MockHttpClient(static fn (): MockResponse => new MockResponse('{}')));

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);

        $this->person            = new User();
        $this->person->email     = 'pat-' . uniqid('', true) . '@example.test';
        $this->person->nameFirst = 'Pat';
        $this->person->nameLast  = 'Person';
        $this->person->roles     = ['ROLE_USER'];
        $this->person->password  = 'x';
        $this->em->persist($this->person);

        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($private);
        openssl_pkey_export($private, $pem);

        $this->signIn              = new OrganisationSignIn(MailProvider::Google, 'Workspace');
        $this->signIn->clientId    = 'plmail@p.iam.gserviceaccount.com';
        $this->signIn->secret      = (string) json_encode(['type' => 'service_account', 'client_email' => 'plmail@p.iam.gserviceaccount.com', 'private_key' => $pem]);
        $this->signIn->collections = false;
        $this->em->persist($this->signIn);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    /**
     * A mailbox through an organisation sign-in belongs to the organisation:
     * it is set up under Team → Mailboxes, never for one person, and only
     * while team features are on and there is a sign-in to go through.
     */
    public function testItIsOfferedUnderTeamOnlyAndNeverForAPerson(): void
    {
        $page = $this->client->request('GET', sprintf('/admin/users/%d/edit', $this->person->id));
        self::assertCount(0, $page->filter('[data-user-mailbox-add-organisation]'));
        $this->client->request('GET', sprintf('/admin/users/%d/mailboxes/new/organisation', $this->person->id));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/admin/mailboxes/new/sign-in');
        self::assertResponseIsSuccessful();

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->client->request('GET', '/admin/mailboxes/new/sign-in');
        self::assertResponseStatusCodeSame(404);
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);

        $this->em->getConnection()->executeStatement('DELETE FROM organisation_sign_in');
        $this->client->request('GET', '/admin/mailboxes/new/sign-in');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMailboxIsAddedAsTheAddressAndTiedToTheSignIn(): void
    {
        $this->tokenAnswers = [new MockResponse((string) json_encode(['access_token' => 'ya29.token', 'expires_in' => 3600]))];

        $this->submit(['address' => 'Support@Example.com'], 200);

        self::assertCount(1, $this->tokenRequests, 'asked once, before anything was stored');
        parse_str($this->tokenRequests[0]['body'], $form);
        $claims = json_decode((string) base64_decode(strtr(explode('.', (string) $form['assertion'])[1], '-_', '+/'), false), true);
        self::assertSame('support@example.com', $claims['sub']);

        $this->em->clear();
        $account = $this->em->getRepository(Account::class)->findOneBy(['email' => 'support@example.com', 'organisationSignIn' => $this->signIn->id]);
        self::assertInstanceOf(Account::class, $account);
        self::assertTrue($account->isOrganisation, 'nobody owns it');
        self::assertSame(['oauth2', 'google', 'Workspace', true, null, 'ya29.token'], [
            $account->authType, $account->oauthProvider, $account->organisationSignIn?->name, $account->managed, $account->oauthRefreshToken, $account->oauthAccessToken,
        ]);
        self::assertSame([true, true, false, false, false], [$account->mailEnabled, $account->sendEnabled, $account->calendarEnabled, $account->contactsEnabled, $account->tasksEnabled], 'no collections granted');

        $page = $this->client->request('GET', '/admin/mailboxes');
        self::assertCount(1, $page->filter(sprintf('[data-admin-mailbox="%d"]', $account->id)));
    }

    public function testARefusalIsSaidOnTheFormAndNothingIsStored(): void
    {
        $this->tokenAnswers = [new MockResponse((string) json_encode(['error' => 'unauthorized_client', 'error_description' => 'Client is unauthorized to retrieve access tokens using this method.']), ['http_code' => 401])];

        $crawler = $this->submit(['address' => 'support@example.com'], 422);

        self::assertStringContainsString('unauthorized_client', $crawler->text());
        self::assertSame(0, $this->em->getRepository(Account::class)->count(['email' => 'support@example.com']));
        self::assertSame(0, $this->em->getRepository(User::class)->count(['mailboxHolder' => true, 'nameFirst' => 'support@example.com']), 'no holder left behind');
    }

    public function testARefusedSignInLaterAsksForAnAdministratorNotASignIn(): void
    {
        $account                        = new Account();
        $account->usr                   = $this->person;
        $account->email                 = 'support@example.com';
        $account->username              = 'support@example.com';
        $account->authType              = 'oauth2';
        $account->oauthProvider         = 'google';
        $account->imapHost              = 'imap.gmail.com';
        $account->organisationSignIn    = $this->signIn;
        $this->em->persist($account);
        $this->em->flush();

        $inspector = self::getContainer()->get(AccountHealthInspector::class);
        self::assertNull($inspector->inspectAccount($account), 'no refresh token is not a fault here');

        $account->oauthLastRefreshError = 'unauthorized_client: No delegation';
        $issue = $inspector->inspectAccount($account);

        self::assertSame(HealthIssueKind::AccountOrganisationSignInRefused, $issue?->kind);
        self::assertSame([], $issue->repairs);
        self::assertSame('Workspace', $issue->bodyParams['%signIn%']);
    }

    public function testAMicrosoftSharedMailboxIsReadBeforeItIsAdded(): void
    {
        $microsoft           = new OrganisationSignIn(MailProvider::Microsoft, 'Contoso');
        $microsoft->tenant   = 'contoso.onmicrosoft.com';
        $microsoft->clientId = 'app-id';
        $microsoft->secret   = 's3cret';
        $this->em->persist($microsoft);
        $this->em->flush();

        $jwt = 'h.' . rtrim(strtr(base64_encode((string) json_encode(['roles' => ['Mail.ReadWrite', 'Mail.Send', 'Calendars.ReadWrite']])), '+/', '-_'), '=') . '.s';
        $this->tokenAnswers = [
            new MockResponse((string) json_encode(['access_token' => $jwt, 'expires_in' => 3600])),
            new MockResponse((string) json_encode(['access_token' => $jwt, 'expires_in' => 3600])),
        ];


        $refused = $this->submit(['signIn' => (string) $microsoft->id, 'address' => 'nobody@contoso.com'], 422);
        self::assertStringContainsString('ErrorAccessDenied', $refused->text());

        $this->submit(['signIn' => (string) $microsoft->id, 'address' => 'support@contoso.com'], 200);
        self::assertContains('https://graph.microsoft.com/v1.0/users/support%40contoso.com/mailFolders/inbox?$select=id', $this->graph, implode(' ', $this->graph));
        self::assertSame([], array_values(array_filter($this->graph, static fn (string $url): bool => str_contains($url, '/me/') || str_ends_with($url, '/me'))), 'nothing asks for /me');

        $this->em->clear();
        $account = $this->em->getRepository(Account::class)->findOneBy(['email' => 'support@contoso.com']);
        self::assertInstanceOf(Account::class, $account);
        self::assertSame(['microsoft', 'Contoso', null], [$account->oauthProvider, $account->organisationSignIn?->name, $account->imapHost ?: null]);
        self::assertSame([true, true, true, false], [$account->mailEnabled, $account->sendEnabled, $account->calendarEnabled, $account->contactsEnabled], 'calendars from the app\'s roles');
        self::assertFalse($account->offers(\App\Domain\Enum\Account\AccountService::Tasks), 'To Do is a person\'s');
    }

    /** @param array<string, string> $values */
    private function submit(array $values, int $status): Crawler
    {
        $url     = '/admin/mailboxes/new/sign-in';
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $data = $crawler->filter('form[name="organisation_mailbox"]')->form()->getPhpValues();
        $data['organisation_mailbox']['signIn'] = (string) $this->signIn->id;

        foreach ($values as $field => $value) {
            $data['organisation_mailbox'][$field] = $value;
        }

        $result = $this->client->request('POST', $url, $data);
        self::assertResponseStatusCodeSame($status, substr((string) $this->client->getResponse()->getContent(), 0, 2000));

        return $result;
    }
}
