<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\MessageDateBackfillTask;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Helper\RawMessageStorage;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Tests\Infrastructure\ImapClient\UsesDovecot;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Mail a sync dated by the moment it fetched it, or by a made-up year, is
 * dated again from its original and, where that says nothing, from its IMAP
 * server (#1320).
 *
 * The rows are seeded as a sync before the fix left them: dated the day of
 * the import, with the header map HeaderNormalizer writes. Three ways back to
 * the right date are pinned — a Received header, an asctime Date read the
 * new way, and the server's INTERNALDATE for a sent copy that has neither —
 * and two things the task must not do: open a message whose Date was in the
 * plain shape, and write a date it could not find.
 *
 * The INTERNALDATE case runs against the test stack's Dovecot through the
 * real ImapConnector, because the folder-by-folder fetch is the part that
 * could quietly ask for nothing; it is skipped outside the stack, as every
 * Dovecot test is.
 */
final class MessageDateBackfillTest extends KernelTestCase
{
    use SeedsMarkerFixtures;
    use UsesDovecot;

    /** When the import ran: the date every candidate row was given. */
    private const string IMPORTED = '2026-12-28 13:00:00';

    private Connection $connection;
    private MessageDateBackfillTask $task;
    private RawMessageStorage $rawStorage;

    /** @var list<string> .eml files written to disk, which no rollback removes */
    private array $storedRawPaths = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->task       = $container->get(MessageDateBackfillTask::class);
        $this->rawStorage = $container->get(RawMessageStorage::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
    }

    protected function tearDown(): void
    {
        foreach ($this->storedRawPaths as $path) {
            $this->rawStorage->delete($path);
        }

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAMessageWithoutADateIsDatedByItsReceivedHeader(): void
    {
        $id = $this->message(
            "Received: from relay.example.test by mx.example.test; Tue, 08 Apr 2025 12:00:00 +0200\r\n" . self::BODY,
            [],
        );

        self::assertSame(Command::SUCCESS, $this->runTask());

        $message = $this->reload($id);

        self::assertSame('2025-04-08 10:00:00', $message->receivedAt?->format('Y-m-d H:i:s'));
        self::assertSame('2025-04-08 10:00:00', $message->sentAt?->format('Y-m-d H:i:s'), 'sentAt follows, as a sync writes both');
    }

    public function testAnAsctimeDateIsReadForTheYearItNamesRatherThanThisOne(): void
    {
        $id = $this->message("Date: Tue Dec  6 07:13:28 2011\r\n" . self::BODY, ['date' => 'Tue Dec  6 07:13:28 2011']);

        $this->runTask();

        self::assertSame('2011-12-06 07:13:28', $this->reload($id)->receivedAt?->format('Y-m-d H:i:s'));
    }

    /** A draft has not been sent, whatever date it is filed under. */
    public function testADraftKeepsItsMissingSentAt(): void
    {
        $id = $this->message("Date: Tue Dec  6 07:13:28 2011\r\n" . self::BODY, ['date' => 'Tue Dec  6 07:13:28 2011'], draft: true);

        $this->runTask();

        $message = $this->reload($id);

        self::assertSame('2011-12-06 07:13:28', $message->receivedAt?->format('Y-m-d H:i:s'));
        self::assertNull($message->sentAt);
    }

    /**
     * The row's date is wrong on purpose and its file would correct it: a
     * task that opened it would write. Not opening it is the claim.
     */
    public function testAMessageWithAPlainDateHeaderIsNotRead(): void
    {
        $id = $this->message("Date: Mon, 07 Apr 2025 10:00:00 +0000\r\n" . self::BODY, ['date' => 'Mon, 07 Apr 2025 10:00:00 +0000']);

        $this->runTask();

        self::assertSame(self::IMPORTED, $this->reload($id)->receivedAt?->format('Y-m-d H:i:s'));
    }

    public function testASentCopyWithNothingInItIsDatedByTheServersArrivalTime(): void
    {
        $this->pointAccountAtDovecot();

        $session = $this->dovecotSession(user: (string) $this->account->username);
        $session->append('INBOX', self::BODY, [], new DateTimeImmutable('2025-04-09 20:23:37 +0200'));
        $session->logout();

        $onServer = $this->message(self::BODY, [], uid: 1);
        // Listed under a UID the server does not have: nothing to ask, so the
        // row keeps the date it has rather than gaining one made up.
        $gone = $this->message(self::BODY, [], uid: 99);

        self::assertSame(Command::SUCCESS, $this->runTask());

        self::assertSame('2025-04-09 18:23:37', $this->reload($onServer)->receivedAt?->format('Y-m-d H:i:s'));
        self::assertSame(self::IMPORTED, $this->reload($gone)->receivedAt?->format('Y-m-d H:i:s'));
    }

    // ---------------------------------------------------------------- helpers

    private const string BODY = "From: Me <me@example.test>\r\nTo: You <you@example.test>\r\nSubject: Sent copy\r\nMessage-ID: <sent@example.test>\r\n\r\nHello.\r\n";

    private function runTask(): int
    {
        return $this->task->run(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
    }

    /**
     * The seeded account, signed in on the stack's Dovecot, which takes any
     * name with the stack's password and gives each its own mailbox.
     */
    private function pointAccountAtDovecot(): void
    {
        $host     = getenv('IMAP_TEST_HOST');
        $password = getenv('IMAP_TEST_PASSWORD');

        if (false === $host || '' === $host || false === $password) {
            self::markTestSkipped('Set IMAP_TEST_HOST and IMAP_TEST_PASSWORD to run against an IMAP server; the test stack does.');
        }

        $this->account->imapHost       = $host;
        $this->account->imapPort       = 31143;
        $this->account->imapEncryption = 'none';
        $this->account->username       = 'dates-' . bin2hex(random_bytes(6));
        $this->account->password       = $password;

        $this->em->flush();
    }

    private ?Mailbox $folder = null;

    private int $lastUid = 0;

    private function folder(): Mailbox
    {
        if (null === $this->folder) {
            $this->folder                = new Mailbox();
            $this->folder->account       = $this->account;
            $this->folder->name          = 'INBOX';
            $this->folder->fullPath      = 'INBOX';
            $this->folder->isSyncEnabled = true;
            $this->folder->isIdleEnabled = false;
            $this->em->persist($this->folder);
        }

        return $this->folder;
    }

    /**
     * A row as a sync before the fix stored it: dated the moment of the
     * import, sentAt the same unless it is a draft.
     *
     * @param array<string, string> $headers the stored header map, as HeaderNormalizer keys it
     */
    private function message(string $raw, array $headers, ?int $uid = null, bool $draft = false): int
    {
        $imported = new DateTimeImmutable(self::IMPORTED . ' UTC');

        $message                 = new Message();
        $message->account        = $this->account;
        $message->subject        = 'Sent copy';
        $message->fromAddress    = 'me@example.test';
        $message->headers        = ['from' => 'Me <me@example.test>', ...$headers];
        $message->receivedAt     = $imported;
        $message->sentAt         = true === $draft ? null : $imported;
        $message->flags          = true === $draft ? [MessageFlag::DRAFT->value] : [];
        $message->hasAttachments = false;
        $message->addLocation($this->folder(), $uid ?? ++$this->lastUid + 1000);

        $this->em->persist($message);
        $this->em->flush();

        $message->rawPath       = $this->rawStorage->store((int) $this->account->id, (int) $message->id, $raw);
        $this->storedRawPaths[] = $message->rawPath;

        $this->em->flush();

        return (int) $message->id;
    }

    private function reload(int $id): Message
    {
        $this->em->clear();

        $message = $this->em->getRepository(Message::class)->find($id);

        self::assertInstanceOf(Message::class, $message);

        return $message;
    }
}
