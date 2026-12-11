<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\User\User;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use App\Repository\User\User\UserRepository;
use App\Service\OAuth\OrganisationTokens;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Admin → Team → Organisation sign-ins (#1083).
 *
 * Skips itself without the seeded admin, as the admin tests next door do.
 */
final class OrganisationSignInAdminTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;

    /** @var list<MockResponse> */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container = static::getContainer();
        $this->em  = $container->get(EntityManagerInterface::class);

        $admin = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->admin = $admin;
        $this->client->loginUser($admin);

        $container->set(OrganisationTokens::class, new OrganisationTokens(new MockHttpClient(fn (): MockResponse => array_shift($this->answers) ?? new MockResponse('{}', ['http_code' => 500]))));

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testWhileTeamFeaturesAreOffThePageIsNotThere(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('#admin-tree a[href="/admin?section=sign-ins"]'));

        $this->client->request('GET', '/admin/sign-ins');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/admin/sign-ins/create/microsoft');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMicrosoftSignInIsAddedAndItsSecretKeptOnEdit(): void
    {
        $this->teamOn();

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(1, $crawler->filter('#admin-tree a[href="/admin?section=sign-ins"]'));

        $this->submit('/admin/sign-ins/create/microsoft', [
            'name'     => 'Contoso',
            'tenant'   => 'contoso.onmicrosoft.com',
            'clientId' => 'app-id',
            'secret'   => 's3cret',
        ]);

        $signIn = $this->named('Contoso');
        self::assertSame([MailProvider::Microsoft, 'contoso.onmicrosoft.com', 'app-id', 's3cret', false], [$signIn->provider, $signIn->tenant, $signIn->clientId, $signIn->secret, $signIn->collections]);

        $edit = $this->client->request('GET', sprintf('/admin/sign-ins/%d/edit', $signIn->id));
        self::assertSame('', (string) $edit->filter('input[name="organisation_sign_in[secret]"]')->attr('value'), 'never drawn back');

        $this->submit(sprintf('/admin/sign-ins/%d/edit', $signIn->id), [
            'name'        => 'Contoso 365',
            'tenant'      => 'contoso.onmicrosoft.com',
            'clientId'    => 'app-id',
            'secret'      => '',
        ]);

        $signIn = $this->named('Contoso 365');
        self::assertSame(['s3cret', false], [$signIn->secret, $signIn->collections], 'kept; a Microsoft token says its own permissions');
        self::assertCount(0, $edit->filter('input[name="organisation_sign_in[collections]"]'));

        $list = $this->client->request('GET', '/admin/sign-ins');
        self::assertStringContainsString('0 mailboxes', $list->filter('[data-sign-in="Contoso 365"]')->text());
    }

    public function testAGoogleKeyMustBeAServiceAccountKey(): void
    {
        $this->teamOn();

        $crawler = $this->submit('/admin/sign-ins/create/google', ['name' => 'Workspace', 'secret' => '{"type":"authorized_user"}'], 422);
        self::assertStringContainsString('This is not a service account JSON key', $crawler->text());

        $this->submit('/admin/sign-ins/create/google', [
            'name'   => 'Workspace',
            'secret' => (string) json_encode(['type' => 'service_account', 'client_email' => 'plmail@p.iam.gserviceaccount.com', 'private_key' => "-----BEGIN PRIVATE KEY-----\nx"]),
        ]);

        self::assertSame('plmail@p.iam.gserviceaccount.com', $this->named('Workspace')->clientId);
    }

    public function testASignInInUseIsNotDeleted(): void
    {
        $this->teamOn();
        $signIn = $this->stored();

        $account                     = new Account();
        $account->usr                = $this->admin;
        $account->email              = 'support-' . uniqid('', true) . '@contoso.com';
        $account->username           = (string) $account->email;
        $account->authType           = 'oauth2';
        $account->oauthProvider      = 'microsoft';
        $account->imapHost           = '';
        $account->organisationSignIn = $signIn;
        $this->em->persist($account);
        $this->em->flush();

        $token = (string) $this->client->request('GET', '/admin/sign-ins')->filter('[data-sign-in="Contoso"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/admin/sign-ins/%d/delete', $signIn->id), ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('is used by 1 mailbox', (string) $this->client->getResponse()->getContent());

        // Read again: the request in between cleared the entity manager.
        $this->em->getConnection()->executeStatement('UPDATE account SET organisation_sign_in_id = NULL WHERE id = ?', [$account->id]);

        $this->client->request('POST', sprintf('/admin/sign-ins/%d/delete', $signIn->id), ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('is used by', (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        self::assertNull(self::getContainer()->get(OrganisationSignInRepository::class)->findOneByName('Contoso'));
    }

    public function testTheTestSaysWhatTheProviderAnswered(): void
    {
        $this->teamOn();
        $signIn = $this->stored();
        $url    = sprintf('/admin/sign-ins/%d/test', $signIn->id);

        $this->answers = [
            new MockResponse((string) json_encode(['access_token' => 't', 'expires_in' => 3600])),
            new MockResponse((string) json_encode(['error' => 'invalid_client', 'error_description' => 'Bad secret']), ['http_code' => 401]),
        ];

        $ok = $this->submitForm($url, 'organisation_sign_in_test', ['address' => 'support@contoso.com']);
        self::assertSame('ok', $ok->filter('[data-sign-in-result]')->attr('data-sign-in-result'));

        $refused = $this->submitForm($url, 'organisation_sign_in_test', ['address' => 'support@contoso.com']);
        self::assertSame('failed', $refused->filter('[data-sign-in-result]')->attr('data-sign-in-result'));
        self::assertStringContainsString('invalid_client — Bad secret', $refused->filter('[data-sign-in-result]')->text());
    }

    private function teamOn(): void
    {
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    private function stored(): OrganisationSignIn
    {
        $signIn           = new OrganisationSignIn(MailProvider::Microsoft, 'Contoso');
        $signIn->tenant   = 'contoso.onmicrosoft.com';
        $signIn->clientId = 'app-id';
        $signIn->secret   = 's3cret';
        $this->em->persist($signIn);
        $this->em->flush();

        return $signIn;
    }

    private function named(string $name): OrganisationSignIn
    {
        $this->em->clear();
        $signIn = self::getContainer()->get(OrganisationSignInRepository::class)->findOneByName($name);
        self::assertInstanceOf(OrganisationSignIn::class, $signIn);

        return $signIn;
    }

    /** @param array<string, string> $values */
    private function submit(string $url, array $values, int $status = 200): Crawler
    {
        return $this->submitForm($url, 'organisation_sign_in', $values, $status);
    }

    /** @param array<string, string> $values */
    private function submitForm(string $url, string $name, array $values, int $status = 200): Crawler
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $data = $crawler->filter(sprintf('form[name="%s"]', $name))->form()->getPhpValues();

        foreach ($values as $field => $value) {
            $data[$name][$field] = $value;
        }

        if ('' === ($values['collections'] ?? '')) {
            unset($data[$name]['collections']);
        }

        $result = $this->client->request('POST', $url, $data);
        self::assertResponseStatusCodeSame($status, (string) $this->client->getResponse()->getContent());

        return $result;
    }
}
