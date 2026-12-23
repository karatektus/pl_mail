<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261215120000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * That message.mailbox_id and imap_uid go only from an install that no longer
 * needs what used to work on them (#434): every copy in a synced folder has
 * its size, and nothing the merge job would fold is stored twice.
 *
 * Against rows written in SQL, inside the test's own transaction, so the
 * database it started with is the database it leaves.
 */
final class MessageColumnsDropMigrationTest extends KernelTestCase
{
    private Connection $connection;

    private int $account;
    private int $inbox;
    private int $starred;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();

        // The migrations directory is read by Doctrine's own loader, not by
        // Composer, so nothing has autoloaded the class by the time a test runs.
        require_once dirname(__DIR__, 2) . '/migrations/Version20261215120000.php';

        // The test database is migrated: put the columns back, as an install
        // that has not run this migration yet still has them.
        $this->migrate('down');
        $this->seed();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnInstallThatHasSizedAndMergedEverythingLosesTheColumns(): void
    {
        $this->located($this->message('<a@example.test>', 1200), $this->inbox, 11);

        $this->migrate('up');

        self::assertSame([], $this->columns());
    }

    public function testMailWithoutASizeInASyncedFolderStopsTheUpgrade(): void
    {
        $this->located($this->message('<a@example.test>', null), $this->inbox, 11);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('1 stored copies have no size');

        $this->migrate('up');
    }

    /**
     * #1200: a copy the server lists and will not describe has no size after
     * any number of sweeps, and held the upgrade back for good.
     */
    public function testACopyASweepCouldNotSizeDoesNot(): void
    {
        $this->sizesSince('2026-11-01');
        $this->located($this->message('<sized@example.test>', 1200), $this->inbox, 11);
        $this->located($this->message('<deleted@example.test>', null), $this->inbox, 12);
        $this->swept($this->inbox, '2026-12-16');

        $this->migrate('up');

        self::assertSame([], $this->columns());
    }

    /**
     * A sweep that says nothing about sizes: before the copy was stored,
     * by a release that did not ask for them, or under a release that never
     * gave anything a size.
     */
    #[DataProvider('sweepsThatProveNothing')]
    public function testACopyNoSweepHasTriedToSizeStillStopsTheUpgrade(string $sizesSince, string $swept, ?int $otherSize): void
    {
        $this->sizesSince($sizesSince);
        $this->located($this->message('<other@example.test>', $otherSize), $this->starred, 11);
        $this->located($this->message('<a@example.test>', null), $this->inbox, 12);
        $this->swept($this->inbox, $swept);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('1 stored copies have no size');

        $this->migrate('up');
    }

    /** @return iterable<string, array{string, string, ?int}> */
    public static function sweepsThatProveNothing(): iterable
    {
        yield 'swept before the copy was stored' => ['2026-11-01', '2026-12-14', 1200];
        yield 'swept before sizes existed'       => ['2026-12-20', '2026-12-16', 1200];
        yield 'nothing was ever sized'           => ['2026-11-01', '2026-12-16', null];
    }

    /** A folder nothing syncs is never swept, so it could never be sized. */
    public function testMailWithoutASizeInAFolderNobodySyncsDoesNot(): void
    {
        $this->located($this->message('<a@example.test>', null), $this->starred, 905);

        $this->migrate('up');

        self::assertSame([], $this->columns());
    }

    public function testMailStoredTwiceThatTheMergeJobWouldFoldStopsTheUpgrade(): void
    {
        $this->located($this->message('<twice@example.test>', 1200), $this->inbox, 11);
        $this->located($this->message('<twice@example.test>', 1200), $this->starred, 905);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageIsOrContains('1 messages are stored more than once');

        $this->migrate('up');
    }

    /**
     * An account kept for its calendar alone is never synced, so nothing in
     * it is ever sized or folded, and it must not hold the upgrade back
     * (#1200).
     */
    public function testMailOfAnAccountWithMailSwitchedOffDoesNot(): void
    {
        $this->connection->executeStatement('UPDATE account SET mail_enabled = false WHERE id = ?', [$this->account]);

        $this->located($this->message('<a@example.test>', null), $this->inbox, 11);
        $this->located($this->message('<twice@example.test>', 1200), $this->inbox, 12);
        $this->located($this->message('<twice@example.test>', 1200), $this->starred, 905);

        $this->migrate('up');

        self::assertSame([], $this->columns());
    }

    /** The merge job's own rule: two server ids that differ are two emails. */
    public function testTwoEmailsTheServerTellsApartDoNot(): void
    {
        $this->located($this->message('<list@example.test>', 1200, 'M1'), $this->inbox, 11);
        $this->located($this->message('<list@example.test>', 1200, 'M2'), $this->inbox, 12);

        $this->migrate('up');

        self::assertSame([], $this->columns());
    }

    public function testRolledBackTheColumnsNameThePrimaryCopy(): void
    {
        $message = $this->message('<a@example.test>', 1200);
        $this->located($message, $this->starred, 905);
        $this->located($message, $this->inbox, 11);

        $this->migrate('up');
        $this->migrate('down');

        self::assertEqualsCanonicalizing(['copies_confirmed_at', 'imap_uid', 'mailbox_id'], $this->columns());
        self::assertSame(
            ['mailbox_id' => $this->inbox, 'imap_uid' => 11],
            array_map(intval(...), (array) $this->connection->fetchAssociative('SELECT mailbox_id, imap_uid FROM message WHERE id = ?', [$message])),
            'a real folder before a mirror, as Message::primaryLocation() chooses',
        );
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function migrate(string $direction): void
    {
        $migration = new Version20261215120000($this->connection, new NullLogger());
        $migration->{$direction}(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->prepare($query->getStatement())->executeStatement();
        }
    }

    /**
     * Which of the three columns the message table has.
     *
     * @return list<string>
     */
    private function columns(): array
    {
        return array_values(array_map(strval(...), $this->connection->fetchFirstColumn(
            "SELECT column_name FROM information_schema.columns WHERE table_name = 'message'"
            . " AND column_name IN ('mailbox_id', 'imap_uid', 'copies_confirmed_at') ORDER BY column_name",
        )));
    }

    private function message(string $messageId, ?int $size, ?string $serverId = null): int
    {
        return (int) $this->connection->fetchOne(
            'INSERT INTO message (account_id, message_id, rfc822_size, server_email_id, flags, has_attachments, cancelled, created_at, updated_at)'
            . " VALUES (?, ?, ?, ?, '[]', false, false, '2026-12-15 12:00:00', '2026-12-15 12:00:00') RETURNING id",
            [$this->account, $messageId, $size, $serverId],
        );
    }

    private function located(int $message, int $mailbox, int $uid): void
    {
        $this->connection->executeStatement(
            'INSERT INTO message_location (message_id, mailbox_id, imap_uid) VALUES (?, ?, ?)',
            [$message, $mailbox, $uid],
        );
    }

    /** When this install got the release that fills sizes in. */
    private function sizesSince(string $date): void
    {
        self::assertSame(1, (int) $this->connection->executeStatement(
            'UPDATE doctrine_migration_versions SET executed_at = ? WHERE version = ?',
            [$date, 'DoctrineMigrations\\Version20261029160000'],
        ));
    }

    private function swept(int $mailbox, string $date): void
    {
        $this->connection->executeStatement('UPDATE mailbox SET swept_at = ? WHERE id = ?', [$date, $mailbox]);
    }

    /** Through the entities: these tables are not what the migration changes. */
    private function seed(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $user            = new User();
        $user->email     = 'columns-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Message';
        $user->nameLast  = 'Columns';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $em->persist($user);

        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = 'columns-' . uniqid('', true) . '@example.test';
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
        $em->persist($account);

        $inbox = $this->mailbox($account, 'INBOX', synced: true, mirror: false);
        $starred = $this->mailbox($account, 'Starred', synced: false, mirror: true);
        $em->persist($inbox);
        $em->persist($starred);
        $em->flush();

        $this->account = (int) $account->id;
        $this->inbox   = (int) $inbox->id;
        $this->starred = (int) $starred->id;
    }

    private function mailbox(Account $account, string $path, bool $synced, bool $mirror): Mailbox
    {
        $mailbox                      = new Mailbox();
        $mailbox->account             = $account;
        $mailbox->name                = $path;
        $mailbox->fullPath            = $path;
        $mailbox->isSyncEnabled       = $synced;
        $mailbox->isIdleEnabled       = false;
        $mailbox->mirrorsOtherFolders = $mirror;

        return $mailbox;
    }
}
