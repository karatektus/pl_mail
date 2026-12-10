<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Exception\AccountIdentityMismatch;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use App\Service\OAuth\OAuthAccountLinker;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Send over SMTP" on a Microsoft account's row (#1067): off by default,
 * switched on through Microsoft's consent for SMTP.Send alone, switched off
 * with a post, and not there for an account that does not send through Graph.
 */
final class AccountSmtpSendTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $user instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->user = $user;
        $this->client->loginUser($user);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOffByDefaultAndSwitchingOnAsksMicrosoftForSmtpSendAlone(): void
    {
        $account = $this->microsoftAccount();

        $crawler = $this->client->request('GET', '/settings/accounts');
        $switch  = $crawler->filter('turbo-frame#account-smtp-send-' . $account->id . ' [data-account-smtp-send]');

        self::assertCount(1, $switch);
        self::assertSame('false', $switch->attr('aria-pressed'), 'Graph is the default');
        self::assertSame('false', $switch->attr('data-turbo'), 'the consent screen is a whole page');

        $this->client->request('GET', (string) $switch->attr('href'));

        self::assertResponseRedirects();

        $location = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $scopes = explode(' ', (string) ($query['scope'] ?? ''));

        self::assertContains('https://outlook.office.com/SMTP.Send', $scopes);
        self::assertContains('offline_access', $scopes);
        self::assertSame([], array_values(array_filter($scopes, static fn (string $s): bool => str_contains($s, 'graph.microsoft.com'))), 'one resource per request (AADSTS28000)');
        self::assertSame($account->email, $query['login_hint'] ?? null);

        $stored = $this->em->find(Account::class, $account->id);
        self::assertInstanceOf(Account::class, $stored);
        self::assertFalse($stored->sendsOverOutlookSmtp, 'on only once Microsoft has agreed');
    }

    public function testTheConsentTurnsItOnForTheSameMailboxOnly(): void
    {
        $account = $this->microsoftAccount();
        $linker  = static::getContainer()->get(OAuthAccountLinker::class);
        $token   = new AccessToken(['access_token' => 'outlook-office-token']);

        try {
            $linker->allowSmtpSend($account, 'somebody-else@outlook.com', $token);
            self::fail('consent from another mailbox is not consent for this one');
        } catch (AccountIdentityMismatch) {
            self::assertFalse($account->sendsOverOutlookSmtp);
        }

        $linker->allowSmtpSend($account, strtoupper((string) $account->email), $token);

        self::assertTrue($account->sendsOverOutlookSmtp);
        self::assertSame('test-access-token', $account->oauthAccessToken, 'the Graph token is not replaced by an outlook.office.com one');
    }

    public function testSwitchingOffIsAPostThatAnswersWithTheSwitch(): void
    {
        $account = $this->microsoftAccount();
        $account->sendsOverOutlookSmtp = true;
        $this->em->flush();

        $crawler = $this->client->request('GET', '/settings/accounts');
        $frame   = 'turbo-frame#account-smtp-send-' . $account->id;

        self::assertSame('true', $crawler->filter($frame . ' [data-account-smtp-send]')->attr('aria-pressed'));

        $token   = (string) $crawler->filter($frame . ' input[name=_token]')->attr('value');
        $crawler = $this->client->request('POST', '/settings/accounts/' . $account->id . '/smtp-send/off', ['_token' => $token]);

        self::assertResponseIsSuccessful();
        self::assertSame('false', $crawler->filter('[data-account-smtp-send]')->attr('aria-pressed'));

        $stored = $this->em->find(Account::class, $account->id);
        self::assertInstanceOf(Account::class, $stored);
        self::assertFalse($stored->sendsOverOutlookSmtp);
    }

    public function testAnImapAccountHasNoSuchSwitch(): void
    {
        $account = new Account();
        $account->usr            = $this->user;
        $account->email          = 'smtp-send-imap-' . uniqid('', true) . '@example.test';
        $account->username       = $account->email;
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/settings/accounts');

        self::assertCount(0, $crawler->filter('turbo-frame#account-smtp-send-' . $account->id));

        $this->client->request('POST', '/settings/accounts/' . $account->id . '/smtp-send/off', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/oauth/microsoft/connect?smtp=1&reconnect=' . $account->id);
        self::assertResponseStatusCodeSame(404);
    }

    private function microsoftAccount(): Account
    {
        $account                    = new Account();
        $account->usr               = $this->user;
        $account->email             = 'smtp-send-ms-' . uniqid('', true) . '@outlook.com';
        $account->username          = $account->email;
        $account->imapHost          = 'outlook.office365.com';
        $account->imapPort          = 993;
        $account->imapEncryption    = 'ssl';
        $account->authType          = AuthType::OAuth2->value;
        $account->oauthProvider     = 'microsoft';
        $account->oauthAccessToken  = 'test-access-token';
        $account->oauthRefreshToken = 'test-refresh-token';
        $account->oauthTokenExpiry  = new DateTimeImmutable('+1 day');
        $account->mailEnabled       = true;
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}
