<?php

declare(strict_types=1);

namespace App\Tests\Controller\Auth;

use App\Entity\User\User;
use App\Repository\User\ApiToken\ApiTokenRepository;
use App\Service\User\DevicePairingService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\Turbo\TurboBundle;

/**
 * The browser sign-in for devices (#950): the app opens /device/connect, the
 * person signs in as on the web and confirms, the page hands a pairing code to
 * the app through `plmail://pair`, and the app redeems it with the secret
 * behind the challenge it opened the page with.
 */
final class DeviceConnectTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private ApiTokenRepository $tokens;

    protected function tearDown(): void
    {
        if (isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Behind the ordinary login, and remembered as where to go after it: that
     * is what lets two-factor and single sign-on work here with nothing of
     * their own.
     */
    public function testTheQuestionWaitsBehindTheLogin(): void
    {
        $client = $this->boot();
        [, $challenge] = self::pkce();

        $client->request('GET', '/device/connect?name=Pixel%208&challenge='.$challenge);

        self::assertResponseRedirects('/login');

        $client->loginUser($this->seedUser());
        $crawler = $client->request('GET', '/device/connect?name=Pixel%208&challenge='.$challenge);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Pixel 8', $crawler->filter('[data-testid="device-connect-question"]')->text());
    }

    public function testAPageWithoutAChallengeOffersNothingToConfirm(): void
    {
        $client = $this->boot();
        $client->loginUser($this->seedUser());

        $crawler = $client->request('GET', '/device/connect?name=Pixel%208&challenge=short');

        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $crawler->filter('[data-testid="device-connect-confirm"]')->count());
    }

    /** The whole flow, the way the app goes through it. */
    public function testConfirmingHandsTheAppACodeOnlyItsSecretRedeems(): void
    {
        $client = $this->boot();
        $user = $this->seedUser();
        $client->loginUser($user);
        [$verifier, $challenge] = self::pkce();

        $code = $this->confirm($client, $challenge);

        // Somebody else catching the link has the code, not the secret.
        $client->request(
            'POST',
            '/device/pair',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['code' => $code, 'deviceName' => 'Pixel 8', 'verifier' => 'not-the-secret']),
        );
        self::assertResponseStatusCodeSame(404);

        // And catching it spends it: the code is gone for everybody.
        $client->request(
            'POST',
            '/device/pair',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['code' => $code, 'deviceName' => 'Pixel 8', 'verifier' => $verifier]),
        );
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $this->tokens->findForUser($user));

        // A fresh one, redeemed by the app that made the challenge.
        $code = $this->confirm($client, $challenge);

        $client->request(
            'POST',
            '/device/pair',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['code' => $code, 'deviceName' => 'Pixel 8', 'verifier' => $verifier]),
        );

        self::assertResponseIsSuccessful();
        self::assertSame($user->email, json_decode((string) $client->getResponse()->getContent(), true)['username']);
        self::assertSame('Pixel 8', $this->tokens->findForUser($user)[0]->name);
    }

    public function testACodeFromTheBrowserIsRefusedWithoutTheSecret(): void
    {
        $client = $this->boot();
        $client->loginUser($this->seedUser());
        [, $challenge] = self::pkce();

        $code = $this->confirm($client, $challenge);

        $client->request(
            'POST',
            '/device/pair',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['code' => $code, 'deviceName' => 'Pixel 8']),
        );

        self::assertResponseStatusCodeSame(404);
    }

    /** A link alone mints nothing: confirming needs this page's token. */
    public function testConfirmingNeedsTheToken(): void
    {
        $client = $this->boot();
        $client->loginUser($this->seedUser());
        [, $challenge] = self::pkce();

        $client->request('POST', '/device/connect', ['_token' => 'forged', 'challenge' => $challenge]);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * With JavaScript, the answer is a stream the page follows itself, and
     * with sealed keys it finishes the link with a fragment only it holds.
     */
    public function testWithKeysThePageFinishesTheLinkItself(): void
    {
        $client = $this->boot();
        $client->loginUser($this->seedUser());
        [$verifier, $challenge] = self::pkce();
        $sealed = 'v1.'.base64_encode(random_bytes(12)).'.'.base64_encode(random_bytes(80));

        $crawler = $client->request('GET', '/device/connect?challenge='.$challenge);
        $client->request(
            'POST',
            '/device/connect',
            [
                '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value'),
                'challenge' => $challenge,
                'keys' => $sealed,
            ],
            server: ['HTTP_ACCEPT' => TurboBundle::STREAM_MEDIA_TYPE],
        );

        self::assertResponseIsSuccessful();

        $html = html_entity_decode((string) $client->getResponse()->getContent());

        self::assertStringContainsString('device--handoff', $html);
        self::assertStringNotContainsString($sealed, $html);
        self::assertSame(1, preg_match('/plmail:\/\/pair\?host=[^&]+&code=([A-Za-z0-9_-]+)/', $html, $match));

        $client->request(
            'POST',
            '/device/pair',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['code' => $match[1], 'deviceName' => 'Pixel 8', 'verifier' => $verifier]),
        );

        self::assertSame($sealed, json_decode((string) $client->getResponse()->getContent(), true)['keys'] ?? null);
    }

    /** A pairing QR code has no challenge and needs no secret, as before. */
    public function testAQrCodeStillPairsWithoutASecret(): void
    {
        $this->boot();
        $service = static::getContainer()->get(DevicePairingService::class);

        ['code' => $code] = $service->issue($this->seedUser());

        self::assertNotNull($service->redeem($code, 'Pixel 8', 'ignored'));
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    /** Confirms on the page, without JavaScript, and returns the code it hands over. */
    private function confirm(KernelBrowser $client, string $challenge): string
    {
        $crawler = $client->request('GET', '/device/connect?name=Pixel%208&challenge='.$challenge);
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        $client->request('POST', '/device/connect', ['_token' => $token, 'challenge' => $challenge]);

        self::assertResponseStatusCodeSame(303);

        $location = (string) $client->getResponse()->headers->get('Location');

        self::assertStringStartsWith('plmail://pair?host=', $location);
        self::assertSame(1, preg_match('/[?&]code=([A-Za-z0-9_-]+)/', $location, $match));

        return $match[1];
    }

    /** @return array{string, string} a verifier and its S256 challenge, as the app makes them */
    private static function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [$verifier, $challenge];
    }

    private function boot(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->tokens = $container->get(ApiTokenRepository::class);

        $this->connection->beginTransaction();

        return $client;
    }

    private function seedUser(): User
    {
        $user = new User();
        $user->email = 'device-connect-'.uniqid('', true).'@example.test';
        $user->nameFirst = 'Device';
        $user->nameLast = 'Connect';
        $user->roles = ['ROLE_USER'];
        $user->password = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
