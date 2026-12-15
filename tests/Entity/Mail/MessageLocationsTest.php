<?php

declare(strict_types=1);

namespace App\Tests\Entity\Mail;

use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Message\MessageImapRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Where a message is kept: its locations, and the primary one that
 * Message::$mailbox / $imapUid read (#415, #434). Each case changes the
 * locations the way the code does and reads the table back in SQL, past the
 * unit of work, which is where every reader looks.
 */
final class MessageLocationsTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;

    private Account $account;
    private Mailbox $inbox;
    private Mailbox $archive;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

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

    public function testANewImapMessageGetsItsFolderAsItsOneLocation(): void
    {
        $message = $this->message($this->inbox, 11);

        self::assertSame([[$this->inbox->id, 11]], $this->locationsOf($message));
        self::assertSame($this->inbox, $message->mailbox);
        self::assertSame(11, $message->imapUid);
    }

    /**
     * POP3 takes the same path: one mailbox, no UID.
     */
    public function testAMessageWithAFolderAndNoUidStillHasALocation(): void
    {
        $message = $this->message($this->inbox, null);

        self::assertSame([[$this->inbox->id, null]], $this->locationsOf($message));
    }

    public function testAMessageWithNoFolderHasNoLocation(): void
    {
        $message = $this->message(null, null);

        self::assertSame([], $this->locationsOf($message));
        self::assertNull($message->mailbox);
        self::assertNull($message->imapUid);
    }

    /**
     * Moved in place rather than replaced, so a location keeps its id across
     * a move — on a row read back from the database too.
     */
    public function testAMoveChangesTheLocationInPlace(): void
    {
        $id     = $this->message($this->inbox, 11)->id;
        $before = $this->locationIdsOf($id);
        $this->em->clear();

        $message = $this->em->find(Message::class, $id);
        $archive = $this->em->find(Mailbox::class, $this->archive->id);
        self::assertInstanceOf(Message::class, $message);
        self::assertInstanceOf(Mailbox::class, $archive);

        $location = $message->primaryLocation();
        self::assertNotNull($location);

        $message->moveLocation($location, $archive, 7);
        $this->em->flush();

        self::assertSame([[$this->archive->id, 7]], $this->locationsOf($message));
        self::assertSame($before, $this->locationIdsOf($id));
    }

    /**
     * A copy whose UID the server had not said yet is the copy that turns up
     * in that folder, not a second one beside it.
     */
    public function testAUidForAFolderFillsTheCopyWaitingThere(): void
    {
        $message = $this->message($this->inbox, null);

        $message->addLocation($this->inbox, 12);
        $this->em->flush();

        self::assertSame([[$this->inbox->id, 12]], $this->locationsOf($message));
    }

    /**
     * Sent mail filed by the send path, before its copy comes back: the copy
     * the server reports takes the address, in place.
     */
    public function testAClaimGivesTheUnaddressedCopyItsAddress(): void
    {
        $sent    = $this->mailbox('Sent');
        $message = $this->message($sent, null);
        $before  = $this->locationIdsOf($message->id);

        $message->locate($sent, 31);
        $this->em->flush();

        self::assertSame([[$sent->id, 31]], $this->locationsOf($message));
        self::assertSame($before, $this->locationIdsOf($message->id));
    }

    /**
     * A draft is filed in Drafts, and when sent in Sent: the primary copy goes
     * there, with no UID until the server has one. No folder forgets it.
     */
    public function testFilingMovesThePrimaryCopyWithoutAnAddress(): void
    {
        $drafts  = $this->mailbox('Drafts');
        $message = $this->message(null, null);

        $message->fileIn($drafts);
        $this->em->flush();

        self::assertSame([[$drafts->id, null]], $this->locationsOf($message));

        $message->fileIn($this->archive);
        $this->em->flush();

        self::assertSame([[$this->archive->id, null]], $this->locationsOf($message));

        $message->fileIn(null);
        $this->em->flush();

        self::assertSame([], $this->locationsOf($message));
    }

    public function testUnlocatingAFolderClearsItsUids(): void
    {
        $message = $this->message($this->inbox, 11);

        self::getContainer()->get(MessageImapRepository::class)->unlocateAll($this->inbox);

        self::assertSame([[$this->inbox->id, null]], $this->locationsOf($message));
    }

    /**
     * A real folder is primary over a mirror, whichever was added first —
     * on a row read back from the database too.
     */
    public function testARealFolderIsPrimaryOverAMirror(): void
    {
        $allMail                      = $this->mailbox('All Mail');
        $allMail->mirrorsOtherFolders = true;

        $message = $this->message($allMail, 905);
        $message->addLocation($this->inbox, 11);
        $this->em->flush();

        self::assertSame($this->inbox, $message->mailbox);

        $id = $message->id;
        $this->em->clear();

        $reloaded = $this->em->find(Message::class, $id);
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertSame($this->inbox->id, $reloaded->mailbox?->id);
        self::assertSame(11, $reloaded->imapUid);
    }

    public function testLosingThePrimaryMakesAnotherCopyPrimary(): void
    {
        $message = $this->message($this->inbox, 11);
        $message->addLocation($this->archive, 4);
        $this->em->flush();

        $primary = $message->locationAt($this->inbox, 11);
        self::assertNotNull($primary);

        $message->removeLocation($primary);
        $this->em->flush();

        self::assertSame($this->archive, $message->mailbox);
        self::assertSame(4, $message->imapUid);
        self::assertSame([[$this->archive->id, 4]], $this->locationsOf($message));
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function message(?Mailbox $mailbox, ?int $uid): Message
    {
        $message                 = new Message();
        $message->account        = $this->account;

        if (null !== $mailbox) {
            $message->addLocation($mailbox, $uid);
        }

        $message->subject        = 'Located';
        $message->fromAddress    = 'sender@example.test';
        $message->hasAttachments = false;
        $message->flags          = [];
        $message->receivedAt     = new DateTimeImmutable();
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    /**
     * @return list<array{int, int|null}>
     */
    private function locationsOf(Message $message): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT mailbox_id, imap_uid FROM message_location WHERE message_id = :id ORDER BY id',
            ['id' => $message->id],
        );

        return array_map(
            static fn (array $row): array => [(int) $row['mailbox_id'], null === $row['imap_uid'] ? null : (int) $row['imap_uid']],
            $rows,
        );
    }

    /**
     * @return list<int>
     */
    private function locationIdsOf(?int $messageId): array
    {
        return array_map(
            intval(...),
            $this->connection->fetchFirstColumn('SELECT id FROM message_location WHERE message_id = :id ORDER BY id', ['id' => $messageId]),
        );
    }

    private function seed(): void
    {
        $user            = new User();
        $user->email     = 'location-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Message';
        $user->nameLast  = 'Location';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = 'location-' . uniqid('', true) . '@example.test';
        $account->username       = $account->email;
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);
        $this->account = $account;

        $this->inbox   = $this->mailbox('INBOX');
        $this->archive = $this->mailbox('Archive');

        $this->em->flush();
    }

    private function mailbox(string $path): Mailbox
    {
        $mailbox                = new Mailbox();
        $mailbox->account       = $this->account;
        $mailbox->name          = $path;
        $mailbox->fullPath      = $path;
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;
        $this->em->persist($mailbox);

        return $mailbox;
    }
}
