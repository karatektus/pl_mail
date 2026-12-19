<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Enum\Mail\SendFailure;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Interface\MailSenderInterface;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\MailboxActivity;
use App\Entity\Mail\Message;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\SendMessageHandler;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\MailSenderRegistry;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\Crypto\MailboxKeys;
use App\Service\Mail\SharedMailboxReach;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\OpensComposeWindow;
use App\Tests\Support\Mercure\RecordingHub;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Email;

/**
 * Shared mailboxes, step 3 (#1004): sending from one.
 *
 * Members with a send right find the mailbox in their From list, send as it or
 * on behalf of it, and the right is read again when the send runs — so a send
 * waiting in its undo window by somebody who lost access is refused, and the
 * draft stays in the mailbox with the reason on it.
 *
 * The sender is swapped for one that records what would have gone out, as in
 * UndoSendTest; the handler is run by hand, as the worker would.
 */
final class SharedMailboxSendingTest extends WebTestCase
{
    use OpensComposeWindow;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $owner;
    private Account $mailbox;

    /** @var list<Email> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $container->set(MailSenderRegistry::class, new MailSenderRegistry([$this->recordingSender()]));

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->owner   = $this->person('owner');
        $this->mailbox = $this->mailbox();

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function recordSend(Email $email): bool
    {
        $this->sent[] = $email;

        return true;
    }

    public function testTheFromListOffersTheMailboxOnlyToThoseWhoMaySendFromIt(): void
    {
        $sender = $this->member(SendRight::As);
        $reader = $this->member(SendRight::None);

        $this->client->loginUser($sender);
        $window = $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);
        $option = $window->filter(sprintf('button[data-value="%d|support@example.test"]', $this->mailbox->id));

        self::assertCount(1, $option);
        self::assertSame('as', $option->attr('data-send-mode'));
        self::assertCount(1, $window->filter('[data-from-shared-heading]'));

        $this->client->loginUser($reader);
        $window = $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        self::assertCount(0, $window->filter(sprintf('button[data-value^="%d|"]', $this->mailbox->id)));
    }

    /**
     * Somebody whose only mailbox is the shared one still gets a composer,
     * opened on it — not "no mail account yet". A reader gets that card.
     */
    public function testAMemberWithNoAccountOfTheirOwnWritesFromTheMailbox(): void
    {
        foreach ([[SendRight::As, true], [SendRight::None, false]] as [$send, $writes]) {
            $member         = $this->person('member');
            $row            = AccountAccess::forUser($this->mailbox, $member);
            $row->mailRight = MailRight::Read;
            $row->sendRight = $send;
            $this->em->persist($row);
            $this->em->flush();

            $this->client->loginUser($member);
            $window = $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);

            self::assertResponseIsSuccessful();
            self::assertSame(false === $writes ? 1 : 0, $window->filter('#compose-no-account-heading')->count());

            if (true === $writes) {
                self::assertSame(
                    sprintf('%d|support@example.test', $this->mailbox->id),
                    $window->filter('select[data-compose--compose-target="accountSelect"] option[selected]')->attr('value'),
                );
            }
        }
    }

    /** Only the addresses the access row names, when it names any. */
    public function testAllowedAddressesNarrowTheList(): void
    {
        $member = $this->member(SendRight::OnBehalf, ['sales@example.test']);

        $this->client->loginUser($member);
        $window = $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        self::assertCount(0, $window->filter(sprintf('button[data-value="%d|support@example.test"]', $this->mailbox->id)));
        self::assertSame('on_behalf', $window->filter(sprintf('button[data-value="%d|sales@example.test"]', $this->mailbox->id))->attr('data-send-mode'));

        // And a token for the other address, posted anyway, is refused.
        $this->composeAndSend($member, 'support@example.test', expectRefusal: true);
    }

    public function testOnBehalfPutsTheMemberInSender(): void
    {
        $member = $this->member(SendRight::OnBehalf);

        $id = $this->composeAndSend($member, 'support@example.test');
        $this->runHandler($id);

        self::assertCount(1, $this->sent);
        self::assertSame('support@example.test', $this->sent[0]->getFrom()[0]->getAddress());
        self::assertSame('Support', $this->sent[0]->getFrom()[0]->getName());
        self::assertSame($member->email, $this->sent[0]->getSender()?->getAddress());
        self::assertSame('Member Shared', $this->sent[0]->getSender()?->getName());
        self::assertSame($member->id, $this->reload($id)->sentBy?->id);
        // Recorded for the "Answered by" line members see (#1050), and who
        // started it, since the composer saved it first.
        self::assertTrue($this->reload($id)->sentOnBehalf);
        self::assertSame($member->id, $this->reload($id)->startedBy?->id);
    }

    /** On behalf, the member's own sender name is the one in Sender; From stays the mailbox's. */
    public function testOnBehalfTheMembersSenderNameGoesInSender(): void
    {
        $member = $this->member(SendRight::OnBehalf);

        $preference             = new SharedMailboxPreference($this->mailbox, $member);
        $preference->senderName = 'Alex at Support';
        $this->em->persist($preference);
        $this->em->flush();

        $id = $this->composeAndSend($member, 'support@example.test');
        $this->runHandler($id);

        self::assertSame('Support', $this->sent[0]->getFrom()[0]->getName());
        self::assertSame('Alex at Support', $this->sent[0]->getSender()?->getName());
    }

    /** As the mailbox, under the member's own sender name for it, with no Sender. */
    public function testSendAsUsesTheMembersOwnSenderName(): void
    {
        $member = $this->member(SendRight::As);

        $preference             = new SharedMailboxPreference($this->mailbox, $member);
        $preference->senderName = 'Alex at Support';
        $this->em->persist($preference);
        $this->em->flush();

        $id = $this->composeAndSend($member, 'support@example.test');
        $this->runHandler($id);

        self::assertSame('Alex at Support', $this->sent[0]->getFrom()[0]->getName());
        self::assertNull($this->sent[0]->getSender());
        self::assertFalse($this->reload($id)->sentOnBehalf);
    }

    /** The undo window: access taken away before the send runs refuses it. */
    public function testASendWhoseWriterLostTheRightIsRefusedWhenItRuns(): void
    {
        $member = $this->member(SendRight::As);
        $id     = $this->composeAndSend($member, 'support@example.test');

        $this->em->createQuery('DELETE FROM ' . AccountAccess::class . ' x WHERE x.account = :account')
            ->setParameter('account', $this->mailbox->id)
            ->execute();

        $this->runHandler($id);

        $message = $this->reload($id);

        self::assertSame([], $this->sent);
        self::assertNull($message->sentAt);
        self::assertSame(SendFailure::NoAccess, $message->sendFailure);
        self::assertSame($this->mailbox->id, $message->account->id, 'the draft stays in the mailbox');
    }

    public function testSwitchingTeamFeaturesOffRefusesAWaitingSend(): void
    {
        $member = $this->member(SendRight::As);
        $id     = $this->composeAndSend($member, 'support@example.test');

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->runHandler($id);

        self::assertSame([], $this->sent);
        self::assertSame(SendFailure::NoAccess, $this->reload($id)->sendFailure);
    }

    /** Drafts belong to the mailbox; writing to one needs the send right. */
    public function testAReaderCannotEditTheMailboxsDrafts(): void
    {
        $reader = $this->member(SendRight::None);

        $draft              = new Message();
        $draft->account     = $this->mailbox;
        $draft->fromAddress = 'support@example.test';
        $draft->subject     = 'Started by the owner';
        $draft->flags          = [];
        $draft->hasAttachments = false;
        $this->em->persist($draft);
        $this->em->flush();

        $this->client->loginUser($reader);

        $this->client->request('GET', '/compose/edit/' . $draft->id, server: self::DOCK_FRAME);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/compose/draft/' . $draft->id, ['compose' => ['subject' => 'Changed']]);
        self::assertResponseStatusCodeSame(403);
    }

    /** Replying is the mailbox's business (#1008): a reader may not; forwarding they may, from their own address. */
    public function testAReaderMayForwardFromTheirOwnAccountButNotReply(): void
    {
        $reader   = $this->member(SendRight::None);
        $own      = $this->ownAccount($reader);
        $original = $this->incoming();

        $this->client->loginUser($reader);

        $this->client->request('GET', '/compose/reply/' . $original->id, server: self::DOCK_FRAME);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/compose/reply-all/' . $original->id, server: self::DOCK_FRAME);
        self::assertResponseStatusCodeSame(403);

        $window = $this->client->request('GET', '/compose/forward/' . $original->id, server: self::DOCK_FRAME);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith($own->id . '|', (string) $window->filter('select[name="compose[account]"] option[selected]')->attr('value'));

    }

    /** Draft only (#1008): replies start on the mailbox, drafts others started open, sending is refused and the draft kept. */
    public function testADraftOnlyMemberWritesButDoesNotSend(): void
    {
        $drafter  = $this->member(SendRight::Draft);
        $this->ownAccount($drafter);
        $original = $this->incoming();

        $this->client->loginUser($drafter);

        $window = $this->client->request('GET', '/compose/reply/' . $original->id, server: self::DOCK_FRAME);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith($this->mailbox->id . '|', (string) $window->filter('select[name="compose[account]"] option[selected]')->attr('value'));
        self::assertSame('draft', $window->filter('[data-send-mode="draft"]')->attr('data-send-mode'));

        $token = $window->filter('input[name="compose[_token]"]')->attr('value');
        $this->client->request('POST', '/compose/send', [
            'compose' => [
                '_token'      => $token,
                'account'     => $this->mailbox->id . '|support@example.test',
                'toAddresses' => ['customer@example.test'],
                'subject'     => 'Re: A question',
                'bodyHtml'    => '<p>Drafted for the lead</p>',
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('only draft', (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        $draft = $this->em->createQuery('SELECT m FROM ' . Message::class . ' m WHERE m.sentBy = :member')
            ->setParameter('member', $drafter->id)
            ->getOneOrNullResult();

        self::assertInstanceOf(Message::class, $draft);
        self::assertSame($this->mailbox->id, $draft->account->id);
        self::assertSame([], $this->sent);

        $this->client->request('POST', '/compose/schedule/' . $draft->id, ['compose' => ['subject' => 'Later']]);
        self::assertResponseStatusCodeSame(422);

        // A draft somebody else started is theirs to work on too.
        $other = new Message();
        $other->account        = $this->em->find(Account::class, $this->mailbox->id);
        $other->fromAddress    = 'support@example.test';
        $other->subject        = 'Started by the owner';
        $other->flags          = [MessageFlag::DRAFT->value];
        $other->hasAttachments = false;
        $this->em->persist($other);
        $this->em->flush();

        $this->client->request('GET', '/compose/edit/' . $other->id, server: self::DOCK_FRAME);
        self::assertResponseIsSuccessful();
    }

    /** Somebody who may send sends what a draft-only member wrote. */
    public function testASenderSendsADraftAnotherMemberWrote(): void
    {
        $drafter = $this->member(SendRight::Draft);
        $sender  = $this->member(SendRight::As);
        $this->ownAccount($sender);

        $draft                 = new Message();
        $draft->account        = $this->mailbox;
        $draft->fromAddress    = 'support@example.test';
        $draft->subject        = 'Drafted by a colleague';
        $draft->toAddresses    = [['name' => '', 'address' => 'customer@example.test']];
        $draft->bodyHtml       = '<p>Please check</p>';
        $draft->sentBy         = $drafter;
        $draft->flags          = [MessageFlag::DRAFT->value];
        $draft->hasAttachments = false;
        $this->em->persist($draft);
        $this->em->flush();

        $this->client->loginUser($sender);
        $window = $this->client->request('GET', '/compose/edit/' . $draft->id, server: self::DOCK_FRAME);
        self::assertResponseIsSuccessful();
        $token = $window->filter('input[name="compose[_token]"]')->attr('value');

        $this->client->request('POST', '/compose/send/' . $draft->id, [
            'compose' => [
                '_token'      => $token,
                'account'     => $this->mailbox->id . '|support@example.test',
                'toAddresses' => ['customer@example.test'],
                'subject'     => 'Drafted by a colleague',
                'bodyHtml'    => '<p>Please check</p>',
            ],
        ]);
        self::assertResponseIsSuccessful();

        $this->runHandler((int) $draft->id);

        self::assertCount(1, $this->sent);
        self::assertSame($sender->id, $this->reload((int) $draft->id)->sentBy?->id);
    }

    /** The composer signs from the mailbox with the member's own signature. */
    public function testTheMembersSignatureIsTheOneTheComposerUses(): void
    {
        $member = $this->member(SendRight::As);

        $preference            = new SharedMailboxPreference($this->mailbox, $member);
        $preference->signature = '<p>Alex, Support desk</p>';
        $this->em->persist($preference);
        $this->em->flush();

        $this->client->loginUser($member);
        $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        self::assertStringContainsString('Alex, Support desk', html_entity_decode((string) $this->client->getResponse()->getContent()));
    }

    /** Taking the access away tells the member's open tabs. */
    public function testRemovingAccessTellsTheMember(): void
    {
        $member = $this->member(SendRight::None);
        $hub    = new RecordingHub();
        $reach  = new SharedMailboxReach(static::getContainer()->get(AccountAccessRepository::class), $hub, new NullLogger(), static::getContainer()->get(MailboxKeys::class));
        $before = $reach->snapshot();

        $this->em->createQuery('DELETE FROM ' . AccountAccess::class . ' x WHERE x.account = :account')
            ->setParameter('account', $this->mailbox->id)
            ->execute();

        $reach->announceLost($before);

        self::assertCount(1, $hub->updates);
        self::assertSame(['mail/user/' . $member->id], $hub->updates[0]->getTopics());
        self::assertSame(['type' => 'mailbox.removed', 'account' => $this->mailbox->id], json_decode($hub->updates[0]->getData(), true));
    }

    /** The activity log (#1010): a send goes in under the person who wrote it, with the From address. */
    public function testASendIsLoggedUnderItsWriter(): void
    {
        $member = $this->member(SendRight::As);
        $id     = $this->composeAndSend($member, 'sales@example.test');

        $this->runHandler($id);

        $entries = $this->activity();
        self::assertCount(1, $entries);
        self::assertSame(MailboxActivityAction::Sent, $entries[0]->action);
        self::assertSame($member->id, $entries[0]->actor?->id);
        self::assertSame('Member Shared', $entries[0]->actorName);
        self::assertSame('sales@example.test', $entries[0]->fromAddress);
        self::assertSame('From the desk', $entries[0]->subject);
    }

    /** A send refused when it ran is logged too, while the mailbox is still shared with somebody. */
    public function testARefusedSendIsLogged(): void
    {
        $member = $this->member(SendRight::As);
        $this->member(SendRight::None);
        $id = $this->composeAndSend($member, 'support@example.test');

        $this->em->createQuery('DELETE FROM ' . AccountAccess::class . ' x WHERE x.usr = :member')
            ->setParameter('member', $member->id)
            ->execute();

        $this->runHandler($id);

        $entries = $this->activity();
        self::assertCount(1, $entries);
        self::assertSame(MailboxActivityAction::SendRefused, $entries[0]->action);
        self::assertSame($member->id, $entries[0]->actor?->id);
    }

    /** Admins and those who manage the mailbox see the log; other members do not. Access changes are in it. */
    public function testTheLogIsForAdminsAndManagersAndRecordsAccess(): void
    {
        $admin        = $this->person('admin');
        $admin->roles = ['ROLE_USER', 'ROLE_ADMIN'];
        $this->em->flush();

        $member = $this->member(SendRight::None);
        $reader = $this->member(SendRight::None);

        $this->client->loginUser($admin);
        $editor = $this->client->request('GET', '/admin/mailboxes/' . $this->mailbox->id . '/access');
        self::assertResponseIsSuccessful();
        $token = (string) $editor->filter('input[name="_token"]')->attr('value');
        $row   = (int) $this->em->createQuery('SELECT x.id FROM ' . AccountAccess::class . ' x WHERE x.usr = :member')
            ->setParameter('member', $member->id)
            ->getSingleScalarResult();

        $this->client->request('POST', '/admin/mailboxes/access/' . $row, ['_token' => $token, 'mail' => 'organize', 'send' => 'as', 'manage' => '1']);
        self::assertResponseIsSuccessful();

        $entries = $this->activity();
        self::assertCount(1, $entries);
        self::assertSame(MailboxActivityAction::AccessChanged, $entries[0]->action);
        self::assertSame('Member Shared', $entries[0]->subject);
        self::assertSame('organize|as|1', $entries[0]->detail);
        self::assertSame($admin->id, $entries[0]->actor?->id);

        $log = $this->client->request('GET', '/mailbox/' . $this->mailbox->id . '/activity');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $log->filter('[data-mailbox-activity-entry="access_changed"]'));
        self::assertStringContainsString('Organize · Send as · Manage', $log->filter('[data-mailbox-activity-entry]')->text());

        // Now managing it, the member sees the log too; somebody who only reads does not.

        $this->client->loginUser($member);
        $this->client->request('GET', '/mailbox/' . $this->mailbox->id . '/activity');
        self::assertResponseIsSuccessful();

        $this->client->loginUser($reader);
        $this->client->request('GET', '/mailbox/' . $this->mailbox->id . '/activity');
        self::assertResponseStatusCodeSame(403);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /** @return list<MailboxActivity> newest first */
    private function activity(): array
    {
        $this->em->clear();

        $mailbox = $this->em->find(Account::class, $this->mailbox->id);
        self::assertInstanceOf(Account::class, $mailbox);
        $this->mailbox = $mailbox;

        /** @var list<MailboxActivity> */
        return $this->em->createQuery('SELECT a FROM ' . MailboxActivity::class . ' a WHERE a.account = :account ORDER BY a.id DESC')
            ->setParameter('account', $this->mailbox->id)
            ->getResult();
    }


    private function composeAndSend(User $member, string $from, bool $expectRefusal = false): int
    {
        $this->ownAccount($member);
        $this->client->loginUser($member);

        $window = $this->client->request('GET', '/compose/new', server: self::DOCK_FRAME);
        $token  = $window->filter('input[name="compose[_token]"]')->attr('value');

        $this->client->request('POST', '/compose/send', [
            'compose' => [
                '_token'      => $token,
                'account'     => $this->mailbox->id . '|' . $from,
                'toAddresses' => ['rike@example.test'],
                'subject'     => 'From the desk',
                'bodyHtml'    => '<p>Hello</p>',
            ],
        ]);

        if (true === $expectRefusal) {
            self::assertResponseStatusCodeSame(422);
            self::assertSame(0, (int) $this->em->createQuery('SELECT COUNT(m.id) FROM ' . Message::class . ' m WHERE m.account = :mailbox')
                ->setParameter('mailbox', $this->mailbox->id)
                ->getSingleScalarResult());

            return 0;
        }

        self::assertResponseIsSuccessful();

        $this->em->clear();

        $id = $this->em->createQuery('SELECT MAX(m.id) FROM ' . Message::class . ' m WHERE m.sentBy = :member')
            ->setParameter('member', $member->id)
            ->getSingleScalarResult();

        self::assertNotNull($id, 'the send saved a draft');

        return (int) $id;
    }

    private function incoming(): Message
    {
        $original                 = new Message();
        $original->account        = $this->mailbox;
        $original->fromAddress    = 'customer@example.test';
        $original->subject        = 'A question';
        $original->toAddresses    = [['name' => '', 'address' => 'support@example.test']];
        $original->flags          = [];
        $original->hasAttachments = false;
        $this->em->persist($original);
        $this->em->flush();

        return $original;
    }

    private function runHandler(int $id): void
    {
        // A worker starts each message with nothing remembered (Messenger's
        // reset_on_message); here the request before left rights behind.
        static::getContainer()->get(MailboxAccess::class)->reset();
        static::getContainer()->get(SharedMailboxPreferences::class)->reset();
        $this->em->clear();
        static::getContainer()->get(SendMessageHandler::class)(new SendMessageMessage($id));
        $this->em->clear();
    }

    private function reload(int $id): Message
    {
        $this->em->clear();

        $message = $this->em->find(Message::class, $id);
        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    /**
     * @param list<string> $addresses
     */
    private function member(SendRight $send, array $addresses = []): User
    {
        $member                = $this->person('member');
        $row                   = AccountAccess::forUser($this->mailbox, $member);
        $row->mailRight        = MailRight::Organize;
        $row->sendRight        = $send;
        $row->allowedAddresses = $addresses;

        $this->em->persist($row);
        $this->em->flush();

        // Everybody has an account of their own to write from; the
        // composer opens on it.
        $this->ownAccount($member);

        return $member;
    }

    private function mailbox(): Account
    {
        $account              = new Account();
        $account->usr         = $this->owner;
        $account->name        = 'Support';
        $account->email       = 'support@example.test';
        $account->username    = 'support';
        $account->imapHost    = 'imap.example.test';
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->managed     = true;

        $account->addAlias(new EmailAlias($account, 'support@example.test', EmailAliasSource::Manual, EmailAliasStatus::Primary));
        $account->addAlias(new EmailAlias($account, 'sales@example.test', EmailAliasSource::Manual, EmailAliasStatus::Active));

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function ownAccount(User $user): Account
    {
        $existing = $this->em->getRepository(Account::class)->findOneBy(['usr' => $user]);

        if (null !== $existing) {
            return $existing;
        }

        $account              = new Account();
        $account->usr         = $user;
        $account->name        = 'Own';
        $account->email       = 'own-' . uniqid('', true) . '@example.test';
        $account->username    = 'own';
        $account->imapHost    = 'imap.example.test';
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->isPrimary   = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function person(string $tag): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Shared';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function recordingSender(): MailSenderInterface
    {
        $test = $this;

        return new class ($test) implements MailSenderInterface {
            public function __construct(private readonly SharedMailboxSendingTest $test)
            {
            }

            public function supports(Account $account): bool
            {
                return true;
            }

            public function filesSentCopy(): bool
            {
                return true;
            }

            public function send(Email $email, Account $account): bool
            {
                return $this->test->recordSend($email);
            }
        };
    }
}
