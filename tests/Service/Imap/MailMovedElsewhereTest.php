<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Entity\Label\Label;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageLocation;
use App\Infrastructure\ImapClient\ImapSession;
use App\Infrastructure\Messaging\Handler\ApplyImapFlagsHandler;
use App\Infrastructure\Messaging\Message\ApplyImapFlagsMessage;
use App\Service\Imap\MailboxSyncer;
use App\Service\Imap\MessageSyncer;
use App\Service\Mail\ThreadStatusUpdater;
use App\Tests\Infrastructure\ImapClient\UsesDovecot;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Mail another client moves from one folder to another.
 *
 * The folder it went to is read within a minute; the one it left is listed in
 * full every quarter of an hour (VanishedMessageReconciler). The email used to
 * be in both until then: it wore both labels, and archiving, deleting or
 * restoring it moved the copy the server no longer had, so nothing happened
 * there. ImapCopies now asks which of the other copies are left.
 *
 * Every step is the real one, against the test stack's Dovecot: the folders
 * are found by the folder sync, the other client is a second session, and the
 * job a button queues is run by its handler.
 */
final class MailMovedElsewhereTest extends KernelTestCase
{
    use SeedsMarkerFixtures;
    use UsesDovecot;

    private const array FOLDERS = ['INBOX', 'Junk', 'Archive', 'Trash', 'Projects'];

    private Connection $connection;

    /** The other client: the same mailbox, another session. */
    private ImapSession $server;

    protected function setUp(): void
    {
        self::bootKernel();

        $user         = 'moved-' . bin2hex(random_bytes(6));
        $this->server = $this->dovecotSession(user: $user);

        foreach (['Junk', 'Archive', 'Trash', 'Projects'] as $folder) {
            $this->server->create($folder);
        }

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();

        $this->account->imapHost       = (string) getenv('IMAP_TEST_HOST');
        $this->account->imapPort       = 31143;
        $this->account->imapEncryption = null;
        $this->account->username       = $user;
        $this->account->password       = (string) getenv('IMAP_TEST_PASSWORD');
        $this->em->flush();

        static::getContainer()->get(MailboxSyncer::class)->syncForAccount($this->account);

        // Imported already, so a sync reads a folder from its first UID.
        foreach ($this->em->getRepository(Mailbox::class)->findBy(['account' => $this->account]) as $mailbox) {
            $mailbox->importFloorUid = 0;
        }

        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->logout();
        }

        if (isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function moves(): iterable
    {
        foreach (self::FOLDERS as $from) {
            foreach (self::FOLDERS as $to) {
                if ($from !== $to) {
                    yield "{$from} to {$to}" => [$from, $to];
                }
            }
        }
    }

    #[DataProvider('moves')]
    public function testItIsOnlyInTheFolderItWentTo(string $from, string $to): void
    {
        $this->movedElsewhere($from, $to);

        $this->assertOnlyIn($to);
    }

    /** @return iterable<string, array{string, string, string, string}> from, to, action, where it belongs after */
    public static function actions(): iterable
    {
        foreach (self::moves() as $name => [$from, $to]) {
            yield "{$name}, then archived" => [$from, $to, 'archive', 'Archive'];
            yield "{$name}, then deleted"  => [$from, $to, 'trash', 'Trash'];
            yield "{$name}, then restored" => [$from, $to, 'restore', 'INBOX'];
        }
    }

    /** The measure is mail that was in the second folder all along: same place, same labels. */
    #[DataProvider('actions')]
    public function testWhatIsDoneToItNextReachesTheServer(string $from, string $to, string $action, string $after): void
    {
        $this->server->append($to, $this->mail('settled'));
        $this->movedElsewhere($from, $to);

        $this->press($action, 'settled');
        $this->press($action);
        $this->runQueuedMoves();

        self::assertSame([$after], $this->foldersOnTheServer(), 'on the server');
        self::assertSame([$after], $this->folders($this->message()), 'in plMail');
        self::assertSame($this->labels($this->message('settled')), $this->labels($this->message()), 'nothing is left of the folder it was moved out of');
    }

    /** Both copies it left behind are gone, one of them in the folder it is in now. */
    public function testItCanLeaveAFolderAndComeBack(): void
    {
        $this->movedElsewhere('INBOX', 'Junk');
        $this->move('Junk', 'INBOX');

        $this->assertOnlyIn('INBOX');
    }

    /** Copied, not moved: the server has both, and so does plMail. */
    public function testACopyLeavesTheOriginalWhereItIs(): void
    {
        $moved  = $this->server->append('INBOX', $this->mail('moved'));
        $copied = $this->server->append('INBOX', $this->mail('copied'));
        $this->sync('INBOX');

        $this->server->uidCopy('INBOX', (string) $copied, 'Projects');
        $this->server->uidMove('INBOX', (string) $moved, 'Projects');
        $this->sync('Projects');

        $this->assertOnlyIn('Projects');
        self::assertSame(['INBOX', 'Projects'], $this->folders($this->message('copied')));
    }

    /** The folder it left is gone too, so the question gets no answer: its copy stays on record, and the sync goes on. */
    public function testAFolderThatDoesNotAnswerKeepsItsCopy(): void
    {
        $uid = $this->server->append('Projects', $this->mail('moved'));
        $this->sync('Projects');

        $this->server->uidMove('Projects', (string) $uid, 'INBOX');
        $this->server->select('INBOX');
        $this->server->delete('Projects');
        $this->sync('INBOX');

        self::assertSame(['Projects', 'INBOX'], $this->folders($this->message()));
    }

    /** Archived here and in the other client at once: the job finds the copy it was given gone, and nothing to do. */
    public function testAJobQueuedForTheOldCopyDoesNoHarm(): void
    {
        $uid = $this->server->append('INBOX', $this->mail('moved'));
        $this->sync('INBOX');

        $this->press('archive');
        $this->server->uidMove('INBOX', (string) $uid, 'Archive');
        $this->sync('Archive');
        $this->runQueuedMoves();

        $this->assertOnlyIn('Archive');
    }

    // ---------------------------------------------------------------- helpers

    private function movedElsewhere(string $from, string $to): void
    {
        $this->server->append($from, $this->mail('moved'));
        $this->sync($from);
        $this->move($from, $to);
    }

    /** By the other client; plMail then reads the folder it went to, and not the one it left. */
    private function move(string $from, string $to): void
    {
        $uids = $this->server->uidSearchHeader($from, 'Message-ID', 'moved@example.test');
        self::assertCount(1, $uids);

        $this->server->uidMove($from, (string) reset($uids), $to);
        $this->sync($to);
    }

    private function press(string $button, string $name = 'moved'): void
    {
        static::getContainer()->get(ThreadStatusUpdater::class)->{$button}([$this->message($name)]);
        $this->em->flush();
        $this->em->clear();
    }

    private function runQueuedMoves(): void
    {
        $transport = static::getContainer()->get('messenger.transport.export');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $handler = static::getContainer()->get(ApplyImapFlagsHandler::class);

        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof ApplyImapFlagsMessage) {
                $handler($envelope->getMessage());
            }
        }

        $this->em->flush();
        $this->em->clear();

        foreach (self::FOLDERS as $folder) {
            $this->sync($folder);
        }
    }

    private function assertOnlyIn(string $folder): void
    {
        self::assertSame([$folder], $this->foldersOnTheServer(), 'on the server');
        self::assertSame([$folder], $this->folders($this->message()), 'in plMail');
        self::assertSame([$this->folder($folder)->label?->id], $this->labels($this->message()), 'and it wears that folder\'s label alone');
    }

    /** @return list<int|null> */
    private function labels(Message $message): array
    {
        $ids = array_map(static fn (Label $label): ?int => $label->id, $message->labels->getValues());
        sort($ids);

        return $ids;
    }

    /** @return list<string> */
    private function folders(Message $message): array
    {
        return array_map(static fn (MessageLocation $location): string => (string) $location->mailbox->fullPath, $message->locations->getValues());
    }

    /** @return list<string> */
    private function foldersOnTheServer(): array
    {
        return array_values(array_filter(
            self::FOLDERS,
            fn (string $folder): bool => [] !== $this->server->uidSearchHeader($folder, 'Message-ID', 'moved@example.test'),
        ));
    }

    private function sync(string $folder): void
    {
        static::getContainer()->get(MessageSyncer::class)->syncMailbox($this->folder($folder), $this->server);
        $this->em->clear();
    }

    private function folder(string $path): Mailbox
    {
        $mailbox = $this->em->getRepository(Mailbox::class)->findOneBy(['account' => $this->account->id, 'fullPath' => $path]);
        self::assertInstanceOf(Mailbox::class, $mailbox);

        return $mailbox;
    }

    private function message(string $name = 'moved'): Message
    {
        $messages = $this->em->getRepository(Message::class)->findBy(['account' => $this->account->id, 'messageId' => "{$name}@example.test"]);
        self::assertCount(1, $messages);

        return $messages[0];
    }

    private function mail(string $name): string
    {
        return "From: Sender <sender@example.test>\r\n"
            . "To: {$this->account->email}\r\n"
            . "Subject: Mail {$name}\r\n"
            . "Date: Mon, 21 Sep 2026 10:00:00 +0200\r\n"
            . "Message-ID: <{$name}@example.test>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "\r\n"
            . "The {$name} mail.\r\n";
    }
}
