<?php

declare(strict_types=1);

namespace App\Tests\Service\Crypto;

use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Crypto\WkdState;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Mail\Account;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Crypto\Keyring;
use App\Service\Crypto\PublicKeyReader;
use App\Service\Crypto\SendingKey;
use App\Service\Crypto\WkdDirectory;
use App\Service\Crypto\WkdKeyExport;
use App\Service\Crypto\WkdLookup;
use App\Tests\Support\Crypto\Gpg;
use App\Tests\Support\Crypto\SeedsWkdPeople;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;

/**
 * Which addresses plMail's Web Key Directory speaks for, decided before any
 * request: the installation's domain list as an operator writes it, and the
 * one address per person the installation can vouch for.
 *
 * The second is the rule that keeps the directory from being a way to put a
 * key under somebody else's address — an alias is whatever its owner typed —
 * so it is pinned on its own, apart from the routes that apply it.
 */
final class WkdDirectoryTest extends KernelTestCase
{
    use SeedsWkdPeople;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testTheDomainListIsReadAsAnOperatorWritesIt(): void
    {
        $directory = $this->directory(" Example.ORG, example.net\nbücher.example ,, localhost, 10.0.0.1, example.org ");

        self::assertSame(['example.org', 'example.net', 'xn--bcher-kva.example'], $directory->domains());
        self::assertTrue($directory->serves('BÜCHER.example'));
        self::assertFalse($directory->serves('gmail.com'));
        self::assertFalse($this->directory('')->isEnabled());
    }

    public function testADirectRequestUnderAForeignHostIsOnlyGuessedWithOneDomain(): void
    {
        self::assertSame('example.org', $this->directory('example.org')->directDomain('mail.example.org'));
        self::assertSame('example.net', $this->directory('example.org,example.net')->directDomain('EXAMPLE.net'));
        self::assertNull($this->directory('example.org,example.net')->directDomain('mail.example.org'));
        self::assertNull($this->directory('')->directDomain('example.org'));
    }

    /**
     * An alias with a perfectly good key is listed — so the person learns why
     * it is not published — and cannot be switched on.
     */
    public function testOnlyTheSignInAddressIsPublishedAndAnAliasCannotBeSwitchedOn(): void
    {
        $alias            = 'alias-' . bin2hex(random_bytes(4)) . '@plmail.test';
        [$user, $userKey] = $this->seedWkdPerson(extraAddress: $alias);

        $this->seedWkdKey($user, $userKey, new Gpg((string) $user->email), (string) $user->email);
        $this->seedWkdKey($user, $userKey, new Gpg($alias), $alias);

        $directory = $this->directory('plmail.test');
        $states    = [];

        foreach ($directory->entriesFor($user) as $entry) {
            $states[$entry->email] = $entry->state;
        }

        self::assertSame([(string) $user->email => WkdState::Published, $alias => WkdState::NotSignInAddress], $states);
        self::assertFalse($directory->setPublished($user, $alias, true));
        self::assertSame([], $user->wkdUnpublished);
    }

    public function testAnExpiredKeyLeavesTheAddressWithNothingToPublish(): void
    {
        [$user, $userKey] = $this->seedWkdPerson();
        $this->seedWkdKey($user, $userKey, new Gpg((string) $user->email), (string) $user->email, new DateTimeImmutable('-1 minute'));

        self::assertSame(WkdState::NoKey, $this->directory('plmail.test')->entryFor($user, (string) $user->email)?->state);
    }

    /**
     * A shared mailbox's key (#1035): served only once an administrator
     * switched it on, for the addresses it had then, with whichever key is
     * active — and never for somebody's sign-in address.
     */
    public function testAMailboxsKeyIsServedForTheAddressesAnAdminPublished(): void
    {
        $address   = 'desk-' . bin2hex(random_bytes(4)) . '@plmail.test';
        $mailbox   = $this->managedMailbox($address);
        $gpg       = new Gpg($address);
        $key       = $this->mailboxKey($mailbox, $gpg);
        $directory = $this->directory('plmail.test');
        $hash      = WkdLookup::hash(substr($address, 0, (int) strrpos($address, '@')));

        self::assertSame([['email' => $address, 'published' => false]], $directory->mailboxEntries($mailbox));
        self::assertNull($directory->find('plmail.test', $hash), 'nothing until an administrator says so');

        $directory->setMailboxPublished($mailbox, true);

        self::assertSame([$address], $mailbox->wkdPublished);
        self::assertSame(strtolower($gpg->fingerprint), $this->servedFingerprint($directory, $hash));

        // Replaced: the new key from that moment.
        $next = new Gpg($address);
        $key->markReplaced();
        $this->mailboxKey($mailbox, $next);
        self::assertSame(strtolower($next->fingerprint), $this->servedFingerprint($directory, $hash));

        // An address recorded once but no longer the mailbox's is not served.
        $mailbox->wkdPublished = ['gone-' . bin2hex(random_bytes(4)) . '@plmail.test'];
        $this->em->flush();
        self::assertNull($directory->find('plmail.test', $hash));

        $directory->setMailboxPublished($mailbox, false);
        self::assertSame([], $mailbox->wkdPublished);
    }

    public function testASignInAddressIsNeverAMailboxsToPublish(): void
    {
        [$user]  = $this->seedWkdPerson();
        $mailbox = $this->managedMailbox((string) $user->email);
        $this->mailboxKey($mailbox, new Gpg((string) $user->email));

        $directory = $this->directory('plmail.test');
        $directory->setMailboxPublished($mailbox, true);

        self::assertSame([], $directory->mailboxEntries($mailbox));
        self::assertSame([], $mailbox->wkdPublished);
    }

    /** The fingerprint of the key the directory hands out for $hash, or ''. */
    private function servedFingerprint(WkdDirectory $directory, string $hash): string
    {
        $keys = self::getContainer()->get(PublicKeyReader::class)->read((string) $directory->find('plmail.test', $hash));

        return [] === $keys ? '' : strtolower($keys[0]->fingerprint);
    }

    private function managedMailbox(string $address): Account
    {
        [$owner] = $this->seedWkdPerson();

        $account              = new Account();
        $account->usr         = $owner;
        $account->email       = $address;
        $account->username    = $address;
        $account->imapHost    = 'imap.plmail.test';
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->managed     = true;
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function mailboxKey(Account $account, Gpg $gpg): MailboxKey
    {
        $key = new MailboxKey($account, strtolower($gpg->fingerprint), $gpg->armored, "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\nbm9uc2Vuc2U=\n-----END PGP PRIVATE KEY BLOCK-----\n", MailboxKeyOrigin::Generated, null, null, null);
        $this->em->persist($key);
        $this->em->flush();

        return $key;
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    private function directory(string $domains): WkdDirectory
    {
        $container = self::getContainer();

        return new WkdDirectory(
            $container->get(UserRepository::class),
            $container->get(AccountRepository::class),
            $container->get(SendingKey::class),
            $container->get(Keyring::class),
            $container->get(WkdKeyExport::class),
            $container->get(WkdLookup::class),
            $container->get(PublicKeyReader::class),
            $this->em,
            $container->get(ClockInterface::class),
            $domains,
        );
    }
}
