<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Job\JobKind;
use App\Domain\Enum\Job\JobState;
use App\Domain\Enum\Mail\GmailSkipReason;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailboxSpecialUse;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Job\BackgroundJob;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\MergeGmailTwinsHandler;
use App\Infrastructure\Messaging\Message\MergeGmailTwinsMessage;
use App\Repository\Mail\GmailSkippedMessage\GmailSkippedMessageRepository;
use App\Service\Gmail\GmailCollection;
use App\Service\Label\LabelResolver;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Merging the mail a Gmail account and the account it collects for both list
 * (#842): one row of each pair stays, and only where the two are one message.
 *
 * The second half is the one that matters. Two rows with one Message-ID are
 * also what a mail from one of the accounts to the other is, and merging those
 * would erase something received.
 */
final class GmailTwinMergerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private LabelResolver $labels;

    private User $user;
    private Account $carrier;
    private Account $sibling;
    private Mailbox $siblingInbox;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->labels     = $container->get(LabelResolver::class);

        $this->connection->beginTransaction();

        $this->seed();

        $this->sibling->gmailCollectedBy = $this->carrier;
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheCollectedAccountsCopyStaysAndTakesWhatGmailKnows(): void
    {
        $projekte = $this->gmailLabel('Label_projekte', 'Projekte');
        $own      = $this->message($this->sibling);
        $gmail    = $this->message($this->carrier, gmailId: 'twin-1', gmailLabelIds: ['INBOX', 'Label_projekte']);
        $thread   = (int) $gmail->thread?->id;

        $job = $this->merge();

        self::assertNull($this->reload($gmail));
        self::assertNull($this->em->find(MessageThread::class, $thread), 'its conversation was that message');

        $own = $this->reload($own);
        self::assertSame('twin-1', $own?->gmailId);
        self::assertSame($this->carrier->id, $own->gmailCarrierAccount?->id);
        self::assertContains($projekte->id, array_map(static fn (Label $label): ?int => $label->id, $own->labels->toArray()));
        self::assertSame(JobState::Done, $job->state);
        self::assertSame([1, 1], [$job->processed, $job->total]);
    }

    /** Where it is and whether it is read stay the IMAP server's. */
    public function testTheCopyThatStaysKeepsItsPlaceAndItsReadState(): void
    {
        $own   = $this->message($this->sibling);
        $gmail = $this->message($this->carrier, gmailId: 'twin-1', gmailLabelIds: ['TRASH']);

        $gmail->seenAt = new DateTimeImmutable();
        $this->em->flush();

        $this->merge();

        $own = $this->reload($own);
        self::assertNotNull($own);
        self::assertNull($own->seenAt);
        self::assertSame(
            [LabelRole::Inbox],
            array_values(array_filter(array_map(static fn (Label $label): ?LabelRole => $label->role, $own->labels->toArray()))),
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> what the Gmail account's row is */
    public static function rowsThatStay(): iterable
    {
        yield 'sent from Gmail'                      => [['gmailLabelIds' => ['SENT']]];
        yield 'addressed to the Gmail address too'   => [['to' => 'me@work.test, me@gmail.com']];
        yield 'pinned'                               => [['pinnedAt' => true]];
        yield 'snoozed'                              => [['snoozedUntil' => true]];
        yield 'with a label change still on its way' => [['labelsTouchedAt' => true]];
        yield 'another message'                      => [['messageId' => 'other@example.test']];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('rowsThatStay')]
    public function testARowThatIsNotSimplyCollectedStays(array $row): void
    {
        $own   = $this->message($this->sibling);
        $gmail = $this->message(
            $this->carrier,
            gmailId: 'twin-1',
            gmailLabelIds: $row['gmailLabelIds'] ?? ['INBOX'],
            to: $row['to'] ?? 'me@work.test',
            messageId: $row['messageId'] ?? 'twin@example.test',
        );

        foreach (['pinnedAt', 'snoozedUntil', 'labelsTouchedAt'] as $moment) {
            if (true === isset($row[$moment])) {
                $gmail->{$moment} = new DateTimeImmutable('+1 day');
            }
        }

        $this->em->flush();
        $this->merge();

        self::assertNotNull($this->reload($gmail));
        self::assertNull($this->reload($own)?->gmailId);
    }

    /** A conversation can be pinned without any of its messages being so. */
    public function testARowOfAPinnedConversationStays(): void
    {
        $this->message($this->sibling);
        $gmail = $this->message($this->carrier, gmailId: 'twin-1');

        self::assertNotNull($gmail->thread);
        $gmail->thread->pinnedAt = new DateTimeImmutable();
        $this->em->flush();

        $this->merge();

        self::assertNotNull($this->reload($gmail));
    }

    /** Sent from the one, received by the other: two messages. */
    public function testAMailOneAccountSentTheOtherIsLeftOnBoth(): void
    {
        $sent     = $this->message($this->sibling, from: 'me@work.test', to: 'list@list.test');
        $received = $this->message($this->carrier, gmailId: 'twin-1', from: 'me@work.test', to: 'list@list.test', deliveredTo: '');

        $this->merge();

        self::assertNotNull($this->reload($sent));
        self::assertNotNull($this->reload($received));
    }

    /** POP3, JMAP and Outlook copies have no folder, and are linked like an IMAP one. */
    public function testACopyWithNoImapFolderIsLinkedTheSame(): void
    {
        $own   = $this->message($this->sibling, located: false);
        $gmail = $this->message($this->carrier, gmailId: 'twin-1');

        $this->merge();

        self::assertNull($this->reload($gmail));
        self::assertSame($this->carrier->id, $this->reload($own)?->gmailCarrierAccount?->id);
    }

    /** Another Gmail account's copy has an id of its own and cannot take a second. */
    public function testAnotherGmailAccountsCopyKeepsItsId(): void
    {
        $this->sibling->authType      = AuthType::OAuth2->value;
        $this->sibling->oauthProvider = MailProvider::Google->value;
        $this->em->flush();

        $own   = $this->message($this->sibling, gmailId: 'its-own');
        $gmail = $this->message($this->carrier, gmailId: 'twin-1');

        $this->merge();

        self::assertNull($this->reload($gmail));
        self::assertSame('its-own', $this->reload($own)?->gmailId);

        $skipped = self::getContainer()->get(GmailSkippedMessageRepository::class)->findForAccount($this->em->find(Account::class, $this->carrier->id));

        self::assertCount(1, $skipped, 'written down, so the next listing does not fetch it again');
        self::assertSame(GmailSkipReason::HeldElsewhere, $skipped[0]->reason);
    }

    public function testTwoMessagesOfOneConversationAreBothMerged(): void
    {
        $this->message($this->sibling);
        $this->message($this->sibling, messageId: 'second@example.test');

        $first  = $this->message($this->carrier, gmailId: 'twin-1');
        $second = $this->message($this->carrier, gmailId: 'twin-2', messageId: 'second@example.test', thread: $first->thread);

        $this->merge();

        self::assertNull($this->reload($first));
        self::assertNull($this->reload($second));
    }

    /** Unlinked while the job waited: nothing is merged. */
    public function testNothingIsMergedOnceTheTwoAreUnlinked(): void
    {
        $this->message($this->sibling);
        $gmail = $this->message($this->carrier, gmailId: 'twin-1');

        $this->merge(unlink: true);

        self::assertNotNull($this->reload($gmail));
    }

    public function testASecondMergeIsNotQueuedWhileOneIsWaiting(): void
    {
        $collection = self::getContainer()->get(GmailCollection::class);

        self::assertTrue($collection->queueMerge($this->sibling));
        self::assertFalse($collection->queueMerge($this->sibling));
        self::assertFalse($collection->queueMerge($this->carrier), 'nothing collects the Gmail account\'s own mail');
    }

    /** Each collecting for the other would hand every message back and forth. */
    public function testTwoAccountsCannotCollectForEachOther(): void
    {
        $collection = self::getContainer()->get(GmailCollection::class);
        $other      = $this->account('other', true);
        $this->em->flush();

        self::assertTrue($collection->set($other, $this->carrier));
        self::assertFalse($collection->set($this->carrier, $other));
        self::assertNull($this->carrier->gmailCollectedBy);
        self::assertFalse($collection->set($this->carrier, $this->sibling), 'and only a Gmail account collects');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function merge(bool $unlink = false): BackgroundJob
    {
        self::assertTrue(self::getContainer()->get(GmailCollection::class)->queueMerge($this->sibling));

        $job = $this->em->getRepository(BackgroundJob::class)->findOneBy(['usr' => $this->user, 'kind' => JobKind::MergeGmailTwins]);
        self::assertNotNull($job);

        if (true === $unlink) {
            $this->sibling->gmailCollectedBy = null;
            $this->em->flush();
        }

        $message = new MergeGmailTwinsMessage((int) $job->id, (int) $this->carrier->id, (int) $this->sibling->id);

        $this->em->clear();
        self::getContainer()->get(MergeGmailTwinsHandler::class)($message);
        $this->em->clear();

        $job = $this->em->find(BackgroundJob::class, $job->id);
        self::assertNotNull($job);
        self::assertNull($job->failureReason);

        return $job;
    }

    private function reload(Message $message): ?Message
    {
        return $this->em->find(Message::class, $message->id);
    }

    /** @param list<string> $gmailLabelIds */
    private function message(
        Account $account,
        ?string $gmailId = null,
        array $gmailLabelIds = ['INBOX'],
        string $from = 'kunde@example.test',
        string $to = 'me@work.test',
        string $deliveredTo = 'me@gmail.com',
        string $messageId = 'twin@example.test',
        ?MessageThread $thread = null,
        bool $located = true,
    ): Message {
        $inbox = $this->labels->systemLabel(LabelRole::Inbox, $account);

        if (null === $thread) {
            $thread                    = new MessageThread();
            $thread->account           = $account;
            $thread->subject           = 'Rechnung';
            $thread->normalizedSubject = 'rechnung';
            $thread->threadingMethod   = ThreadingMethod::References;
            $thread->messageCount      = 1;
            $thread->unreadCount       = 0;
            $thread->attachmentCount   = 0;
            $thread->addLabel($inbox);
            $this->em->persist($thread);
        }

        $message                 = new Message();
        $message->account        = $account;
        $message->gmailId        = $gmailId;
        $message->gmailLabelIds  = null === $gmailId ? null : $gmailLabelIds;
        $message->messageId      = $messageId;
        $message->subject        = 'Rechnung';
        $message->fromAddress    = $from;
        $message->headers        = ['to' => $to, 'delivered-to' => $deliveredTo];
        $message->bodyText       = 'Rechnung';
        $message->hasAttachments = false;
        $message->flags          = [];
        $message->receivedAt     = new DateTimeImmutable('2026-08-10 09:00:00');
        $message->sentAt         = $message->receivedAt;
        $message->addLabel($inbox);
        $this->em->persist($message);

        if (null === $gmailId && true === $located) {
            $message->addLocation($this->siblingInbox, random_int(1, 1_000_000));
        }

        $thread->addMessage($message);
        $this->em->flush();

        return $message;
    }

    /** A label the carrier's Gmail knows, which is what a gmailLabelId on its binding means. */
    private function gmailLabel(string $gmailLabelId, string $name): Label
    {
        $label = $this->labels->customChain([$name], $this->carrier);
        self::assertNotNull($label);

        $this->labels->binding($label, $this->carrier)->gmailLabelId = $gmailLabelId;
        $this->labels->binding($label, $this->sibling);
        $this->em->flush();

        return $label;
    }

    private function mailbox(string $name, ?MailboxSpecialUse $specialUse): Mailbox
    {
        $mailbox = new Mailbox();
        $mailbox->account       = $this->sibling;
        $mailbox->name          = $name;
        $mailbox->fullPath      = $name;
        $mailbox->specialUse    = $specialUse;
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;
        $this->em->persist($mailbox);

        return $mailbox;
    }

    private function seed(): void
    {
        $this->user = new User();
        $this->user->email     = 'gmailify-' . uniqid('', true) . '@example.test';
        $this->user->nameFirst = 'Gmailify';
        $this->user->nameLast  = 'Links';
        $this->user->roles     = ['ROLE_USER'];
        $this->user->password  = 'x';
        $this->em->persist($this->user);

        $this->carrier = $this->account('carrier', true);
        $this->sibling = $this->account('sibling', false);
        $this->em->flush();

        $this->user->addAccount($this->carrier);
        $this->user->addAccount($this->sibling);

        $this->siblingInbox = $this->mailbox('INBOX', null);
        $this->em->flush();

        $this->labels->bindMailbox($this->labels->systemLabel(LabelRole::Inbox, $this->sibling), $this->siblingInbox);
        $this->labels->binding($this->labels->systemLabel(LabelRole::Inbox, $this->sibling), $this->carrier)->gmailLabelId = 'INBOX';
        $this->em->flush();
    }

    private function account(string $slug, bool $gmail): Account
    {
        $account = new Account();
        $account->usr            = $this->user;
        $account->email          = match ($slug) {
            'carrier' => 'me@gmail.com',
            'sibling' => 'me@work.test',
            default   => $slug . '@gmail.com',
        };
        $account->username       = uniqid($slug, true);
        $account->imapHost       = true === $gmail ? 'imap.gmail.com' : 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'smtp.example.test';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = true === $gmail ? AuthType::OAuth2->value : AuthType::Password->value;
        $account->oauthProvider  = true === $gmail ? MailProvider::Google->value : null;
        $account->mailEnabled    = true;

        $this->em->persist($account);

        return $account;
    }
}
