<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Entity\Label\Label;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Label\LabelBinding\LabelBindingRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Gmail\GmailLabelColorMapper;
use App\Service\Gmail\GmailLabelSyncer;
use App\Service\Gmail\GmailQuotaPacer;
use App\Service\Label\LabelResolver;
use App\Service\Label\RemoteLabelLinker;
use App\Service\Mail\GmailApiClient;
use App\Service\OAuth\OAuthTokenManager;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A label deleted in Gmail. The sync only added and renamed, so the binding
 * went on holding the dead id, and filing mail under the label from plMail
 * sent Gmail an id it no longer knew instead of making the label again. Gmail
 * takes a deleted label off every message, so plMail takes it off that
 * account's mail as well.
 */
final class GmailLabelSyncerDeletedLabelTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private LabelResolver $labels;

    private User $user;
    private Account $account;
    private Account $sibling;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->labels     = $container->get(LabelResolver::class);

        $this->connection->beginTransaction();

        $this->seed();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testALabelGoneFromGmailLosesItsIdAndStays(): void
    {
        $kept = $this->linked('Projects', 'Label_1', $this->account);
        $gone = $this->linked('Old trips', 'Label_2', $this->account);

        $this->syncer([['id' => 'INBOX', 'name' => 'INBOX', 'type' => 'system'], ['id' => 'Label_1', 'name' => 'Projects', 'type' => 'user']])
            ->sync($this->account);

        $this->em->clear();

        self::assertSame('Label_1', $this->gmailId($kept, $this->account));
        self::assertNull($this->gmailId($gone, $this->account));
        self::assertNotNull($this->em->find(Label::class, $gone->id), 'the label stays for the user to delete');
    }

    /** Gmail unfiled the mail when it deleted the label; the sibling account's mail is not Gmail's to unfile. */
    public function testTheGoneLabelComesOffThisAccountsMailOnly(): void
    {
        $gone = $this->linked('Old trips', 'Label_2', $this->account);
        $this->labels->binding($gone, $this->sibling)->gmailLabelId = 'Label_9';
        $kept = $this->linked('Projects', 'Label_1', $this->account);

        $here  = $this->message($this->account, $gone, $kept);
        $there = $this->message($this->sibling, $gone);

        $this->syncer([['id' => 'INBOX', 'name' => 'INBOX', 'type' => 'system'], ['id' => 'Label_1', 'name' => 'Projects', 'type' => 'user']])
            ->sync($this->account);

        self::assertSame([(int) $kept->id], $this->messageLabels($here));
        self::assertSame([(int) $kept->id], $this->threadLabels($here));
        self::assertSame([(int) $gone->id], $this->messageLabels($there));
        self::assertSame([(int) $gone->id], $this->threadLabels($there));
    }

    /** labels.list speaks for one account; the sibling's link to the same label is its own. */
    public function testAnotherAccountsLinkIsLeftAlone(): void
    {
        $label = $this->linked('Old trips', 'Label_2', $this->account);
        $this->labels->binding($label, $this->sibling)->gmailLabelId = 'Label_9';
        $this->em->flush();

        $this->syncer([['id' => 'INBOX', 'name' => 'INBOX', 'type' => 'system']])->sync($this->account);

        $this->em->clear();

        self::assertNull($this->gmailId($label, $this->account));
        self::assertSame('Label_9', $this->gmailId($label, $this->sibling));
    }

    /** Gmail always lists INBOX; an answer without it says nothing about what was deleted. */
    public function testAListWithoutInboxUnlinksNothing(): void
    {
        $label = $this->linked('Projects', 'Label_1', $this->account);

        $this->syncer([])->sync($this->account);

        $this->em->clear();

        self::assertSame('Label_1', $this->gmailId($label, $this->account));
    }

    /**
     * @param list<array<string, string>> $remoteLabels
     */
    private function syncer(array $remoteLabels): GmailLabelSyncer
    {
        $container = self::getContainer();

        $http = new MockHttpClient(new MockResponse((string) json_encode(['labels' => $remoteLabels])));

        $tokenManager = $this->createStub(OAuthTokenManager::class);
        $tokenManager->method('getValidAccessToken')->willReturn('token');

        return new GmailLabelSyncer(
            new GmailApiClient($http, $tokenManager, new GmailQuotaPacer(new MockClock())),
            $this->labels,
            $container->get(LabelRepository::class),
            $container->get(LabelBindingRepository::class),
            $container->get(RemoteLabelLinker::class),
            new GmailLabelColorMapper(),
            $this->em,
            new NullLogger(),
        );
    }

    private function linked(string $name, string $gmailLabelId, Account $account): Label
    {
        $label = $this->labels->customChain([$name], $account);

        self::assertNotNull($label);

        $this->labels->binding($label, $account)->gmailLabelId = $gmailLabelId;
        $this->em->flush();

        return $label;
    }

    private function message(Account $account, Label ...$labels): Message
    {
        $thread = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = 'Trip';
        $thread->normalizedSubject = 'trip';
        $thread->threadingMethod   = ThreadingMethod::References;
        $thread->messageCount      = 1;
        $thread->unreadCount       = 0;
        $thread->attachmentCount   = 0;
        $this->em->persist($thread);

        $message = new Message();
        $message->account        = $account;
        $message->gmailId        = 'gmail-' . uniqid('', true);
        $message->messageId      = uniqid('', true) . '@example.test';
        $message->subject        = 'Trip';
        $message->fromAddress    = 'agent@example.test';
        $message->bodyText       = 'Trip';
        $message->hasAttachments = false;
        $message->seenAt         = new DateTimeImmutable();
        $message->flags          = [];
        $message->receivedAt     = new DateTimeImmutable('2026-08-10 09:00:00');
        $message->sentAt         = $message->receivedAt;

        $this->em->persist($message);
        $thread->addMessage($message);

        foreach ($labels as $label) {
            $message->addLabel($label);
            $thread->addLabel($label);
        }

        $this->em->flush();

        return $message;
    }

    /** @return list<int> */
    private function messageLabels(Message $message): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT label_id FROM message_label WHERE message_id = ? ORDER BY label_id',
            [$message->id],
        ));
    }

    /** @return list<int> */
    private function threadLabels(Message $message): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT tl.label_id FROM thread_label tl JOIN message m ON m.thread_id = tl.message_thread_id WHERE m.id = ? ORDER BY tl.label_id',
            [$message->id],
        ));
    }

    private function gmailId(Label $label, Account $account): ?string
    {
        return $this->connection->fetchOne(
            'SELECT gmail_label_id FROM label_binding WHERE label_id = ? AND account_id = ?',
            [$label->id, $account->id],
        ) ?: null;
    }

    private function seed(): void
    {
        $this->user = new User();
        $this->user->email = 'gmail-deleted-' . uniqid('', true) . '@example.test';
        $this->user->nameFirst = 'Gmail';
        $this->user->nameLast = 'Deleted';
        $this->user->roles = ['ROLE_USER'];
        $this->user->password = 'x';
        $this->em->persist($this->user);

        $this->account = $this->gmailAccount('primary');
        $this->sibling = $this->gmailAccount('sibling');

        $this->em->flush();

        $this->user->addAccount($this->account);
        $this->user->addAccount($this->sibling);

        $this->em->flush();
    }

    private function gmailAccount(string $slug): Account
    {
        $account = new Account();
        $account->usr            = $this->user;
        $account->email          = $slug . '-' . uniqid('', true) . '@example.test';
        $account->username       = $account->email;
        $account->imapHost       = 'imap.gmail.com';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'smtp.gmail.com';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = AuthType::OAuth2->value;
        $account->oauthProvider  = MailProvider::Google->value;
        $account->mailEnabled    = true;

        $this->em->persist($account);

        return $account;
    }
}
