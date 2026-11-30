<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Domain\Enum\Mail\GmailSkipReason;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\GmailSkippedMessage;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\SyncGmailMessageBatchHandler;
use App\Infrastructure\Messaging\Message\SyncGmailMessageBatchMessage;
use App\Repository\Mail\GmailSkippedMessage\GmailSkippedMessageRepository;
use App\Repository\Mail\Message\MessageProviderIdRepository;
use App\Repository\Mail\Message\MessageThreadingRepository;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\ImportProgress;
use App\Service\Mail\SyncNotifier;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\HubInterface;

/**
 * A Gmail message that is looked at and not stored is written down.
 *
 * #90: an import that sat at 21,964 of 24,199 and said "waiting". The 2,235
 * were messages the batch handler fetches and declines — a draft, a chat, mail
 * its headers tie to no account here — and declining left no trace, so every
 * hourly listing found them missing and fetched them all again. The import
 * ended only when it ran out of attempts, a day later.
 *
 * Through the real handler and a real batch response, because the claims are
 * about what one handled batch leaves behind and what the next one does.
 */
final class GmailSkippedMessageTest extends KernelTestCase
{
    private const string GMAIL_ID = 'gmail-skipped-1';

    private EntityManagerInterface $em;
    private Connection $connection;
    private GmailSkippedMessageRepository $skipped;
    private User $user;
    private Account $account;

    /** How many requests the handler made of Gmail. */
    private int $requests = 0;

    /** What the handler logged. */
    private BufferingLogger $log;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->log = new BufferingLogger();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->skipped    = $container->get(GmailSkippedMessageRepository::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** A chat: in the mailbox, and not mail. The one kind that is still declined. */
    public function testADeclinedMessageIsRecordedWithWhatTheDecisionWasMadeOn(): void
    {
        $this->handle(['CHAT'], to: 'Rike <rike@elsewhere.test>');

        self::assertSame(0, $this->storedCount(), 'declined, as before');

        $rows = $this->skipped->findForAccount($this->account);

        self::assertCount(1, $rows);
        self::assertSame(self::GMAIL_ID, $rows[0]->gmailId);
        self::assertSame(GmailSkipReason::Unattributable, $rows[0]->reason);
        self::assertSame(['CHAT'], $rows[0]->labelIds);
        self::assertSame('Rike <rike@elsewhere.test>', $rows[0]->headers['to'] ?? null);
        self::assertSame('sender@example.test', $rows[0]->headers['from'] ?? null);
        self::assertArrayNotHasKey('subject', $rows[0]->headers, 'why it was declined, not a copy of the mail');
    }

    /** The point of the record: the listing's next batch does not ask Gmail for it at all. */
    public function testADeclinedMessageIsNotFetchedAgainByTheNextListing(): void
    {
        $this->handle(['CHAT'], to: 'rike@elsewhere.test', onlyMissing: true);

        self::assertSame(1, $this->requests);

        $this->handle(['CHAT'], to: 'rike@elsewhere.test', onlyMissing: true);

        self::assertSame(1, $this->requests, 'nothing was asked for the second time');
        self::assertSame(1, $this->skipped->countForAccount($this->account));
    }

    /** A label change re-fetches it deliberately; that must not write a second row. */
    public function testDecliningTheSameMessageTwiceIsOneRecord(): void
    {
        $this->handle(['CHAT'], to: 'rike@elsewhere.test');
        $this->handle(['CHAT', 'STARRED'], to: 'rike@elsewhere.test');

        self::assertSame(2, $this->requests);
        self::assertSame(1, $this->skipped->countForAccount($this->account));
    }

    /** Gmail lists it and answers 404 for it: not coming, and not to be asked for hourly either. */
    public function testAMessageGmailCannotProduceIsRecordedAsUnfetchable(): void
    {
        $this->handle([], to: '', status: 404);

        $rows = $this->skipped->findForAccount($this->account);

        self::assertCount(1, $rows);
        self::assertSame(GmailSkipReason::Unfetchable, $rows[0]->reason);
        self::assertSame(404, $rows[0]->status);
        self::assertSame([], $rows[0]->headers);
    }

    /**
     * Deleted in Gmail before it was fetched — a draft's earlier autosave, mail
     * a filter removed — is the everyday case and says nothing is wrong, so it
     * is noted, not warned about. Anything else Gmail will not hand over, on
     * the last of its tries, warns with the status it answered.
     * Either way the message is recorded and not asked for again.
     */
    #[DataProvider('unfetchableStatuses')]
    public function testAnUnfetchableMessageIsLoggedByWhatGmailAnswered(int $status, string $level, string $line): void
    {
        $this->handle([], to: '', status: $status, attempts: 4);

        $logged = array_values(array_filter(
            $this->log->cleanLogs(),
            static fn (array $entry): bool => str_starts_with((string) $entry[1], 'SyncGmailMessageBatch: messages'),
        ));

        self::assertCount(1, $logged);
        self::assertSame($level, $logged[0][0]);
        self::assertSame($line, $logged[0][1]);
        self::assertStringContainsString(self::GMAIL_ID, json_encode($logged[0][2], JSON_THROW_ON_ERROR));
        self::assertSame(GmailSkipReason::Unfetchable, $this->skipped->findForAccount($this->account)[0]->reason);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function unfetchableStatuses(): iterable
    {
        yield 'not found'   => [404, 'info', 'SyncGmailMessageBatch: messages deleted in Gmail before they were fetched, skipping'];
        yield 'gone'        => [410, 'info', 'SyncGmailMessageBatch: messages deleted in Gmail before they were fetched, skipping'];
        yield 'bad request' => [400, 'warning', 'SyncGmailMessageBatch: messages permanently unfetchable, skipping'];
    }

    /**
     * Only 404 and 410 are about the message. Everything else used to be taken
     * for "gone" the first time it was answered, and the mail was lost (#843).
     */
    #[DataProvider('answersAboutSomethingElse')]
    public function testAnAnswerThatDoesNotSayTheMessageIsGoneIsAskedForAgain(int $status, int $attempts, int $next): void
    {
        $this->handle([], to: '', status: $status, attempts: $attempts, onlyMissing: true);

        self::assertSame(0, $this->skipped->countForAccount($this->account));

        $sent = $this->requeued();

        self::assertCount(1, $sent);
        self::assertSame([self::GMAIL_ID], $sent[0]->gmailIds);
        self::assertSame($next, $sent[0]->attempts);
        self::assertTrue($sent[0]->onlyMissing);
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function answersAboutSomethingElse(): iterable
    {
        yield 'bad request'            => [400, 0, 1];
        yield 'bad request, last wait' => [400, 3, 4];
        yield 'timeout'                => [408, 0, 1];
        yield 'conflict'               => [409, 0, 1];
        yield 'unreadable'             => [206, 0, 1];
        // Counted separately: a server's bad moment is never written off.
        yield 'not implemented'        => [501, 4, 4];
        yield 'proxy'                  => [520, 4, 4];
        yield 'unexplained refusal'    => [403, 4, 4];
    }

    public function testOneThatIsNeverHandedOverIsWrittenDownWithItsStatus(): void
    {
        $this->handle([], to: '', status: 400, attempts: 4);

        $rows = $this->skipped->findForAccount($this->account);

        self::assertCount(1, $rows);
        self::assertSame(400, $rows[0]->status);
        self::assertSame([], $this->requeued());
    }

    /** A 401 is about the sign-in: the job fails and the message is left alone, however often it happened. */
    public function testAMessageRefusedForTheGrantIsNotWrittenOff(): void
    {
        try {
            $this->handle([], to: '', status: 401, attempts: 4);
            self::fail('a refused sign-in must not pass for a handled batch');
        } catch (\App\Domain\Exception\OAuthGrantRevokedException) {
            // The fixture account has no refresh token to replace the refused one with.
        }

        self::assertSame(0, $this->skipped->countForAccount($this->account), 'not recorded as unfetchable');
    }

    /**
     * Declined once is not declined for good. A message recorded under the
     * old rule — which dropped anything whose headers did not name this
     * account — is stored when it is next looked at, and its record goes.
     * This is the upgrade path for every mailbox the old rule ran over.
     */
    public function testAMessageThatBecomesAttributableIsStoredAndComesOffTheRecord(): void
    {
        $this->em->persist(new GmailSkippedMessage($this->account, self::GMAIL_ID, GmailSkipReason::Unattributable, ['INBOX']));
        $this->em->flush();

        $this->handle(['INBOX'], to: 'somebody-else@elsewhere.test');

        self::assertSame(1, $this->storedCount());
        self::assertSame(0, $this->skipped->countForAccount($this->account));
    }

    // ── a batch the database refuses (#674) ──────────────────────────────────

    /**
     * One message in a batch the database will not take used to sink the
     * other 49 with it, and the listing named the same batch again every
     * hour. Now the batch is put back as batches of one.
     */
    public function testARefusedBatchIsPutBackOneMessageAtATime(): void
    {
        $this->handleBatch([
            ['id' => 'gmail-674-fine', 'threadId' => 'thread-fine'],
            ['id' => 'gmail-674-long', 'threadId' => str_repeat('t', 300)],
        ]);

        self::assertSame(0, $this->storedCount(), 'refused together, as before');
        self::assertSame(0, $this->skipped->countForAccount($this->account), 'nothing written off on a batch\'s word');

        $requeued = [];

        foreach (['ingest', 'ingest_backlog'] as $name) {
            foreach (self::getContainer()->get('messenger.transport.' . $name)->getSent() as $envelope) {
                $sent = $envelope->getMessage();

                if ($sent instanceof SyncGmailMessageBatchMessage && $sent->accountId === (int) $this->account->id) {
                    $requeued[] = $sent->gmailIds;
                }
            }
        }

        sort($requeued);

        self::assertSame([['gmail-674-fine'], ['gmail-674-long']], $requeued);
    }

    /**
     * And the one refused on its own is written down, so the listing stops
     * asking for it, instead of failing its retries into the failed queue.
     */
    public function testAMessageTheDatabaseRefusesOnItsOwnIsRecordedAsUnstorable(): void
    {
        $this->handleBatch([['id' => 'gmail-674-long', 'threadId' => str_repeat('t', 300)]]);

        $rows = $this->skipped->findForAccount($this->account);

        self::assertCount(1, $rows);
        self::assertSame('gmail-674-long', $rows[0]->gmailId);
        self::assertSame(GmailSkipReason::Unstorable, $rows[0]->reason);
        self::assertSame(0, $this->storedCount());
    }

    /** Its neighbour, handled alone, is stored as usual. */
    public function testItsNeighbourHandledAloneIsStored(): void
    {
        $this->handleBatch([['id' => 'gmail-674-fine', 'threadId' => 'thread-fine']]);

        self::assertSame(1, $this->storedCount());
        self::assertSame(0, $this->skipped->countForAccount($this->account));
    }

    // ── who a message belongs to (#90) ───────────────────────────────────────

    /**
     * The four kinds `app:gmail:skipped` found on a real mailbox, which the
     * old rule dropped and none of which belongs to any other account.
     *
     * @return iterable<string, array{0: list<string>, 1: string, 2: string, 3: ?string}>
     */
    public static function mailInThisMailbox(): iterable
    {
        yield 'sent from a "send mail as" address' => [['SENT'], 'me@work.test', 'client@elsewhere.test', null];
        yield 'delivered to a forwarding address not connected here' => [['INBOX'], 'sender@example.test', 'me@old-isp.test', 'me@old-isp.test'];
        yield 'addressed to the googlemail spelling of the account' => [['INBOX'], 'sender@example.test', 'gmail@googlemail.com', null];
        yield 'with no recipient headers at all' => [['INBOX'], 'sender@example.test', '', null];
    }

    /**
     * @param list<string> $labelIds
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mailInThisMailbox')]
    public function testMailInThisMailboxThatNoOtherAccountClaimsIsThisAccounts(array $labelIds, string $from, string $to, ?string $deliveredTo): void
    {
        $this->handle($labelIds, to: $to, from: $from, deliveredTo: $deliveredTo);

        self::assertSame(1, $this->storedCount());
        self::assertSame(0, $this->skipped->countForAccount($this->account));
    }

    public function testMailToTheGooglemailSpellingOfAGmailAddressIsThatAddresses(): void
    {
        $filter = self::getContainer()->get(\App\Service\Gmail\GmailAddressFilter::class);

        self::assertSame($filter->normalise('Kara.Tektus@gmail.com'), $filter->normalise('karatektus@googlemail.com'));
        self::assertNotSame($filter->normalise('karatektus@gmail.com'), $filter->normalise('karatektus@googlemail.de'));
    }

    /**
     * The duplicate the new rule could otherwise make. Gmail collected this
     * from another connected account — a Bcc'd newsletter, with nothing of
     * that address left in its headers — and that account's own sync holds
     * it already. It names nobody, so it would have been stored here as
     * well; it is merged into the copy that exists instead.
     */
    public function testAnUnclaimedMessageAnotherAccountAlreadyHoldsIsMergedNotStoredTwice(): void
    {
        $sibling                = new Account();
        $sibling->usr           = $this->user;
        $sibling->name          = 'Work';
        $sibling->email         = 'me@work.test';
        $sibling->username      = uniqid('work-', true);
        $sibling->authType      = AuthType::Password->value;
        $sibling->imapHost      = 'imap.work.test';
        $sibling->mailEnabled   = true;
        $sibling->gmailCollectedBy = $this->account;
        $this->em->persist($sibling);

        // On a conversation of its own account, as every stored message is:
        // that is how a copy is found (findOneForAccountByMessageId).
        $thread                    = new \App\Entity\Mail\MessageThread();
        $thread->account           = $sibling;
        $thread->subject           = 'Newsletter';
        $thread->normalizedSubject = 'newsletter';
        $thread->threadingMethod   = \App\Domain\Enum\Mail\ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable('-1 hour');
        $thread->unreadCount       = 0;
        $this->em->persist($thread);

        $copy              = new Message();
        $copy->account     = $sibling;
        $copy->thread      = $thread;
        $copy->subject     = 'Newsletter';
        $copy->fromAddress = 'news@list.test';
        $copy->messageId   = 'gmail-skipped-1@example.test';
        $copy->receivedAt  = new DateTimeImmutable('-1 hour');
        $copy->hasAttachments = false;
        $copy->flags       = [];
        $this->em->persist($copy);
        $this->em->flush();

        $this->handle(['INBOX'], to: 'list-members@list.test', from: 'news@list.test');

        self::assertSame(0, $this->storedCount(), 'not a second copy on the Gmail account');

        $this->em->refresh($copy);

        self::assertSame(self::GMAIL_ID, $copy->gmailId, 'the copy that exists learns its Gmail id instead');

        // And the import line counts it: it is in, just not on this account.
        $this->account->importTotal = 1;
        $this->em->flush();

        self::assertSame(1, self::getContainer()->get(ImportProgress::class)->forUser($this->user)[0]->done);
    }

    // ── an account Gmail is not said to collect for (#842) ──────────────────

    /**
     * An iCloud account under the Gmail address, because the Apple ID is that
     * address. Gmail stamps its own address into Delivered-To, so every message
     * named that account, and the whole Gmail mailbox was filed under it.
     */
    public function testMailToTheGmailAddressStaysOnGmailWhenAnotherAccountHasThatAddress(): void
    {
        $this->seedUnlinkedSibling((string) $this->account->email);

        $this->handle(['INBOX'], to: (string) $this->account->email, deliveredTo: (string) $this->account->email);

        $stored = $this->em->getRepository(Message::class)->findOneBy(['gmailId' => self::GMAIL_ID]);

        self::assertNotNull($stored);
        self::assertSame($this->account, $stored->account);
        self::assertNull($stored->gmailCarrierAccount);
    }

    /**
     * Listed twice rather than not at all: with the old switch off, mail that
     * named another address was declined (#205).
     */
    public function testCollectedMailForAnUnlinkedAccountIsStoredRatherThanDeclined(): void
    {
        $this->seedUnlinkedSibling('me@work.test');

        $this->handle(['INBOX'], to: 'me@work.test', deliveredTo: 'gmail@example.test');

        self::assertSame(1, $this->storedCount());
        self::assertSame(0, $this->skipped->countForAccount($this->account));
    }

    /** Nor is an unlinked account's own copy touched. */
    public function testAnUnlinkedAccountsCopyIsNotMergedInto(): void
    {
        $copy = $this->seedCopy($this->seedUnlinkedSibling('me@work.test'), '');

        $this->handle(['INBOX'], to: 'list-members@list.test', from: 'news@list.test');

        $this->em->refresh($copy);

        self::assertSame('', $copy->gmailId);
        self::assertNull($copy->gmailCarrierAccount);
        self::assertSame(1, $this->storedCount());
    }

    /** Linked to one Gmail account is not linked to another. */
    public function testAnAccountCollectedByAnotherGmailAccountDoesNotTakeThisOnesMail(): void
    {
        $other   = $this->seedGmailSibling(linked: false);
        $sibling = $this->seedUnlinkedSibling('me@work.test');

        $sibling->gmailCollectedBy = $other;
        $this->em->flush();

        $this->handle(['INBOX'], to: 'me@work.test', deliveredTo: 'me@work.test');

        self::assertSame(1, $this->storedCount());
    }

    /** The case the link is for: the collected account gets its mail, and this one no copy. */
    public function testCollectedMailForALinkedAccountIsFiledUnderIt(): void
    {
        $sibling = $this->seedImapSibling();

        $this->handle(['INBOX'], to: 'me@work.test', deliveredTo: 'gmail@example.test');

        $stored = $this->em->getRepository(Message::class)->findOneBy(['gmailId' => self::GMAIL_ID]);

        self::assertSame($sibling, $stored?->account);
        self::assertSame($this->account, $stored->gmailCarrierAccount);
    }

    /** A Gmail mailbox connected twice, and linked: one row, on the IMAP account. */
    public function testTheSameMailboxConnectedTwiceIsListedOnceWhenLinked(): void
    {
        $sibling        = $this->seedImapSibling();
        $sibling->email = (string) $this->account->email;
        $this->em->flush();

        $this->handle(['INBOX'], to: (string) $this->account->email, deliveredTo: (string) $this->account->email);

        self::assertSame(0, $this->storedCount());
        self::assertSame($sibling, $this->em->getRepository(Message::class)->findOneBy(['gmailId' => self::GMAIL_ID])?->account);
    }

    /**
     * The limit the handbook states: mail Bcc'd to the other address names
     * nobody, and Gmail's own stamp is all there is, so it is kept here.
     */
    public function testBccdCollectedMailThatNamesNobodyIsKeptHere(): void
    {
        $this->seedImapSibling();
        $this->em->flush();

        $this->handle(['INBOX'], to: 'list-members@list.test', deliveredTo: 'gmail@example.test');

        self::assertSame(1, $this->storedCount());
    }

    // ── another Gmail account's own copy (discussion #168) ───────────────────

    /**
     * Mail forwarded from one connected Gmail account to another: Delivered-To
     * names the first, so it is attributed there, and that account's own sync
     * holds it under its own Gmail id. Merging used to write this mailbox's id
     * over that one — the row then answered to neither mailbox properly, and
     * its own sync stored the message a second time.
     */
    public function testAnotherGmailAccountsOwnCopyKeepsItsGmailId(): void
    {
        $sibling = $this->seedGmailSibling();
        $copy    = $this->seedCopy($sibling, 'sibling-own-id');

        $this->handle(['INBOX'], to: 'other@gmail.com', deliveredTo: 'other@gmail.com');

        $this->em->refresh($copy);

        self::assertSame('sibling-own-id', $copy->gmailId, 'its own mailbox\'s id, not this one\'s');
        self::assertNull($copy->gmailCarrierAccount);
        self::assertSame(0, $this->storedCount(), 'not a second copy on this account either');

        $rows = $this->skipped->findForAccount($this->account);

        self::assertCount(1, $rows, 'written down, so the import counts it and stops asking');
        self::assertSame(\App\Domain\Enum\Mail\GmailSkipReason::HeldElsewhere, $rows[0]->reason);

        // A label change re-fetches it; the record stays, and stays one.
        $this->handle(['INBOX', 'STARRED'], to: 'other@gmail.com', deliveredTo: 'other@gmail.com');

        self::assertSame(1, $this->skipped->countForAccount($this->account));
    }

    /** The same, for a message nobody claims and the other Gmail account holds. */
    public function testAnUnclaimedMessageAnotherGmailAccountHoldsIsNotMergedIntoIt(): void
    {
        $sibling = $this->seedGmailSibling();
        $copy    = $this->seedCopy($sibling, 'sibling-own-id');

        $this->handle(['INBOX'], to: 'list-members@list.test', from: 'news@list.test');

        $this->em->refresh($copy);

        self::assertSame('sibling-own-id', $copy->gmailId);
        self::assertSame(0, $this->storedCount());
    }

    /**
     * What an installation the old merge ran over looks like: the other
     * account's row carries this mailbox's id, and its own sync has stored
     * the message again under its own. Two rows, one Message-ID. Handling
     * this id again picked either by Message-ID and wrote the id onto it —
     * onto the second row, a duplicate key, and the whole batch failed and
     * was fetched again on every retry.
     */
    public function testAnIdAlreadyMergedIsFoundByItselfNotByMessageId(): void
    {
        $sibling = $this->seedGmailSibling();
        $own     = $this->seedCopy($sibling, 'sibling-own-id');
        $merged  = $this->seedCopy($sibling, self::GMAIL_ID);

        $merged->gmailCarrierAccount = $this->account;
        $this->em->flush();

        $this->handle(['INBOX'], to: 'other@gmail.com', deliveredTo: 'other@gmail.com');
        $this->handle(['INBOX', 'STARRED'], to: 'other@gmail.com', deliveredTo: 'other@gmail.com');

        $this->em->refresh($own);
        $this->em->refresh($merged);

        self::assertSame('sibling-own-id', $own->gmailId);
        self::assertSame(self::GMAIL_ID, $merged->gmailId);
        self::assertSame(['INBOX', 'STARRED'], $merged->gmailLabelIds);
    }

    /** A Gmail draft is a draft here: in Drafts, flagged as one. */
    public function testAGmailDraftIsStoredAsADraft(): void
    {
        $this->handle(['DRAFT'], to: 'rike@elsewhere.test');

        $draft = $this->em->getRepository(Message::class)->findOneBy(['account' => $this->account]);

        self::assertNotNull($draft);
        self::assertTrue($draft->isDraft());
    }

    /**
     * 21,964 of 24,199 with nothing still to come. The total is Google's count
     * of the mailbox, so what was looked at and declined has to count as done.
     */
    public function testTheImportLineCountsADeclinedMessageAsDealtWith(): void
    {
        $this->account->importTotal = 1;
        $this->em->flush();

        $progress = self::getContainer()->get(ImportProgress::class);

        self::assertSame(0, $progress->forUser($this->user)[0]->done);

        $this->handle(['CHAT'], to: 'rike@elsewhere.test');

        self::assertSame(1, $progress->forUser($this->user)[0]->done);
    }

    // ── an address the account was not connected as (#823) ──────────────────

    /**
     * The report: a Google account whose primary address changed after it
     * was connected. Gmail lists the new address as its primary send-as, the
     * old one is switched off, and Account::$email is still the old one.
     * Mail from another of the user's Gmail accounts arrived Delivered-To
     * the new address, named nobody by $email, matched that account's Sent
     * copy by Message-ID, and was left there — never in this inbox.
     */
    public function testMailToTheAccountsNewPrimaryAddressIsStoredHereNotLeftWithTheSender(): void
    {
        $this->renamePrimary('renamed@custom.test');

        $sibling = $this->seedGmailSibling();
        $sent    = $this->seedCopy($sibling, 'sibling-sent-id');

        $sent->fromAddress   = 'other@gmail.com';
        $sent->gmailLabelIds = ['SENT'];
        $this->em->flush();

        $this->handle(['INBOX', 'UNREAD'], to: 'renamed@custom.test', from: 'other@gmail.com', deliveredTo: 'renamed@custom.test');

        self::assertSame(1, $this->storedCount(), 'in this inbox');
        self::assertSame(0, $this->skipped->countForAccount($this->account), 'and not written down as held elsewhere');

        $this->em->refresh($sent);

        self::assertSame('sibling-sent-id', $sent->gmailId, 'the sender\'s copy is left as it was');
    }

    /**
     * Bcc'd from another of the user's accounts: the headers name nobody,
     * whatever the addresses. The other account's row is what it SENT, not
     * a copy of what this mailbox received, so it is no reason to keep the
     * message out of this inbox.
     */
    public function testMailBccdFromAnotherOwnAccountIsNotTakenForThatAccountsCopy(): void
    {
        $sibling = $this->seedGmailSibling();
        $sent    = $this->seedCopy($sibling, 'sibling-sent-id');

        $sent->fromAddress = 'other@gmail.com';
        $this->em->flush();

        $this->handle(['INBOX'], to: 'someone@elsewhere.test', from: 'other@gmail.com');

        self::assertSame(1, $this->storedCount());
        self::assertSame(0, $this->skipped->countForAccount($this->account));
    }

    /**
     * What the aliases must not do. A Gmail account that sends as the user's
     * work address holds it as a send-as alias; mail collected for the work
     * account still belongs to the work account it is linked to.
     */
    public function testASendAsAliasForAnotherAccountsAddressDoesNotTakeItsMail(): void
    {
        $this->seedImapSibling();
        $this->account->addAlias(new EmailAlias($this->account, 'gmail@example.test', EmailAliasSource::Provider, EmailAliasStatus::Primary));
        $this->account->addAlias(new EmailAlias($this->account, 'me@work.test', EmailAliasSource::Provider));
        $this->em->flush();

        $this->handle(['INBOX'], to: 'me@work.test', deliveredTo: 'gmail@example.test');

        self::assertSame(0, $this->storedCount());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * The account's Google primary address is now $address: Gmail lists it
     * as the default send-as, and the one it was connected as is switched off.
     * Account::$email is left at the old one, as it is on a real install.
     */
    private function renamePrimary(string $address): void
    {
        foreach ([
            new EmailAlias($this->account, (string) $this->account->email, EmailAliasSource::Provider, EmailAliasStatus::Inactive),
            new EmailAlias($this->account, $address, EmailAliasSource::Provider, EmailAliasStatus::Primary),
        ] as $alias) {
            $this->account->addAlias($alias);
            $this->em->persist($alias);
        }

        $this->em->flush();
    }

    private function storedCount(): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(m.id) FROM ' . Message::class . ' m WHERE m.account = :account',
        )->setParameter('account', $this->account)->getSingleScalarResult();
    }

    /**
     * Run the batch handler for the one message, with Gmail answering this.
     *
     * @param list<string> $labelIds
     */
    private function handle(
        array $labelIds,
        string $to,
        int $status = 200,
        bool $onlyMissing = false,
        string $from = 'sender@example.test',
        ?string $deliveredTo = null,
        int $attempts = 0,
    ): void {
        $payload = json_encode([
            'id'           => self::GMAIL_ID,
            'threadId'     => 'gmail-skipped-thread',
            'labelIds'     => $labelIds,
            'internalDate' => (string) (time() * 1000),
            'payload'      => [
                'headers' => array_values(array_filter([
                    ['name' => 'Message-ID', 'value' => '<gmail-skipped-1@example.test>'],
                    ['name' => 'Subject', 'value' => 'About the invoice'],
                    ['name' => 'From', 'value' => $from],
                    '' === $to ? null : ['name' => 'To', 'value' => $to],
                    null === $deliveredTo ? null : ['name' => 'Delivered-To', 'value' => $deliveredTo],
                ])),
            ],
        ], JSON_THROW_ON_ERROR);

        $boundary = 'batch_plmail_test';

        $body = "--{$boundary}\r\n"
            . "Content-Type: application/http\r\n"
            . "Content-ID: <response-" . self::GMAIL_ID . ">\r\n"
            . "\r\n"
            . (200 === $status ? "HTTP/1.1 200 OK\r\n" : "HTTP/1.1 {$status} Not Found\r\n")
            . "Content-Type: application/json\r\n"
            . "\r\n"
            . (200 === $status ? $payload : '{"error":{"code":' . $status . ',"message":"Requested entity was not found."}}') . "\r\n"
            . "--{$boundary}--";

        $httpClient = new MockHttpClient(function () use ($body, $boundary): MockResponse {
            ++$this->requests;

            return new MockResponse($body, [
                'response_headers' => ['content-type' => 'multipart/mixed; boundary="' . $boundary . '"'],
            ]);
        });

        $handler = $this->handler($httpClient);

        $handler(new SyncGmailMessageBatchMessage((int) $this->account->id, [self::GMAIL_ID], null, $onlyMissing, $attempts));

        $this->em->flush();
    }

    /** @return list<SyncGmailMessageBatchMessage> what this account has back on the queues */
    private function requeued(): array
    {
        $requeued = [];

        foreach (['ingest', 'ingest_backlog'] as $name) {
            foreach (self::getContainer()->get('messenger.transport.' . $name)->getSent() as $envelope) {
                $sent = $envelope->getMessage();

                if ($sent instanceof SyncGmailMessageBatchMessage && $sent->accountId === (int) $this->account->id) {
                    $requeued[] = $sent;
                }
            }
        }

        return $requeued;
    }

    /**
     * Run the batch handler for these messages, all of which Gmail answers.
     *
     * @param list<array{id: string, threadId: string}> $messages
     */
    private function handleBatch(array $messages): void
    {
        $boundary = 'batch_plmail_test';
        $body     = '';

        foreach ($messages as $message) {
            $payload = json_encode([
                'id'           => $message['id'],
                'threadId'     => $message['threadId'],
                'labelIds'     => ['INBOX'],
                'internalDate' => (string) (time() * 1000),
                'payload'      => [
                    'headers' => [
                        ['name' => 'Message-ID', 'value' => '<' . $message['id'] . '@example.test>'],
                        ['name' => 'Subject', 'value' => 'About the invoice'],
                        ['name' => 'From', 'value' => 'sender@example.test'],
                        ['name' => 'To', 'value' => 'gmail@example.test'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR);

            $body .= "--{$boundary}\r\n"
                . "Content-Type: application/http\r\n"
                . "Content-ID: <response-" . $message['id'] . ">\r\n"
                . "\r\n"
                . "HTTP/1.1 200 OK\r\n"
                . "Content-Type: application/json\r\n"
                . "\r\n"
                . $payload . "\r\n";
        }

        $body .= "--{$boundary}--";

        $httpClient = new MockHttpClient(function () use ($body, $boundary): MockResponse {
            ++$this->requests;

            return new MockResponse($body, [
                'response_headers' => ['content-type' => 'multipart/mixed; boundary="' . $boundary . '"'],
            ]);
        });

        $handler = $this->handler($httpClient);

        $handler(new SyncGmailMessageBatchMessage((int) $this->account->id, array_column($messages, 'id')));
    }

    private function handler(MockHttpClient $httpClient): SyncGmailMessageBatchHandler
    {
        $container = self::getContainer();
        $pacer     = new \App\Service\Gmail\GmailQuotaPacer(new \Symfony\Component\Clock\MockClock());

        return new SyncGmailMessageBatchHandler(
            self::getContainer()->get(MessageThreadingRepository::class),
            self::getContainer()->get(MessageProviderIdRepository::class),
            $container->get('App\Repository\Mail\Account\AccountRepository'),
            new GmailApiClient($httpClient, $container->get('App\Service\OAuth\OAuthTokenManager'), $pacer),
            $container->get('App\Service\Gmail\GmailMessageBuilder'),
            $container->get('App\Service\Gmail\GmailAddressFilter'),
            $container->get('App\Service\HarvestContactsService'),
            new SyncNotifier($this->createStub(HubInterface::class), new NullLogger()),
            $container->get('messenger.default_bus'),
            $container->get('App\Service\Mail\PostIngestPipeline'),
            $this->em,
            $container->get('App\Jmap\State\StateManager'),
            $this->log,
            $container->get('App\Service\Label\ThreadLabelSynchronizer'),
            $container->get('App\Service\Mail\ThreadStatusUpdater'),
            $container->get('App\Service\Mail\MessageCategorizer'),
            $container->get('App\Service\Imap\MessageThreader'),
            new \App\Service\Mail\SyncOrigin(),
            $pacer,
            $this->skipped,
            $container->get('doctrine'),
        );
    }

    private function seedAccount(): Account
    {
        $account                 = new Account();
        $account->usr            = $this->user;
        $account->name           = 'Gmail fixture';
        $account->email          = 'gmail@example.test';
        $account->username       = uniqid('gmail-', true);
        $account->imapHost       = 'imap.gmail.com';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';

        $account->authType         = AuthType::OAuth2->value;
        $account->oauthProvider    = 'google';
        $account->oauthAccessToken = 'test-access-token';
        $account->oauthTokenExpiry = new DateTimeImmutable('+1 day');
        $account->mailEnabled      = true;

        $this->em->persist($account);
        $this->em->flush();

        $this->user->addAccount($account);
        $this->em->flush();

        return $account;
    }

    /** An IMAP account of the same user, the address Gmail collects for. */
    private function seedImapSibling(): Account
    {
        $sibling           = new Account();
        $sibling->usr      = $this->user;
        $sibling->name     = 'Work';
        $sibling->email    = 'me@work.test';
        $sibling->username = uniqid('work-', true);
        $sibling->authType = AuthType::Password->value;
        $sibling->imapHost = 'imap.work.test';
        $sibling->mailEnabled = true;
        $sibling->gmailCollectedBy = $this->account;
        $this->em->persist($sibling);
        $this->em->flush();

        return $sibling;
    }

    /** The same, with nobody having said that Gmail collects for it. */
    private function seedUnlinkedSibling(string $email): Account
    {
        $sibling                   = $this->seedImapSibling();
        $sibling->email            = $email;
        $sibling->gmailCollectedBy = null;
        $this->em->flush();

        return $sibling;
    }

    /** A second Gmail account of the same user, synced through the API itself. */
    private function seedGmailSibling(bool $linked = true): Account
    {
        $sibling                   = new Account();
        $sibling->usr              = $this->user;
        $sibling->name             = 'Other Gmail';
        $sibling->email            = 'other@gmail.com';
        $sibling->username         = uniqid('gmail-other-', true);
        $sibling->imapHost         = 'imap.gmail.com';
        $sibling->authType         = AuthType::OAuth2->value;
        $sibling->oauthProvider    = 'google';
        $sibling->oauthAccessToken = 'test-access-token';
        $sibling->oauthTokenExpiry = new DateTimeImmutable('+1 day');
        $sibling->mailEnabled      = true;
        $sibling->gmailCollectedBy = $linked ? $this->account : null;
        $this->em->persist($sibling);
        $this->em->flush();

        return $sibling;
    }

    /** That account's copy of the test message, on a conversation of its own. */
    private function seedCopy(Account $owner, string $gmailId): Message
    {
        $thread                    = new \App\Entity\Mail\MessageThread();
        $thread->account           = $owner;
        $thread->subject           = 'About the invoice';
        $thread->normalizedSubject = 'about the invoice';
        $thread->threadingMethod   = \App\Domain\Enum\Mail\ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable('-1 hour');
        $thread->unreadCount       = 0;
        $this->em->persist($thread);

        $copy                 = new Message();
        $copy->account        = $owner;
        $copy->thread         = $thread;
        $copy->subject        = 'About the invoice';
        $copy->fromAddress    = 'sender@example.test';
        $copy->messageId      = 'gmail-skipped-1@example.test';
        $copy->gmailId        = $gmailId;
        $copy->gmailLabelIds  = ['INBOX'];
        $copy->receivedAt     = new DateTimeImmutable('-1 hour');
        $copy->hasAttachments = false;
        $copy->flags          = [];
        $this->em->persist($copy);
        $this->em->flush();

        return $copy;
    }

    private function seedUser(): User
    {
        $user            = new User();
        $user->email     = 'gmail-skipped-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Gmail';
        $user->nameLast  = 'Skipped';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
