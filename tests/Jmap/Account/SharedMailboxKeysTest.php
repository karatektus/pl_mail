<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Account;

use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\MailboxKeyCopy;
use App\Entity\Crypto\ReceivingKey;
use App\Entity\Crypto\UserKey;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Jmap\Session\SessionBuilder;
use App\Service\Crypto\MailboxKeys;
use App\Service\Mail\MailboxAccess;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;

/**
 * Encrypted mail in a shared mailbox, as an app sees it (#1077): whether the
 * mailbox has a key of its own and the member holds a copy, the copy in
 * Keyring/get, and the mailbox key as the sender's key.
 */
final class SharedMailboxKeysTest extends JmapTestCase
{
    private const string PUBLIC  = "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nx\n-----END PGP PUBLIC KEY BLOCK-----";
    private const string PRIVATE = "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\nx\n-----END PGP PRIVATE KEY BLOCK-----";

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member            = new User();
        $this->member->email     = 'chris-' . uniqid('', true) . '@example.test';
        $this->member->nameFirst = 'Chris';
        $this->member->nameLast  = 'Member';
        $this->member->roles     = ['ROLE_USER'];
        $this->member->password  = 'x';
        $this->em->persist($this->member);

        $access            = AccountAccess::forUser($this->account, $this->member);
        $access->mailRight = MailRight::Read;
        $access->sendRight = SendRight::As;
        $this->em->persist($access);
        $this->em->flush();

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    public function testNoKeyOfItsOwn(): void
    {
        self::assertNull($this->keysCapability()['mailboxKey']);
    }

    public function testWaitingForTheKeyThenHoldingIt(): void
    {
        $key = new MailboxKey($this->account, str_repeat('a', 40), self::PUBLIC, self::PRIVATE, MailboxKeyOrigin::Generated, null, null, null);
        $this->em->persist($key);
        $this->em->flush();

        self::assertSame(['fingerprint' => str_repeat('a', 40), 'held' => false], $this->keysCapability()['mailboxKey']);

        $userKey = new UserKey($this->member, 'wrapped');
        $this->em->persist($userKey);
        $receiving = new ReceivingKey($userKey, bin2hex(random_bytes(20)), self::PUBLIC, self::PRIVATE, 'sealed');
        $this->em->persist($receiving);
        $this->em->persist(new MailboxKeyCopy($key, $receiving, "-----BEGIN PGP MESSAGE-----\n\nx\n-----END PGP MESSAGE-----", null));
        $this->em->flush();
        self::getContainer()->get(MailboxKeys::class)->reset();

        self::assertTrue($this->keysCapability()['mailboxKey']['held']);

        $keyring = $this->call('Keyring/get', ['ids' => null]);
        self::assertSame([(int) $this->account->id], array_column($keyring[1]['list'][0]['mailboxKeys'], 'accountId'));

        $lookup = $this->call('ContactKey/lookup', ['emails' => [], 'accountId' => $this->accountId()]);
        self::assertSame(str_repeat('a', 40), $lookup[1]['sender']['fingerprint'], 'a member signs with the mailbox\'s key');
        self::assertSame((int) $this->account->id, $lookup[1]['sender']['mailbox']);
    }

    /** @return array<string, mixed> */
    private function keysCapability(): array
    {
        self::getContainer()->get(MailboxAccess::class)->reset();
        $session = json_decode((string) json_encode(self::getContainer()->get(SessionBuilder::class)->build($this->member)), true);

        return $session['accounts'][$this->accountId()]['accountCapabilities'][Capability::KEYS];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function call(string $method, array $arguments): array
    {
        $response = self::getContainer()->get(JmapProcessor::class)->process(JmapRequest::fromArray([
            'using'       => [Capability::CORE, Capability::KEYS],
            'methodCalls' => [[$method, $arguments, 'c']],
        ]), $this->member);

        /** @var array{0: string, 1: array<string, mixed>, 2: string} */
        return json_decode((string) json_encode($response->methodResponses[0]), true);
    }
}
