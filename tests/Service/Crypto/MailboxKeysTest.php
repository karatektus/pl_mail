<?php

declare(strict_types=1);

namespace App\Tests\Service\Crypto;

use App\Domain\Enum\Crypto\AddressKeyOrigin;
use App\Domain\Enum\Crypto\AddressKeyStatus;
use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Crypto\MailboxKeyStatus;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Exception\KeyringRefused;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\MailboxKeyCopy;
use App\Entity\Crypto\ReceivingKey;
use App\Entity\Crypto\UserKey;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Service\Crypto\Keyring;
use App\Service\Crypto\MailboxKeys;
use App\Service\Mail\SharedMailboxReach;
use App\Service\System\InstanceSwitches;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The rules for shared mailbox keys (#1032) that a browser cannot be trusted
 * to keep: who holds a key, who may hand it over and to whom, and who loses
 * it. The browser does the cryptography, so the blobs here are well-formed
 * nonsense; what is pinned is what the server takes and refuses.
 */
final class MailboxKeysTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private MailboxKeys $keys;
    private User $owner;
    private User $admin;
    private User $member;
    private Account $mailbox;
    private AddressKey $ownerKey;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->keys       = $container->get(MailboxKeys::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        // Nobody else's admin role decides who holds a key here.
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            if (true === in_array(User::ROLE_ADMIN, $user->getRoles(), true)) {
                $user->removeRole(User::ROLE_ADMIN);
            }
        }

        $this->owner  = $this->person('owner');
        $this->admin  = $this->person('admin', admin: true);
        $this->member = $this->person('member');

        $this->mailbox                 = new Account();
        $this->mailbox->usr            = $this->owner;
        $this->mailbox->email          = uniqid('desk-', true) . '@example.test';
        $this->mailbox->username       = $this->mailbox->email;
        $this->mailbox->imapHost       = 'imap.example.test';
        $this->mailbox->authType       = 'password';
        $this->mailbox->mailEnabled    = true;
        $this->mailbox->managed        = true;
        $this->em->persist($this->mailbox);

        $this->ownerKey = $this->addressKey($this->owner, $this->mailbox->email, 'a');
        $this->em->flush();

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
        $this->keys->reset();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheOwnerAdminsAndMembersHoldTheKeyAndOthersDoNot(): void
    {
        $outsider = $this->person('outsider');
        $this->share($this->member);

        self::assertTrue($this->keys->isHolder($this->owner, $this->mailbox));
        self::assertTrue($this->keys->isHolder($this->admin, $this->mailbox));
        self::assertTrue($this->keys->isHolder($this->member, $this->mailbox));
        self::assertFalse($this->keys->isHolder($outsider, $this->mailbox));
    }

    /** The owner is asked once the mailbox is shared, and only while it has no key. */
    public function testTheOwnerIsAskedForTheirKeyOnceTheMailboxIsShared(): void
    {
        self::assertSame([], $this->keys->requestsFor($this->owner));

        $this->share($this->member);
        $this->keys->reset();

        $requests = $this->keys->requestsFor($this->owner);
        self::assertCount(1, $requests);
        self::assertSame($this->mailbox, $requests[0]['account']);
        self::assertSame([$this->ownerKey], $requests[0]['addressKeys']);
        self::assertSame('owner', $this->keys->overview($this->mailbox)['waiting']);

        $this->adopt();

        self::assertSame([], $this->keys->requestsFor($this->owner));
        self::assertNull($this->keys->overview($this->mailbox)['waiting']);
    }

    /**
     * Adopted, the owner's key becomes the mailbox's, their own is put away,
     * and their keyring no longer covers the address — so nothing makes them
     * a second personal key for it.
     */
    public function testAdoptingMovesTheOwnersKeyToTheMailbox(): void
    {
        $this->share($this->member);
        $receiving = $this->receivingKey($this->member);

        $this->adopt([$this->copy($receiving, 'a')]);

        $keys = $this->keys->overview($this->mailbox)['keys'];
        self::assertCount(1, $keys);
        self::assertSame(str_repeat('a', 40), $keys[0]->fingerprint);
        self::assertSame(MailboxKeyOrigin::Adopted, $keys[0]->origin);
        self::assertSame(MailboxKeyStatus::Active, $keys[0]->status);
        self::assertSame(AddressKeyStatus::Obsolete, $this->ownerKey->status);
        self::assertNotContains($this->mailbox->email, static::getContainer()->get(Keyring::class)->keyedAddresses($this->owner));
        self::assertCount(1, $this->keys->copiesFor($this->member));
    }

    public function testOnlyTheOwnerAdoptsAndOnlyTheirOwnKeys(): void
    {
        $this->share($this->member);
        $this->receivingKey($this->member);

        $this->assertRefused(fn () => $this->keys->adopt($this->member, $this->mailbox, [['addressKeyId' => $this->ownerKey->id, 'privateKey' => self::armored('PRIVATE KEY BLOCK')]], []));

        $other = $this->addressKey($this->member, 'member-own@example.test', 'b');
        $this->em->flush();
        $this->assertRefused(fn () => $this->adopt(addressKey: $other));
    }

    /** A key nobody could open would be worse than none. */
    public function testAdoptingWithoutTheOwnersOwnCopyIsRefused(): void
    {
        $this->share($this->member);
        $receiving = $this->receivingKey($this->member);
        $this->receivingKey($this->owner);

        $this->assertRefused(fn () => $this->keys->adopt($this->owner, $this->mailbox, [
            ['addressKeyId' => $this->ownerKey->id, 'privateKey' => self::armored('PRIVATE KEY BLOCK')],
        ], [$this->copy($receiving, 'a')]));

        self::assertSame([], $this->keys->overview($this->mailbox)['keys']);
    }

    public function testACopyForSomebodyWhoDoesNotHoldTheMailboxIsRefused(): void
    {
        $this->share($this->member);
        $outsider = $this->receivingKey($this->person('outsider'));

        $this->assertRefused(fn () => $this->adopt([$this->copy($outsider, 'a')]));
    }

    /** While the owner has a key, a second one would split the mailbox's mail. */
    public function testAnAdminMakesAKeyOnlyWhereTheOwnerHasNone(): void
    {
        $this->share($this->member);
        $adminReceiving = $this->receivingKey($this->admin);

        $this->assertRefused(fn (): MailboxKey => $this->create($this->admin, $adminReceiving, 'c'));

        $this->ownerKey->markObsolete();
        $this->em->remove($this->ownerKey);
        $this->em->flush();
        $this->keys->reset();

        self::assertSame('admin', $this->keys->overview($this->mailbox)['waiting']);
        $this->assertRefused(fn (): MailboxKey => $this->create($this->member, $this->receivingKey($this->member), 'c'));

        $key = $this->create($this->admin, $adminReceiving, 'c');

        self::assertSame(MailboxKeyOrigin::Generated, $key->origin);
        self::assertSame(MailboxKeyStatus::Active, $key->status);
        self::assertNull($this->keys->overview($this->mailbox)['waiting']);
    }

    /** Replacing keeps the old key, so old mail still opens. */
    public function testReplacingAKeyKeepsTheOldOne(): void
    {
        $this->share($this->member);
        $adminReceiving = $this->receivingKey($this->admin);
        $this->adopt([$this->copy($adminReceiving, 'a')]);

        $this->create($this->admin, $adminReceiving, 'd');

        $statuses = [];

        foreach ($this->keys->overview($this->mailbox)['keys'] as $key) {
            $statuses[$key->fingerprint] = $key->status;
        }

        self::assertSame(MailboxKeyStatus::Replaced, $statuses[str_repeat('a', 40)]);
        self::assertSame(MailboxKeyStatus::Active, $statuses[str_repeat('d', 40)]);
    }

    /**
     * A member granted after the key was made waits for whoever holds it —
     * and only somebody holding it, at the member's current receiving key,
     * can hand it over.
     */
    public function testAHolderHandsTheKeyToAMemberWhoIsWaiting(): void
    {
        $adminReceiving = $this->receivingKey($this->admin);
        $this->share($this->member);
        $this->adopt([$this->copy($adminReceiving, 'a')]);

        $late         = $this->person('late');
        $lateReceived = $this->receivingKey($late);
        $this->share($late);
        $this->keys->reset();

        $pending = $this->keys->pendingFor($this->admin, $this->mailbox);
        self::assertSame([$late], array_values(array_filter(array_map(static fn (array $item): User => $item['user'], $pending), static fn (User $user): bool => $user === $late)));

        $key  = $this->keys->overview($this->mailbox)['keys'][0];
        // As the browser sends it: no fingerprint, the key named by id.
        $copy = ['mailboxKeyId' => $key->id, 'fingerprint' => null, 'userId' => $late->id, 'receivingKeyId' => $lateReceived->id, 'wrapped' => self::armored('MESSAGE')];

        // The member does not hold it themselves yet, so cannot pass it on.
        $this->assertRefused(fn (): int => $this->keys->handOver($late, [$copy]));

        // Nor to a receiving key that is not the person's current one.
        $this->assertRefused(fn (): int => $this->keys->handOver($this->admin, [['receivingKeyId' => $adminReceiving->id] + $copy]));

        self::assertSame(1, $this->keys->handOver($this->admin, [$copy]));
        $this->keys->reset();

        self::assertCount(1, $this->keys->copiesFor($late));
        self::assertSame([], array_filter($this->keys->pendingFor($this->admin, $this->mailbox), static fn (array $item): bool => $item['user'] === $late));
    }

    /** Access taken away takes the copy with it, through every admin path. */
    public function testRemovingAccessPrunesTheCopy(): void
    {
        $receiving = $this->receivingKey($this->member);
        $access    = $this->share($this->member);
        $this->adopt([$this->copy($receiving, 'a')]);

        $reach  = static::getContainer()->get(SharedMailboxReach::class);
        $before = $reach->snapshot();

        $this->em->remove($access);
        $this->em->flush();
        $reach->announceLost($before);

        self::assertSame([], $this->em->getRepository(MailboxKeyCopy::class)->findBy(['usr' => $this->member]));
        self::assertNotSame([], $this->em->getRepository(MailboxKeyCopy::class)->findBy(['usr' => $this->owner]));
    }

    /** Team features off pauses shares; it does not end them. */
    public function testTeamFeaturesOffKeepsCopiesButHandsNoneOut(): void
    {
        $receiving = $this->receivingKey($this->member);
        $this->share($this->member);
        $this->adopt([$this->copy($receiving, 'a')]);

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->keys->reset();

        self::assertSame(0, $this->keys->prune());
        self::assertSame([], $this->keys->copiesFor($this->member));
        self::assertNotSame([], $this->em->getRepository(MailboxKeyCopy::class)->findBy(['usr' => $this->member]));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $copies besides the owner's own */
    private function adopt(array $copies = [], ?AddressKey $addressKey = null): void
    {
        $ownerReceiving = $this->receivingKey($this->owner);

        $this->keys->adopt($this->owner, $this->mailbox, [
            ['addressKeyId' => ($addressKey ?? $this->ownerKey)->id, 'privateKey' => self::armored('PRIVATE KEY BLOCK')],
        ], [$this->copy($ownerReceiving, 'a'), ...$copies]);

        $this->keys->reset();
    }

    private function create(User $actor, ReceivingKey $own, string $fill): MailboxKey
    {
        return $this->keys->create($actor, $this->mailbox, MailboxKeyOrigin::Generated, [
            'fingerprint' => str_repeat($fill, 40),
            'publicKey'   => self::armored('PUBLIC KEY BLOCK'),
            'privateKey'  => self::armored('PRIVATE KEY BLOCK'),
        ], [$this->copy($own, $fill)]);
    }

    /** @return array<string, mixed> */
    private function copy(ReceivingKey $receiving, string $fill): array
    {
        return [
            'fingerprint'    => str_repeat($fill, 40),
            'userId'         => $receiving->usr->id,
            'receivingKeyId' => $receiving->id,
            'wrapped'        => self::armored('MESSAGE'),
        ];
    }

    private function receivingKey(User $user): ReceivingKey
    {
        $existing = $this->em->getRepository(ReceivingKey::class)->findOneBy(['usr' => $user]);

        if (null !== $existing) {
            return $existing;
        }

        $userKey = $this->em->getRepository(UserKey::class)->findOneBy(['usr' => $user]) ?? new UserKey($user, 'wrapped-user-key');
        $this->em->persist($userKey);

        $key = new ReceivingKey($userKey, bin2hex(random_bytes(20)), self::armored('PUBLIC KEY BLOCK'), self::armored('PRIVATE KEY BLOCK'), 'sealed-token');
        $this->em->persist($key);
        $this->em->flush();

        return $key;
    }

    private function addressKey(User $user, string $email, string $fill): AddressKey
    {
        $userKey = $this->em->getRepository(UserKey::class)->findOneBy(['usr' => $user]) ?? new UserKey($user, 'wrapped-user-key');
        $this->em->persist($userKey);

        $key = new AddressKey($user, $userKey, str_repeat($fill, 40), self::armored('PUBLIC KEY BLOCK'), self::armored('PRIVATE KEY BLOCK'), 'sealed-token', AddressKeyOrigin::Generated, null, null);
        $this->em->persist($key->bind($email, true));
        $this->em->persist($key);

        return $key;
    }

    private function share(User $member): AccountAccess
    {
        $access            = AccountAccess::forUser($this->mailbox, $member);
        $access->mailRight = MailRight::Read;
        $access->sendRight = SendRight::None;
        $this->em->persist($access);
        $this->em->flush();
        $this->keys->reset();

        return $access;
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

    private function assertRefused(callable $call): void
    {
        try {
            $call();
        } catch (KeyringRefused) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail('Expected the write to be refused.');
    }

    private static function armored(string $kind): string
    {
        return sprintf("-----BEGIN PGP %s-----\n\nbm9uc2Vuc2U=\n-----END PGP %s-----\n", $kind, $kind);
    }
}
