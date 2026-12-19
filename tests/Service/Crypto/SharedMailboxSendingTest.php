<?php

declare(strict_types=1);

namespace App\Tests\Service\Crypto;

use App\Domain\Enum\Crypto\AddressKeyOrigin;
use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\UserKey;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Crypto\AutocryptHeader;
use App\Service\Crypto\RecipientKeys;
use App\Service\Crypto\SealGuard;
use App\Service\Crypto\SendingKey;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Sending from a shared mailbox (#1034): it signs, encrypts to itself and
 * says its key in Autocrypt with a key of its own, and nobody's personal key
 * stands in for it. The browser signs; what is pinned here is which key the
 * server names, and what it refuses when a message was signed with another.
 */
final class SharedMailboxSendingTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $owner;
    private User $member;
    private Account $mailbox;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();

        $this->owner  = $this->person('owner');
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

        // The owner's personal key for the address, and the member's own key
        // for it too: neither may sign for the mailbox once it has a key.
        $this->addressKey($this->owner, $this->mailbox->email, 'a');
        $this->addressKey($this->member, $this->mailbox->email, 'b');
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testWithoutAMailboxKeyOnlyTheOwnerSignsWithTheirOwn(): void
    {
        $keys = $this->service(SendingKey::class);

        self::assertSame(str_repeat('a', 40), $keys->forSender($this->owner, $this->mailbox, $this->mailbox->email)?->fingerprint);
        self::assertNull($keys->forSender($this->member, $this->mailbox, $this->mailbox->email), 'a member\'s own key never signs for the mailbox');

        $sender = $this->service(RecipientKeys::class)->sender($this->member, $this->mailbox, $this->mailbox->email);
        self::assertNull($sender['fingerprint']);
        self::assertSame($this->mailbox->id, $sender['mailbox'], 'the composer is told it is a shared mailbox, and so falls back to nothing');
        self::assertNull($this->service(RecipientKeys::class)->sender($this->owner, $this->mailbox, $this->mailbox->email)['mailbox']);
    }

    public function testAMailboxWithAKeySendsWithItWhoeverWrites(): void
    {
        $this->mailboxKey('c');
        $keys = $this->service(SendingKey::class);

        foreach ([$this->owner, $this->member] as $writer) {
            $sender = $this->service(RecipientKeys::class)->sender($writer, $this->mailbox, $this->mailbox->email);

            self::assertSame(str_repeat('c', 40), $sender['fingerprint']);
            self::assertSame($this->mailbox->id, $sender['mailbox']);
            self::assertNull($sender['smime']);
        }

        self::assertSame(str_repeat('c', 40), $keys->forMail($this->mailbox, $this->mailbox->email)?->fingerprint);

        // Mail to the mailbox itself is encrypted to its key: the Sent copy.
        $own = $this->service(RecipientKeys::class)->describe($this->member, [$this->mailbox->email], false, $this->mailbox)[0];
        self::assertTrue($own['own']);
        self::assertSame(str_repeat('c', 40), $own['key']['fingerprint'] ?? null);
    }

    public function testTheAutocryptHeaderCarriesTheMailboxsKey(): void
    {
        $this->owner->autocryptHeader = true;
        $key                          = $this->mailboxKey('c', "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nbWFpbGJveA==\n-----END PGP PUBLIC KEY BLOCK-----\n");

        $header = $this->service(AutocryptHeader::class)->for($this->mailbox, $this->mailbox->email);

        self::assertSame(sprintf('addr=%s; keydata=%s', strtolower($this->mailbox->email), base64_encode('mailbox')), $header);
        self::assertSame(str_repeat('c', 40), $key->fingerprint);
    }

    public function testASealMustBeSignedWithTheMailboxsCurrentKey(): void
    {
        $guard = $this->service(SealGuard::class);

        self::assertNull($guard->mailboxSignerRefusal($this->mailbox, SealGuard::SCHEME_PGP, SealGuard::KIND_SIGNED, str_repeat('b', 40)), 'no mailbox key, nothing to hold it to');

        $this->mailboxKey('c');

        self::assertNotNull($guard->mailboxSignerRefusal($this->mailbox, SealGuard::SCHEME_PGP, SealGuard::KIND_SIGNED, str_repeat('a', 40)));
        self::assertNotNull($guard->mailboxSignerRefusal($this->mailbox, SealGuard::SCHEME_PGP, SealGuard::KIND_ENCRYPTED, str_repeat('b', 40)));
        self::assertNull($guard->mailboxSignerRefusal($this->mailbox, SealGuard::SCHEME_PGP, SealGuard::KIND_SIGNED, str_repeat('C', 40)));
        self::assertNull($guard->mailboxSignerRefusal($this->mailbox, SealGuard::SCHEME_PGP, SealGuard::KIND_PLAIN, ''));

        // Its own address counts as encrypted to when the mailbox's key was used.
        self::assertNull($guard->keyRefusal($this->owner, [strtolower($this->mailbox->email)], [str_repeat('c', 40)], SealGuard::SCHEME_PGP, $this->mailbox));
        self::assertNotNull($guard->keyRefusal($this->owner, [strtolower($this->mailbox->email)], [str_repeat('a', 40)], SealGuard::SCHEME_PGP, $this->mailbox));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        return static::getContainer()->get($class);
    }

    private function mailboxKey(string $fill, ?string $public = null): MailboxKey
    {
        $key = new MailboxKey($this->mailbox, str_repeat($fill, 40), $public ?? self::armored('PUBLIC KEY BLOCK'), self::armored('PRIVATE KEY BLOCK'), MailboxKeyOrigin::Generated, null, null, null);
        $this->em->persist($key);
        $this->em->flush();

        return $key;
    }

    private function addressKey(User $user, string $email, string $fill): AddressKey
    {
        $userKey = new UserKey($user, 'wrapped-user-key');
        $this->em->persist($userKey);

        $key = new AddressKey($user, $userKey, str_repeat($fill, 40), self::armored('PUBLIC KEY BLOCK'), self::armored('PRIVATE KEY BLOCK'), 'sealed-token', AddressKeyOrigin::Generated, null, null);
        $this->em->persist($key->bind($email, true));
        $this->em->persist($key);

        return $key;
    }

    private function person(string $name): User
    {
        $user            = new User();
        $user->email     = uniqid($name . '-', true) . '@plmail.test';
        $user->nameFirst = ucfirst($name);
        $user->nameLast  = 'Sends';
        $user->roles     = [User::ROLE_USER];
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
