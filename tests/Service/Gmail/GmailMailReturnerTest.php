<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Job\JobKind;
use App\Domain\Enum\Job\JobState;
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
use App\Infrastructure\Messaging\Handler\ReturnGmailMailHandler;
use App\Infrastructure\Messaging\Message\ReturnGmailMailMessage;
use App\Service\Gmail\GmailCollection;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Service\Label\LabelResolver;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Giving the mail Gmail filed under an account back to the Gmail account (#842):
 * the way out for somebody whose whole Gmail mailbox was handed to an account
 * that only signs in with the address, or who chose a Gmail account by mistake.
 *
 * Nothing a person did with the mail may be lost on the way, which is why it is
 * moved and not fetched again, and nothing the account fetched itself may go.
 */
final class GmailMailReturnerTest extends KernelTestCase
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
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testMailFiledByGmailGoesBackToTheGmailAccount(): void
    {
        $projekte = $this->gmailLabel('Label_projekte', 'Projekte');
        $filed    = $this->filed('g-1', labelIds: ['INBOX', 'Label_projekte']);
        $thread   = (int) $filed->thread?->id;

        $job = $this->giveBack();

        $filed = $this->reload($filed);
        self::assertNotNull($filed, 'moved, not erased');
        self::assertSame($this->carrier->id, $filed->account->id);
        self::assertNull($filed->gmailCarrierAccount);
        self::assertSame($this->carrier->id, $filed->thread?->account?->id);
        self::assertSame(1, $filed->thread->messageCount);
        self::assertEquals($filed->receivedAt, $filed->thread->lastMessageAt);
        self::assertContains($projekte->id, array_map(static fn (Label $label): ?int => $label->id, $filed->labels->toArray()));
        self::assertContains(LabelRole::Inbox, array_map(static fn (Label $label): ?LabelRole => $label->role, $filed->thread->labels->toArray()));
        self::assertNull($this->em->find(MessageThread::class, $thread), 'its old conversation is empty, and gone');
        self::assertSame(JobState::Done, $job->state);
        self::assertSame([1, 1], [$job->processed, $job->total]);
    }

    /** A conversation stays one, whether or not the Gmail account has part of it already. */
    public function testMessagesOfOneConversationStayTogether(): void
    {
        $there  = $this->message($this->carrier, gmailId: 'g-0', messageId: 'zero@example.test');
        $there->providerThreadKey = 'conversation';
        self::assertNotNull($there->thread);
        $there->thread->providerThreadKey = 'conversation';

        $first  = $this->filed('g-1', key: 'conversation');
        $second = $this->filed('g-2', key: 'conversation', thread: $first->thread);

        $this->giveBack();

        $there = $this->reload($there);
        self::assertSame($there?->thread?->id, $this->reload($first)?->thread?->id);
        self::assertSame($there->thread->id, $this->reload($second)?->thread?->id);
        self::assertSame(3, $there->thread->messageCount);
    }

    public function testWhatSomebodyDidWithItComesAlong(): void
    {
        $filed = $this->filed('g-1');
        $until = new DateTimeImmutable('2030-01-01 09:00:00');

        self::assertNotNull($filed->thread);
        $filed->seenAt               = new DateTimeImmutable('2026-01-01');
        $filed->pinnedAt             = new DateTimeImmutable('2026-01-02');
        $filed->thread->pinnedAt     = new DateTimeImmutable('2026-01-03');
        $filed->thread->pinnedUntil  = $until;
        $filed->thread->snoozedUntil = $until;
        $filed->thread->listedAt     = new DateTimeImmutable('2026-01-04');
        $this->em->flush();

        $this->giveBack();

        $filed = $this->reload($filed);
        self::assertNotNull($filed?->seenAt);
        self::assertNotNull($filed->pinnedAt);
        self::assertNotNull($filed->thread?->pinnedAt);
        self::assertEquals($until, $filed->thread->pinnedUntil);
        self::assertEquals($until, $filed->thread->snoozedUntil);
        self::assertNotNull($filed->thread->listedAt, 'moving it does not make it new');
    }

    /** The account's own copies, whatever fetched them, are not Gmail's to take. */
    public function testTheAccountsOwnCopiesStay(): void
    {
        $this->filed('g-1');

        $imap = $this->message($this->sibling, messageId: 'imap@example.test');
        $pop3 = $this->filed('g-3', key: null);
        $jmap = $this->filed('g-4');
        $graph = $this->filed('g-5');

        $imap->gmailId             = 'g-2';
        $imap->gmailCarrierAccount = $this->carrier;
        $imap->providerThreadKey   = 'conversation';
        $jmap->jmapId              = 'jmap-1';
        $graph->graphId            = 'graph-1';
        $this->em->flush();

        self::assertSame(1, self::getContainer()->get(GmailCollection::class)->countReturnable($this->sibling), 'nor are they counted on the page');

        $this->giveBack();

        foreach ([$imap, $pop3, $jmap, $graph] as $own) {
            self::assertSame($this->sibling->id, $this->reload($own)?->account->id);
        }
    }

    /** The rest of its old conversation stays, and is counted again. */
    public function testWhatTheAccountHasOfTheConversationStays(): void
    {
        $own   = $this->message($this->sibling, messageId: 'own@example.test');
        $filed = $this->filed('g-1', thread: $own->thread);

        self::assertNotNull($own->thread);
        $own->thread->messageCount = 2;
        $this->em->flush();

        $this->giveBack();

        self::assertSame(1, $this->reload($own)?->thread?->messageCount);
        self::assertNotSame($own->thread->id, $this->reload($filed)?->thread?->id);
    }

    /** Stored on the Gmail account since: one row per Gmail id. */
    public function testAMessageTheGmailAccountHasMeanwhileIsNotDoubled(): void
    {
        $filed = $this->filed('g-1');
        $there = $this->message($this->carrier, gmailId: 'g-1');

        $this->giveBack();

        self::assertNull($this->reload($filed));
        self::assertNotNull($this->reload($there));
    }

    public function testAnAppHearsThatItLeftTheOneAccountAndReachedTheOther(): void
    {
        $filed  = $this->filed('g-1');
        $states = self::getContainer()->get(StateManager::class);
        $from   = $states->stateFor((int) $this->sibling->id, JmapObjectType::Email);
        $to     = $states->stateFor((int) $this->carrier->id, JmapObjectType::Email);

        $this->giveBack();

        self::assertContains((string) $filed->id, $states->changesSince((int) $this->sibling->id, JmapObjectType::Email, $from)->destroyed);
        self::assertContains((string) $filed->id, $states->changesSince((int) $this->carrier->id, JmapObjectType::Email, $to)->created);
    }

    /** Linked while the job waited: the account is meant to have this mail. */
    public function testNothingMovesOnceTheTwoAreLinked(): void
    {
        $filed = $this->filed('g-1');

        $this->giveBack(link: true);

        self::assertSame($this->sibling->id, $this->reload($filed)?->account->id);
    }

    public function testItIsOfferedOnlyWhereThereIsSuchMailAndOnlyOnce(): void
    {
        $collection = self::getContainer()->get(GmailCollection::class);

        self::assertFalse($collection->queueReturn($this->sibling), 'nothing to move');

        $this->filed('g-1');

        self::assertSame(1, $collection->countReturnable($this->sibling));

        $this->sibling->gmailCollectedBy = $this->carrier;
        self::assertSame(0, $collection->countReturnable($this->sibling), 'linked, it is meant to be there');
        $this->sibling->gmailCollectedBy = null;

        self::assertTrue($collection->queueReturn($this->sibling));
        self::assertFalse($collection->queueReturn($this->sibling), 'already waiting');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function giveBack(bool $link = false): BackgroundJob
    {
        self::assertTrue(self::getContainer()->get(GmailCollection::class)->queueReturn($this->sibling));

        $job = $this->em->getRepository(BackgroundJob::class)->findOneBy(['usr' => $this->user, 'kind' => JobKind::ReturnGmailMail]);
        self::assertNotNull($job);

        if (true === $link) {
            $this->sibling->gmailCollectedBy = $this->carrier;
            $this->em->flush();
        }

        $message = new ReturnGmailMailMessage((int) $job->id, (int) $this->sibling->id);

        $this->em->clear();
        self::getContainer()->get(ReturnGmailMailHandler::class)($message);
        $this->em->clear();

        $job = $this->em->find(BackgroundJob::class, $job->id);
        self::assertNotNull($job);
        self::assertNull($job->failureReason);

        return $job;
    }

    /**
     * A row Gmail built for the account, as GmailMessageBuilder does.
     *
     * @param list<string> $labelIds
     */
    private function filed(string $gmailId, ?string $key = 'conversation-of-its-own', ?MessageThread $thread = null, array $labelIds = ['INBOX']): Message
    {
        $message = $this->message($this->sibling, gmailId: $gmailId, gmailLabelIds: $labelIds, messageId: $gmailId . '@example.test', thread: $thread, located: false);

        $message->gmailCarrierAccount = $this->carrier;
        $message->providerThreadKey   = 'conversation-of-its-own' === $key ? 'thread-' . $gmailId : $key;
        $this->em->flush();

        return $message;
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
