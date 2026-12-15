<?php

declare(strict_types=1);

namespace App\Tests\Controller\Crypto;

use App\Domain\Enum\Crypto\AddressKeyOrigin;
use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\UserKey;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Service\System\InstanceSwitches;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Shared mailbox keys over HTTP (#1032): the receiving key a browser makes on
 * unlocking, the owner's prompt and their hand-over, and what the admin's
 * access page shows and serves. The rules themselves are MailboxKeysTest's.
 */
final class MailboxKeyEndpointsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $owner;
    private User $admin;
    private User $member;
    private Account $mailbox;
    private UserKey $ownerUserKey;
    private AddressKey $ownerKey;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');
        $container->get('cache.rate_limiter')->clear();

        $this->owner  = $this->person('owner');
        $this->admin  = $this->person('admin', admin: true);
        $this->member = $this->person('member');

        $this->mailbox              = new Account();
        $this->mailbox->usr         = $this->owner;
        $this->mailbox->email       = uniqid('desk-', true) . '@example.test';
        $this->mailbox->username    = $this->mailbox->email;
        $this->mailbox->imapHost    = 'imap.example.test';
        $this->mailbox->authType    = 'password';
        $this->mailbox->mailEnabled = true;
        $this->mailbox->managed     = true;
        $this->em->persist($this->mailbox);

        $this->ownerUserKey = new UserKey($this->owner, 'wrapped-user-key');
        $this->em->persist($this->ownerUserKey);

        $this->ownerKey = new AddressKey($this->owner, $this->ownerUserKey, str_repeat('a', 40), self::armored('PUBLIC KEY BLOCK'), self::armored('PRIVATE KEY BLOCK'), 'sealed', AddressKeyOrigin::Generated, null, null);
        $this->em->persist($this->ownerKey->bind($this->mailbox->email, true));
        $this->em->persist($this->ownerKey);

        $access            = AccountAccess::forUser($this->mailbox, $this->member);
        $access->mailRight = MailRight::Read;
        $access->sendRight = SendRight::None;
        $this->em->persist($access);
        $this->em->flush();

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** One per user key: a second would leave copies wrapped to the wrong one. */
    public function testABrowserMakesOneReceivingKeyPerUserKey(): void
    {
        $this->client->loginUser($this->owner);

        $state = $this->post('/keyring/receiving-key', $this->receivingKey('1'));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $state['receivingKeys']);
        self::assertSame($this->ownerUserKey->id, $state['receivingKeys'][0]['userKeyId']);

        $this->post('/keyring/receiving-key', $this->receivingKey('2'));
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * The owner is told, through the keyring state every page loads, that
     * their key is wanted — and once it is handed over the request is gone
     * and the key belongs to the mailbox.
     */
    public function testTheOwnerIsPromptedAndHandsTheirKeyOver(): void
    {
        $this->client->loginUser($this->owner);

        $page = $this->client->request('GET', '/settings/encryption');
        self::assertCount(1, $page->filter('[data-mailbox-key-request][hidden]'), 'the prompt is there, hidden until the state asks');
        self::assertSame($this->mailbox->email, $this->state()['mailboxKeyRequests'][0]['address']);

        $state = $this->post('/keyring/receiving-key', $this->receivingKey('1'));
        self::assertCount(1, $state['mailboxKeyRequests']);
        self::assertSame([$this->ownerKey->id], $state['mailboxKeyRequests'][0]['addressKeyIds']);

        $holders = array_column($state['mailboxKeyRequests'][0]['holders'], 'userId');
        self::assertContains($this->owner->id, $holders);
        self::assertNotContains($this->member->id, $holders, 'only holders with a receiving key are offered');

        $state = $this->post('/keyring/mailbox-keys/adopt', [
            'accountId' => $this->mailbox->id,
            'keys'      => [['addressKeyId' => $this->ownerKey->id, 'privateKey' => self::armored('PRIVATE KEY BLOCK')]],
            'copies'    => [[
                'fingerprint'    => str_repeat('a', 40),
                'userId'         => $this->owner->id,
                'receivingKeyId' => $state['receivingKeys'][0]['id'],
                'wrapped'        => self::armored('MESSAGE'),
            ]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $state['mailboxKeyRequests']);
        self::assertCount(1, $state['mailboxKeys']);
        self::assertSame($this->mailbox->id, $state['mailboxKeys'][0]['accountId']);
        self::assertNotContains($this->mailbox->email, $state['addresses']);
        self::assertSame([], $this->state()['mailboxKeyRequests']);
    }

    public function testNobodyButTheOwnerIsPrompted(): void
    {
        $this->client->loginUser($this->member);

        self::assertSame([], $this->state()['mailboxKeyRequests']);
    }

    /** The access page says who has to act, and lists every holder once there is a key. */
    public function testTheAccessPageShowsTheKeyAndItsHolders(): void
    {
        $this->client->loginUser($this->admin);

        $page = $this->client->request('GET', sprintf('/admin/mailboxes/%d/access', $this->mailbox->id));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-mailbox-key-waiting="owner"]'));

        $this->client->request('GET', sprintf('/admin/mailboxes/%d/key', $this->mailbox->id));
        self::assertResponseIsSuccessful();
        $state = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('owner', $state['waiting']);
        self::assertSame([$this->mailbox->email], $state['addresses']);

        // The owner hands it over…
        $this->client->loginUser($this->owner);
        $owned = $this->post('/keyring/receiving-key', $this->receivingKey('1'));
        $this->post('/keyring/mailbox-keys/adopt', [
            'accountId' => $this->mailbox->id,
            'keys'      => [['addressKeyId' => $this->ownerKey->id, 'privateKey' => self::armored('PRIVATE KEY BLOCK')]],
            'copies'    => [['fingerprint' => str_repeat('a', 40), 'userId' => $this->owner->id, 'receivingKeyId' => $owned['receivingKeys'][0]['id'], 'wrapped' => self::armored('MESSAGE')]],
        ]);
        self::assertResponseIsSuccessful();

        // …and the admin sees who holds it and who still waits.
        $this->client->loginUser($this->admin);
        $page = $this->client->request('GET', sprintf('/admin/mailboxes/%d/access', $this->mailbox->id));

        self::assertCount(1, $page->filter(sprintf('[data-mailbox-key-active="%s"]', str_repeat('a', 40))));
        self::assertCount(1, $page->filter(sprintf('[data-mailbox-key-holder="%d"][data-mailbox-key-holder-state="holds"]', $this->owner->id)));
        self::assertCount(1, $page->filter(sprintf('[data-mailbox-key-holder="%d"][data-mailbox-key-holder-state="no_key"]', $this->member->id)));
        self::assertCount(1, $page->filter('[data-mailbox-key-not-held]'));

        $this->client->request('GET', sprintf('/admin/mailboxes/%d/key.asc', $this->mailbox->id));
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('-----BEGIN PGP PUBLIC KEY BLOCK-----', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Publishing in the Web Key Directory from the access page (#1035): the
     * mailbox's addresses on the installation's domains, switched on and off
     * by an administrator only.
     */
    public function testAnAdminPutsTheMailboxsKeyInTheWebKeyDirectory(): void
    {
        $address                    = uniqid('desk-', true) . '@plmail.test';
        $this->mailbox->email       = $address;
        $this->mailbox->username    = $address;
        $this->em->persist(new MailboxKey($this->mailbox, str_repeat('c', 40), self::armored('PUBLIC KEY BLOCK'), self::armored('PRIVATE KEY BLOCK'), MailboxKeyOrigin::Generated, null, null, $this->admin));
        $this->em->flush();

        $this->client->loginUser($this->owner);
        $this->client->request('POST', sprintf('/admin/mailboxes/%d/key/wkd', $this->mailbox->id), ['publish' => '1']);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->admin);
        $page = $this->client->request('GET', sprintf('/admin/mailboxes/%d/access', $this->mailbox->id));
        $form = $page->filter('[data-mailbox-key-wkd="off"]');

        self::assertCount(1, $form);
        self::assertStringContainsString($address, $form->text());

        $page = $this->client->request('POST', sprintf('/admin/mailboxes/%d/key/wkd', $this->mailbox->id), [
            '_token'  => $form->filter('input[name="_token"]')->attr('value'),
            'publish' => '1',
        ]);

        self::assertCount(1, $page->filter('[data-mailbox-key-wkd="on"]'));
        $this->em->clear();
        self::assertSame([$address], $this->em->find(Account::class, $this->mailbox->id)?->wkdPublished);

        $this->client->request('POST', sprintf('/admin/mailboxes/%d/key/wkd', $this->mailbox->id), [
            '_token'  => $page->filter('[data-mailbox-key-wkd] input[name="_token"]')->attr('value'),
            'publish' => '0',
        ]);
        $this->em->clear();
        self::assertSame([], $this->em->find(Account::class, $this->mailbox->id)?->wkdPublished);
    }

    public function testTheKeyEndpointsAreAdminsOnly(): void
    {
        $this->client->loginUser($this->owner);

        $this->client->request('GET', sprintf('/admin/mailboxes/%d/key', $this->mailbox->id));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/mailbox-keys/pending');
        self::assertResponseStatusCodeSame(403);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function state(): array
    {
        $this->client->request('GET', '/keyring');
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function receivingKey(string $fill): array
    {
        return [
            'userKeyId'   => $this->ownerUserKey->id,
            'fingerprint' => str_repeat($fill, 40),
            'publicKey'   => self::armored('PUBLIC KEY BLOCK'),
            'privateKey'  => self::armored('PRIVATE KEY BLOCK'),
            'token'       => 'v1.' . base64_encode(random_bytes(12)) . '.' . base64_encode(random_bytes(48)),
        ];
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        $csrf = (string) $this->client->request('GET', '/settings/encryption')
            ->filter('[data-crypto--keyring-csrf-value]')->attr('data-crypto--keyring-csrf-value');

        $this->client->request('POST', $path, server: [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $csrf,
        ], content: json_encode($body, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function person(string $name, bool $admin = false): User
    {
        $user            = new User();
        $user->email     = uniqid($name . '-', true) . '@plmail.test';
        $user->nameFirst = ucfirst($name);
        $user->nameLast  = 'Keys';
        $user->roles     = true === $admin ? [User::ROLE_USER, User::ROLE_ADMIN] : [User::ROLE_USER];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private static function armored(string $kind): string
    {
        return sprintf("-----BEGIN PGP %s-----\n\nbm9uc2Vuc2U=\n-----END PGP %s-----\n", $kind, $kind);
    }
}
