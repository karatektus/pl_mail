<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Account;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\PushTransport;
use App\Domain\Interface\PushSenderInterface;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\Message;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\User\PushSubscription;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Jmap\Protocol\StateChangeBuilder;
use App\Jmap\Push\PushDispatcher;
use App\Jmap\Push\PushSenderRegistry;
use App\Jmap\Session\SessionBuilder;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Repository\User\PushSubscription\PushSubscriptionRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Shared mailboxes as JMAP accounts (#1068): what the Session says about
 * one, which method needs which right, a share taken away under an open
 * screen, sending on behalf, and push reaching the members.
 *
 * The seed's account is the owner's; Chris is the member.
 */
final class SharedMailboxAccountsTest extends JmapTestCase
{
    private User $member;
    private AccountAccess $access;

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

        // An administrator's share, which team features pause (#1094).
        $this->account->managed = true;

        $this->access            = AccountAccess::forUser($this->account, $this->member);
        $this->access->mailRight = MailRight::Read;
        $this->access->sendRight = SendRight::None;
        $this->em->persist($this->access);
        $this->em->flush();

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    public function testTheSessionListsTheMailboxWithTheMembersRights(): void
    {
        $session = $this->session();
        $entry   = $session['accounts'][$this->accountId()] ?? null;

        self::assertNotNull($entry, 'the shared mailbox is an account in the member\'s Session');
        self::assertFalse($entry['isPersonal']);
        self::assertTrue($entry['isReadOnly'], 'read alone: nothing to change');
        self::assertArrayNotHasKey(Capability::SUBMISSION, $entry['accountCapabilities']);
        self::assertFalse($entry['accountCapabilities'][Capability::MAIL]['mayCreateTopLevelMailbox']);

        $rights = $entry['accountCapabilities'][Capability::SHARED_MAILBOX];
        self::assertSame(['read', 'none', false, false], [$rights['mail'], $rights['send'], $rights['manage'], $rights['maySend']]);
        self::assertSame('Jmap', explode(' ', $rights['owner']['name'])[0]);
        self::assertArrayHasKey(Capability::SHARED_MAILBOX, $session['capabilities']);

        $this->grant(MailRight::Organize, SendRight::OnBehalf);
        $entry = $this->session()['accounts'][$this->accountId()];

        self::assertFalse($entry['isReadOnly']);
        self::assertArrayHasKey(Capability::SUBMISSION, $entry['accountCapabilities']);
        self::assertSame(['organize', 'on_behalf', true], [
            $entry['accountCapabilities'][Capability::SHARED_MAILBOX]['mail'],
            $entry['accountCapabilities'][Capability::SHARED_MAILBOX]['send'],
            $entry['accountCapabilities'][Capability::SHARED_MAILBOX]['maySend'],
        ]);
    }

    /** A share changing is a new Session, so the apps read it again. */
    public function testAChangedShareChangesTheSessionState(): void
    {
        $before = $this->session()['state'];

        $this->grant(MailRight::Organize, SendRight::None);

        self::assertNotSame($before, $this->session()['state']);
    }

    public function testAReaderReadsButChangesNothing(): void
    {
        $message = $this->receivedMessage();

        $get = $this->call('Email/get', ['ids' => [(string) $message->id], 'properties' => ['id', 'subject']]);
        self::assertSame('Email/get', $get[0]);
        self::assertSame((string) $message->id, $get[1]['list'][0]['id']);

        $set = $this->call('Email/set', ['update' => [(string) $message->id => ['keywords/$seen' => true]]]);
        self::assertSame('forbidden', $set[1]['notUpdated'][(string) $message->id]['type'], 'marking needs organize or a send right');

        $mailbox = $this->call('Mailbox/set', ['create' => ['m' => ['name' => 'Mine']]]);
        self::assertSame(['error', 'forbidden'], [$mailbox[0], $mailbox[1]['type']]);

        $submit = $this->call('EmailSubmission/set', ['create' => ['s' => ['emailId' => (string) $message->id]]]);
        self::assertSame(['error', 'forbidden'], [$submit[0], $submit[1]['type']]);
    }

    /**
     * Someone who may send but not organize marks mail (answering marks it
     * answered) and writes drafts, but files nothing.
     */
    public function testASenderMarksButDoesNotFile(): void
    {
        $this->grant(MailRight::Read, SendRight::OnBehalf);
        $message = $this->receivedMessage();
        $archive = $this->mailboxIdFor(LabelRole::Archive);
        $id      = (string) $message->id;

        $set = $this->call('Email/set', ['update' => [
            $id => ['keywords/$seen' => true],
        ]]);
        self::assertArrayHasKey($id, (array) $set[1]['updated']);

        $set = $this->call('Email/set', ['update' => [
            $id => ['mailboxIds/' . $archive => true],
        ]]);
        self::assertSame('forbidden', $set[1]['notUpdated'][$id]['type']);

        $set = $this->call('Email/set', ['destroy' => [$id]]);
        self::assertSame('forbidden', $set[1]['notDestroyed'][$id]['type']);
    }

    /**
     * A screen opened before the share was taken away is refused as an
     * account that does not exist — the same with team features off.
     */
    public function testATakenAwayShareIsAnUnknownAccount(): void
    {
        $this->em->remove($this->access);
        $this->em->flush();
        $this->resetAccess();

        $get = $this->call('Email/get', ['ids' => []]);
        self::assertSame(['error', 'accountNotFound'], [$get[0], $get[1]['type']]);
        self::assertArrayNotHasKey($this->accountId(), (array) $this->session()['accounts']);
    }

    public function testTeamFeaturesOffTakeTheMailboxAway(): void
    {
        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->resetAccess();

        $get = $this->call('Email/get', ['ids' => []]);
        self::assertSame(['error', 'accountNotFound'], [$get[0], $get[1]['type']]);
    }

    /**
     * A member's submission records them as the writer, which is what puts
     * them in `Sender:` on behalf and reads their right again when it is due.
     * Identity/get lists only the addresses they may write from.
     */
    public function testAMemberSendsAsTheWriter(): void
    {
        $this->grant(MailRight::Read, SendRight::OnBehalf);

        $identities = $this->call('Identity/get', []);
        self::assertSame([$this->account->email], array_column($identities[1]['list'], 'email'));

        $transport = self::getContainer()->get('messenger.transport.export');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $draft              = $this->draftMessage();
        $draft->toAddresses = [['name' => null, 'address' => 'recipient@example.test']];
        $draft->fromAddress = $this->account->email;
        $this->em->flush();

        $draft->fromAddress = 'someone-else@example.test';
        $this->em->flush();
        $refused = $this->call('EmailSubmission/set', ['create' => ['s' => ['emailId' => (string) $draft->id]]]);
        self::assertSame('forbiddenFrom', $refused[1]['notCreated']['s']['type'], 'only the mailbox\'s own addresses');

        $draft->fromAddress = $this->account->email;
        $this->em->flush();

        $submit = $this->call('EmailSubmission/set', ['create' => ['s' => ['emailId' => (string) $draft->id]]]);
        self::assertArrayHasKey('s', (array) $submit[1]['created'], json_encode($submit[1]) ?: '');

        $this->em->clear();
        $sent = $this->em->find(Message::class, $draft->id);
        self::assertSame($this->member->id, $sent?->sentBy?->id);
        self::assertCount(1, $transport->getSent());
    }

    public function testAMemberWhoMayOnlyReadCannotWriteDrafts(): void
    {
        $create = $this->call('Email/set', ['create' => ['d' => [
            'mailboxIds' => [$this->mailboxIdFor(LabelRole::Drafts) => true],
            'subject'    => 'Hello',
        ]]]);

        self::assertSame('forbidden', $create[1]['notCreated']['d']['type']);
    }

    /** Push reaches the members of a shared mailbox, but not one who put it away. */
    public function testPushReachesMembersWhoKeepTheMailbox(): void
    {
        $this->subscribe($this->member, 'chris-phone');

        $sender = new RecordingSender();
        $this->dispatch($sender);
        self::assertSame(['chris-phone'], array_map(static fn (PushSubscription $s): string => $s->deviceClientId, $sender->sent));

        $preference         = new SharedMailboxPreference($this->account, $this->member);
        $preference->hidden = true;
        $this->em->persist($preference);
        $this->em->flush();

        $sender = new RecordingSender();
        $this->dispatch($sender);
        self::assertSame([], $sender->sent, 'put away: not woken for it');
    }

    private function grant(MailRight $mail, SendRight $send): void
    {
        $this->access->mailRight = $mail;
        $this->access->sendRight = $send;
        $this->em->flush();
        $this->resetAccess();
    }

    private function resetAccess(): void
    {
        $container = self::getContainer();
        $container->get(MailboxAccess::class)->reset();
        $container->get(SharedMailboxPreferences::class)->reset();
    }

    /** @return array<string, mixed> */
    private function session(): array
    {
        return json_decode((string) json_encode(self::getContainer()->get(SessionBuilder::class)->build($this->member)), true);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function call(string $method, array $arguments): array
    {
        $response = self::getContainer()->get(JmapProcessor::class)->process(JmapRequest::fromArray([
            'using'       => [Capability::CORE, Capability::MAIL, Capability::SUBMISSION],
            'methodCalls' => [[$method, ['accountId' => $this->accountId()] + $arguments, 'c']],
        ]), $this->member);

        /** @var array{0: string, 1: array<string, mixed>, 2: string} */
        return json_decode((string) json_encode($response->methodResponses[0]), true);
    }

    private function subscribe(User $user, string $device): void
    {
        $subscription = PushSubscription::fcm($user, $device, 'token-' . $device);
        $subscription->verify((string) $subscription->verificationCode);
        $this->em->persist($subscription);
        $this->em->flush();
    }

    private function dispatch(PushSenderInterface $sender): void
    {
        $container = self::getContainer();

        new PushDispatcher(
            $container->get(PushSubscriptionRepository::class),
            $container->get(UserRepository::class),
            new PushSenderRegistry([$sender]),
            $container->get(StateChangeBuilder::class),
            new NullLogger(),
            $container->get(AccountAccessRepository::class),
            $container->get(SharedMailboxPreferenceRepository::class),
        )->dispatch([(int) $this->account->id => ['Email' => '9']], []);
    }
}

/** Records rather than delivers. */
final class RecordingSender implements PushSenderInterface
{
    /** @var list<PushSubscription> */
    public array $sent = [];

    public function transport(): PushTransport
    {
        return PushTransport::Fcm;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(PushSubscription $subscription, array $payload): bool
    {
        $this->sent[] = $subscription;

        return true;
    }
}
