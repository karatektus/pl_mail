<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Infrastructure\ImapClient\ImapSession;
use App\Service\Imap\MessageSyncer;
use App\Service\Imap\ImapMailboxImporter;
use App\Service\Imap\VanishedMessageReconciler;
use App\Service\Label\LabelResolver;
use App\Service\Mail\MessageEraser;
use App\Service\Mail\MessagePurger;
use App\Tests\Infrastructure\ImapClient\UsesDovecot;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Mail the server lists and plMail does not have comes back (#845), and mail
 * on its way out does not. Against the test stack's Dovecot.
 *
 * Incremental sync never looks below lastSeenUid, so a location forgotten on
 * one wrong listing stayed forgotten however often the server listed it.
 */
final class ImapMailRecoveryTest extends KernelTestCase
{
    use SeedsMarkerFixtures;
    use UsesDovecot;

    private Connection $connection;
    private MessageSyncer $syncer;
    private ImapSession $session;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->syncer     = static::getContainer()->get(MessageSyncer::class);

        $this->session = $this->dovecotSession();

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
    }

    protected function tearDown(): void
    {
        $this->session->logout();

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAWronglyForgottenLocationComesBackOnceTheServerListsItAgain(): void
    {
        $allMail = $this->folder('All Mail', mirror: true);
        $inbox   = $this->inbox();

        $uid = $this->session->append('INBOX', $this->mail('one'));
        $this->session->uidCopy('INBOX', (string) $uid, 'All Mail');
        $this->sync($inbox);
        $this->sync($allMail);
        $id = $this->onlyMessage('one')->id;

        $this->wronglyListEmpty($inbox);
        self::assertSame(['archive'], $this->roles($this->onlyMessage('one')));

        $this->sweep($inbox);
        $this->sweep($inbox);
        $this->import($inbox);

        self::assertSame($id, $this->onlyMessage('one')->id, 'attached to the row that was kept');
        self::assertSame(['inbox'], $this->roles($this->onlyMessage('one')));
        self::assertSame(0, $this->reloaded($inbox)->importFloorUid);
        self::assertFalse($this->reloaded($inbox)->recoversMail);

        $this->sweep($inbox);
        self::assertSame([], $this->reloaded($inbox)->unstoredUids, 'and nothing is left to recover');
    }

    /** Erased outright, which is what a server wrong for long enough costs. */
    public function testMailErasedHereAndStillOnTheServerIsFetchedAgain(): void
    {
        $inbox = $this->inbox();
        $this->session->append('INBOX', $this->mail('two'));
        $this->sync($inbox);
        $this->eraseLocally('two');

        $this->sweep($inbox);
        $this->sync($inbox);
        $this->import($inbox);
        self::assertCount(0, $this->messages('two'), 'missing once: it may be on its way out');

        $this->sweep($inbox);
        $this->import($inbox);
        self::assertCount(1, $this->messages('two'));
    }

    /**
     * Without UIDPLUS a discarded draft or a moved message stays in its old
     * folder, flagged \Deleted and stored nowhere. Bringing it back would undo
     * what the user did.
     */
    public function testMailFlaggedDeletedOnTheServerIsNotRecovered(): void
    {
        $inbox = $this->inbox();
        $uid   = $this->session->append('INBOX', $this->mail('three'));
        $this->sync($inbox);
        $this->eraseLocally('three');
        $this->session->uidStore('INBOX', (string) $uid, '+', ['\\Deleted']);

        $this->recover($inbox);

        self::assertCount(0, $this->messages('three'));
        self::assertSame([], $this->reloaded($inbox)->unstoredUids);
    }

    /** A recovery under way fetches what was due, and not a draft discarded since. */
    public function testARecoveryFetchesOnlyWhatWasDue(): void
    {
        $inbox = $this->inbox();
        $this->session->append('INBOX', $this->mail('discarded'));
        $this->session->append('INBOX', $this->mail('due'));
        $this->sync($inbox);
        $this->eraseLocally('due');

        $this->sweep($inbox);
        $this->eraseLocally('discarded');
        $this->sweep($inbox);
        $this->import($inbox);

        self::assertCount(1, $this->messages('due'));
        self::assertCount(0, $this->messages('discarded'));
    }

    public function testMailDeletedForeverIsNotRecovered(): void
    {
        $inbox = $this->inbox();
        $this->session->append('INBOX', $this->mail('four'));
        $this->sync($inbox);
        static::getContainer()->get(MessagePurger::class)->purge([$this->onlyMessage('four')]);
        $this->em->clear();

        $this->recover($inbox);

        self::assertCount(0, $this->messages('four'));
        self::assertSame([], $this->reloaded($inbox)->unstoredUids, 'and no import is opened for it');
    }

    /** Asked for once. A UID that will not store is not asked for every quarter of an hour. */
    public function testAUidThatStaysUnstoredIsNotAskedForAgain(): void
    {
        $inbox = $this->inbox();
        $uid   = $this->session->append('INBOX', $this->mail('five'));
        $this->sync($inbox);
        $this->eraseLocally('five');
        $this->sweep($inbox);
        $this->sweep($inbox);

        // The import gives up without storing it.
        $mailbox                 = $this->reloaded($inbox);
        $mailbox->importFloorUid = 0;
        $mailbox->recoversMail   = false;
        $this->em->flush();

        $this->sweep($inbox);

        self::assertSame(0, $this->reloaded($inbox)->importFloorUid);
        self::assertSame([$uid => true], $this->reloaded($inbox)->unstoredUids);
    }

    /** New mail is the sync's, and a folder still being read is the import's. */
    public function testMailAboveTheMarkAndAFolderStillImportingAreLeftAlone(): void
    {
        $inbox = $this->inbox();
        $this->session->append('INBOX', $this->mail('six'));

        $this->sweep($inbox);
        self::assertSame([], $this->reloaded($inbox)->unstoredUids, 'above the mark');

        $mailbox                 = $this->reloaded($inbox);
        $mailbox->lastSeenUid    = 50;
        $mailbox->importFloorUid = 40;
        $this->em->flush();

        $this->sweep($inbox);
        self::assertSame([], $this->reloaded($inbox)->unstoredUids, 'still importing');
        self::assertSame(40, $this->reloaded($inbox)->importFloorUid);
    }

    private function inbox(): Mailbox
    {
        $inbox    = $this->folder('INBOX');
        $resolver = static::getContainer()->get(LabelResolver::class);
        $resolver->bindMailbox($resolver->systemLabel(LabelRole::Inbox, $this->account), $inbox);
        $this->em->flush();

        return $inbox;
    }

    private function wronglyListEmpty(Mailbox $mailbox): void
    {
        $mailbox = $this->reloaded($mailbox);
        static::getContainer()->get(VanishedMessageReconciler::class)->apply($mailbox, ['uidValidity' => (int) $mailbox->uidValidity, 'uids' => []]);
        $this->em->clear();
    }

    private function eraseLocally(string $name): void
    {
        static::getContainer()->get(MessageEraser::class)->erase($this->onlyMessage($name));
        $this->em->flush();
        $this->em->clear();
    }

    private function import(Mailbox $mailbox): void
    {
        static::getContainer()->get(ImapMailboxImporter::class)->importPage((int) $mailbox->id, $this->session);
        $this->em->clear();
    }

    /** Often enough for anything recoverable to have come back. */
    private function recover(Mailbox $mailbox): void
    {
        for ($round = 0; $round < 3; ++$round) {
            $this->sweep($mailbox);
            $this->import($mailbox);
        }
    }

    private function folder(string $path, bool $mirror = false): Mailbox
    {
        if ('INBOX' !== $path) {
            $this->session->create($path);
        }

        $mailbox                      = new Mailbox();
        $mailbox->account             = $this->account;
        $mailbox->name                = $path;
        $mailbox->fullPath            = $path;
        $mailbox->isSyncEnabled       = true;
        $mailbox->isIdleEnabled       = false;
        $mailbox->mirrorsOtherFolders = $mirror;
        // Imported already, so the incremental pass reads the folder from its
        // first UID rather than planning a history import.
        $mailbox->importFloorUid      = 0;
        $this->em->persist($mailbox);
        $this->em->flush();

        return $mailbox;
    }

    private function sync(Mailbox $mailbox): void
    {
        $this->syncer->syncMailbox($this->reloaded($mailbox), $this->session);
        $this->em->clear();
    }

    private function sweep(Mailbox $mailbox, ?DateTimeImmutable $now = null): void
    {
        $mailbox          = $this->reloaded($mailbox);
        $mailbox->sweptAt = null;

        static::getContainer()->get(VanishedMessageReconciler::class)->sweep($mailbox, $this->session, $now);
        $this->em->clear();
    }

    /**
     * @return list<string> the role values of the system labels the message wears, sorted
     */
    private function roles(Message $message): array
    {
        $roles = [];

        foreach ($message->labels as $label) {
            if (null !== $label->role) {
                $roles[] = $label->role->value;
            }
        }

        sort($roles);

        return $roles;
    }

    private function reloaded(Mailbox $mailbox): Mailbox
    {
        $found = $this->em->find(Mailbox::class, $mailbox->id);
        self::assertInstanceOf(Mailbox::class, $found);

        return $found;
    }

    private function mail(string $name, ?string $inReplyTo = null, ?string $subject = null): string
    {
        $subject ??= "Copy {$name}";

        return "From: Sender <sender@example.test>\r\n"
            . "To: {$this->account->email}\r\n"
            . "Subject: {$subject}\r\n"
            . "Date: Mon, 21 Sep 2026 10:00:00 +0200\r\n"
            . "Message-ID: <copy-{$name}@example.test>\r\n"
            . (null === $inReplyTo ? '' : "In-Reply-To: <copy-{$inReplyTo}@example.test>\r\nReferences: <copy-{$inReplyTo}@example.test>\r\n")
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "\r\n"
            . "The {$name} copy.\r\n";
    }

    /**
     * @return list<Message>
     */
    private function messages(string $name): array
    {
        return $this->em->getRepository(Message::class)->findBy(['account' => $this->account->id, 'messageId' => "copy-{$name}@example.test"]);
    }

    private function onlyMessage(string $name): Message
    {
        $messages = $this->messages($name);
        self::assertCount(1, $messages, 'one email, one message');

        return $messages[0];
    }
}
