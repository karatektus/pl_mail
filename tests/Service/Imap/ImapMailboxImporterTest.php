<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Infrastructure\ImapClient\Exception\ImapConnectionException;
use App\Infrastructure\ImapClient\ImapLoop;
use App\Infrastructure\ImapClient\ImapSession;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Tests\Infrastructure\ImapClient\FakeImapServer;
use App\Entity\Mail\Mailbox;
use App\Service\Imap\ImapImportOutcome;
use App\Service\Imap\ImapMailboxImporter;
use App\Service\Imap\MessageSyncer;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A folder's history arrives newest first, a page at a time, and no single
 * message can stop it.
 *
 * A first sync used to read a folder from its oldest message to its newest in
 * one job. The mail somebody was waiting for came last, the folder after it
 * waited for all of it, and so did every other account (#42). The importer is
 * what brings the history in now: this is what one call to it does to a
 * folder, checked in the database it writes to.
 *
 * The server is a script (FakeImapServer), because the cases that matter are
 * what servers do wrong — a message listed and never returned, a connection
 * dropped mid-page — which the test stack's Dovecot will not do on request.
 * Everything else is real — the IMAP client, the importer, the paged fetch,
 * MessageSyncer and the pipeline behind it — since the claims are about what
 * ends up stored and where the floor stands, and those are the things a
 * double would be asserting into existence.
 *
 * PAGE_SIZE is fifty; the folders here hold a hundred and thirty, which is two
 * full pages and a part of one.
 */
final class ImapMailboxImporterTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private const int TOP = 130;

    private Connection $connection;
    private ImapMailboxImporter $importer;
    private int $mailboxId;

    /** @var array<int, ImapSession> */
    private array $sessions = [];

    /**
     * A message the server lists and then sends nothing for, which is what a
     * message that will not store looks like from here (iCloud does it for a
     * message deleted and not yet expunged, #96). A message the parser could
     * not read used to stand in for it; MessageParser reads everything.
     */
    private const null UNREADABLE = null;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->importer   = static::getContainer()->get(ImapMailboxImporter::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();

        // As ImapImportPlan leaves a folder whose highest UID is TOP: new mail
        // is everything above it, and the history starts just above too.
        $mailbox                 = new Mailbox();
        $mailbox->account        = $this->account;
        $mailbox->name           = 'INBOX';
        $mailbox->fullPath       = 'INBOX';
        $mailbox->isSyncEnabled  = true;
        $mailbox->lastSeenUid    = self::TOP;
        $mailbox->importFloorUid = self::TOP + 1;

        $this->em->persist($mailbox);
        $this->em->flush();

        $this->mailboxId = (int) $mailbox->id;
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheFirstPageIsTheNewestFiftyRatherThanTheOldest(): void
    {
        $server = $this->server($this->mails(range(1, self::TOP)));

        $outcome = $this->importer->importPage($this->mailboxId, $this->session($server));

        self::assertSame(ImapImportOutcome::More, $outcome);
        self::assertSame(range(81, 130), $this->storedUids());

        $mailbox = $this->row();

        self::assertSame(81, (int) $mailbox['import_floor_uid'], 'the floor stands at the lowest UID brought in');
        self::assertSame(130, (int) $mailbox['import_total']);
        self::assertSame(80, (int) $mailbox['import_remaining']);
        self::assertSame(self::TOP, (int) $mailbox['last_seen_uid'], 'the mark for new mail is not the importer\'s to move');
    }

    public function testPageAfterPageReachesTheBottomAndThenSaysSo(): void
    {
        $server = $this->server($this->mails(range(1, self::TOP)));

        self::assertSame(ImapImportOutcome::More, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(ImapImportOutcome::More, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($server)));

        self::assertSame(range(1, 130), $this->storedUids());
        self::assertSame(0, (int) $this->row()['import_floor_uid'], 'zero is "nothing left below"');
        self::assertSame(0, (int) $this->row()['import_remaining']);

        // And a finished folder is left alone: nothing more is asked of the server.
        $asked = count($server->fetched);

        self::assertSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertCount($asked, $server->fetched);
    }

    /**
     * UIDs have holes. A page is fifty MESSAGES, found by asking what exists,
     * and not a span of fifty UIDs — which in a folder somebody has tidied is
     * a handful of messages, or none.
     */
    public function testAPageIsFiftyMessagesHoweverTheirUidsAreSpread(): void
    {
        // Every third UID only.
        $server = $this->server($this->mails(range(1, self::TOP, 3)));

        $this->importer->importPage($this->mailboxId, $this->session($server));

        self::assertCount(44, $this->storedUids(), 'all forty-four of them fit one page');
        self::assertSame(0, (int) $this->row()['import_floor_uid']);
    }

    /**
     * What is already here is not downloaded again to find that out. Gmail
     * over IMAP shows every message in All Mail as well as in its folder, and
     * a folder the old oldest-first pass had half read is planned again from
     * the top; either way the stored messages are simply not asked for.
     */
    public function testMessagesAlreadyStoredAreNeverFetchedAgain(): void
    {
        $server = $this->server($this->mails(range(1, self::TOP)));

        // Fifty of them are here already: 11 to 60, one page of a folder that
        // held sixty at the time.
        $this->importer->importPage($this->mailboxId, $this->session($this->server($this->mails(range(1, 60)))));
        self::assertSame(range(11, 60), $this->storedUids());

        // Planned again from the top, as an upgrade or a rebuilt folder is.
        $this->connection->executeStatement(
            'UPDATE mailbox SET import_floor_uid = ?, import_total = NULL, import_remaining = NULL WHERE id = ?',
            [self::TOP + 1, $this->mailboxId],
        );
        $this->em->clear();

        $this->importer->importPage($this->mailboxId, $this->session($server));
        $this->importer->importPage($this->mailboxId, $this->session($server));

        $asked = array_merge(...$server->fetched);

        self::assertSame([], array_values(array_intersect($asked, range(11, 60))), 'none of the stored fifty was asked for');
        self::assertSame(80, (int) $this->row()['import_total'], 'the total is what was missing, not what the folder holds');
    }

    /**
     * A message that will not store holds the floor where it is, and the rest
     * of its page is stored all the same. The next call is that message again
     * with whatever is next below it.
     */
    public function testAMessageThatWillNotStoreCostsItselfAndIsAskedForAgain(): void
    {
        $script       = $this->mails(range(1, self::TOP));
        $script[100]  = self::UNREADABLE;
        $server       = $this->server($script);

        self::assertSame(ImapImportOutcome::Retry, $this->importer->importPage($this->mailboxId, $this->session($server)));

        self::assertSame(array_values(array_diff(range(81, 130), [100])), $this->storedUids());
        self::assertSame(self::TOP + 1, (int) $this->row()['import_floor_uid'], 'the floor has not moved past it');
        self::assertSame(1, (int) $this->row()['import_page_attempts']);

        // It parses now — a fix shipped, say. The same page is asked for
        // again: the one that failed, and the forty-nine below what is stored.
        $server->messages['INBOX'][100] = $this->mails([100])[100];

        self::assertSame(ImapImportOutcome::More, $this->importer->importPage($this->mailboxId, $this->session($server)));

        self::assertContains(100, $this->storedUids());
        self::assertSame(0, (int) $this->row()['import_page_attempts'], 'a page that goes through earns the count back');
    }

    /**
     * Held, not held for ever. After MAX_PAGE_ATTEMPTS the floor moves past
     * the message, and the folder's history goes on without it.
     */
    public function testAMessageThatNeverStoresIsPassedOverAfterFiveTries(): void
    {
        $script      = $this->mails(range(1, self::TOP));
        $script[100] = self::UNREADABLE;
        $server      = $this->server($script);

        for ($try = 1; $try < ImapMailboxImporter::MAX_PAGE_ATTEMPTS; ++$try) {
            self::assertSame(ImapImportOutcome::Retry, $this->importer->importPage($this->mailboxId, $this->session($server)), sprintf('try %d', $try));
        }

        self::assertNotSame(ImapImportOutcome::Retry, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertLessThan(100, (int) $this->row()['import_floor_uid'], 'the floor is below it now');

        // And it is not asked for again: the folder finishes without it.
        while (ImapImportOutcome::Finished !== $this->importer->importPage($this->mailboxId, $this->session($server))) {
            continue;
        }

        self::assertSame(array_values(array_diff(range(1, 130), [100])), $this->storedUids());
    }

    /**
     * The counter new mail uses is not touched from down here. The two ends
     * of a folder are read by different workers, and on one ledger a message
     * failing at each end would take the count from the other for good.
     */
    public function testTheImportKeepsItsOwnCountAndLeavesTheOneForNewMailAlone(): void
    {
        $this->connection->executeStatement(
            'UPDATE mailbox SET failed_uid = 131, failed_uid_attempts = 3 WHERE id = ?',
            [$this->mailboxId],
        );
        $this->em->clear();

        $script      = $this->mails(range(1, self::TOP));
        $script[100] = self::UNREADABLE;

        $this->importer->importPage($this->mailboxId, $this->session($this->server($script)));

        self::assertSame(131, (int) $this->row()['failed_uid']);
        self::assertSame(3, (int) $this->row()['failed_uid_attempts']);
    }

    // ── a message the server lists and will not return ───────────────────────

    /**
     * #96, an iCloud Drafts folder at 486 of 487. One UID is in the server's
     * SEARCH answer and in nothing it returns for a FETCH — most likely a
     * message deleted and not yet expunged. Alone on the last page, the fetch
     * for it comes back empty, which the library raises as a failure; that
     * left importPage() before the attempts were counted, so the import was
     * retried for ever and never gave up.
     */
    public function testAMessageTheServerListsButNeverReturnsIsGivenUpOnAndTheFolderFinishes(): void
    {
        // A hundred that arrive, in two full pages, and then the one that
        // will not — on a page of its own. That is the shape that stuck: on a
        // page it shares, it is merely absent (the test below).
        $script    = $this->mails(range(31, self::TOP));
        $script[1] = null;
        $server    = $this->server($script);

        // Everything above it, a page at a time, exactly as before.
        while (1 < count($this->missing($server))) {
            self::assertNotSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($server)));
        }

        self::assertSame(range(31, self::TOP), $this->storedUids());

        for ($try = 1; $try < ImapMailboxImporter::MAX_PAGE_ATTEMPTS; ++$try) {
            self::assertSame(ImapImportOutcome::Retry, $this->importer->importPage($this->mailboxId, $this->session($server)), sprintf('try %d', $try));
            self::assertSame($try, (int) $this->row()['import_page_attempts'], 'counted, which is what it never was');
        }

        self::assertSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(0, (int) $this->row()['import_floor_uid']);
        self::assertSame(0, (int) $this->row()['import_remaining']);
    }

    /**
     * One that will not come back among forty-nine that do is held like one
     * that will not parse: the rest of its page is stored, and it is asked
     * for again rather than passed over on the first try, since a server can
     * fail to hand a message over for reasons of its own that pass.
     */
    public function testAnAbsentMessageAmongOthersThatArriveIsAskedForAgain(): void
    {
        $script      = $this->mails(range(1, self::TOP));
        $script[100] = null;
        $server      = $this->server($script);

        self::assertSame(ImapImportOutcome::Retry, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(array_values(array_diff(range(81, 130), [100])), $this->storedUids());
        self::assertSame(1, (int) $this->row()['import_page_attempts']);
    }

    /**
     * A connection that died says nothing about the messages, and is not
     * counted as a page that held something back. Five failed tries in an hour's outage must not pass over a
     * page of somebody's mail for good.
     */
    public function testADroppedConnectionIsNotCountedAsAMessageThatWillNotCome(): void
    {
        $server              = $this->server($this->mails(range(1, self::TOP)));
        $server->dropOnFetch = true;

        for ($try = 1; $try <= ImapMailboxImporter::MAX_PAGE_ATTEMPTS + 1; ++$try) {
            try {
                // A connection of its own each time, as each retry of the
                // job gets: the last one is gone.
                $this->importer->importPage($this->mailboxId, $server->session());
                self::fail('a dead connection is the caller\'s to retry');
            } catch (ImapConnectionException) {
                // As it should.
            }
        }

        self::assertSame(0, (int) $this->row()['import_page_attempts']);
        self::assertSame(self::TOP + 1, (int) $this->row()['import_floor_uid'], 'and the floor has not moved');
    }

    /** @return list<int> the scripted UIDs not stored yet */
    private function missing(FakeImapServer $server): array
    {
        return array_values(array_diff(array_keys($server->messages['INBOX']), $this->storedUids()));
    }

    /**
     * #546: a message the sync gave up on was never asked for again. The
     * search vector refused anything with megabytes of text, so such mail was
     * tried five times and passed over, and lastSeenUid went on past it.
     * Planning the import again from the top brings in exactly those, and
     * asks for nothing that is already here.
     */
    public function testAReopenedImportFetchesWhatTheSyncGaveUpOnAndNothingElse(): void
    {
        $server = $this->server($this->mails(range(1, self::TOP)));

        // Finished, with two messages the sync passed over: one in the
        // history, one among new mail above where the import began.
        $everything = $this->server($this->mails(array_diff(range(1, self::TOP), [7, 120])));

        while (ImapImportOutcome::Finished !== $this->importer->importPage($this->mailboxId, $this->session($everything))) {
        }

        self::assertNotContains(7, $this->storedUids());
        self::assertNotContains(120, $this->storedUids());

        $reopened = static::getContainer()->get(MailboxRepository::class)->reopenImport($this->account);
        $this->em->clear();

        self::assertSame(1, $reopened);

        while (ImapImportOutcome::Finished !== $this->importer->importPage($this->mailboxId, $this->session($server))) {
        }

        self::assertSame(range(1, self::TOP), $this->storedUids());
        // Each is asked for twice, by the index pass that looks for a copy
        // already here and then for the message; what matters is which.
        $asked = array_values(array_unique(array_merge(...$server->fetched)));
        sort($asked);

        self::assertSame([7, 120], $asked, 'only the two that were missing were fetched');
    }

    /**
     * Folders that are not synced, were never planned, or never held mail are
     * left as they are. The last would get a floor of 1 and be counted as
     * importing with nothing below it to fetch.
     */
    public function testReopeningLeavesFoldersItHasNoBusinessWith(): void
    {
        $off                 = new Mailbox();
        $off->account        = $this->account;
        $off->name           = 'Starred';
        $off->fullPath       = 'Starred';
        $off->isSyncEnabled  = false;
        $off->lastSeenUid    = 40;
        $off->importFloorUid = 0;

        $unplanned                = new Mailbox();
        $unplanned->account       = $this->account;
        $unplanned->name          = 'Fresh';
        $unplanned->fullPath      = 'Fresh';
        $unplanned->isSyncEnabled = true;

        $empty                 = new Mailbox();
        $empty->account        = $this->account;
        $empty->name           = 'Empty';
        $empty->fullPath       = 'Empty';
        $empty->isSyncEnabled  = true;
        $empty->lastSeenUid    = 0;
        $empty->importFloorUid = 0;

        $this->em->persist($off);
        $this->em->persist($unplanned);
        $this->em->persist($empty);
        $this->connection->executeStatement('UPDATE mailbox SET import_floor_uid = 0 WHERE id = ?', [$this->mailboxId]);
        $this->em->flush();

        self::assertSame(1, static::getContainer()->get(MailboxRepository::class)->reopenImport($this->account));

        $floors = $this->connection->fetchAllKeyValue(
            'SELECT full_path, import_floor_uid FROM mailbox WHERE account_id = ?',
            [$this->account->id],
        );

        $floors = array_map(static fn (mixed $floor): ?int => null === $floor ? null : (int) $floor, $floors);
        ksort($floors);

        self::assertSame(['Empty' => 0, 'Fresh' => null, 'INBOX' => self::TOP + 1, 'Starred' => 0], $floors, 'only INBOX');
    }

    public function testAnEmptyFolderIsFinishedAtOnce(): void
    {
        self::assertSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($this->server([]))));
        self::assertSame(0, (int) $this->row()['import_floor_uid']);
    }

    /**
     * A floor of 1 has nothing below it. Asking anyway is `UID SEARCH UID 1:0`,
     * which Dovecot answers with BAD (UID 0 does not exist), and the folder
     * used to sit waiting on that answer, asked again every minute.
     */
    public function testAFloorOfOneIsFinishedWithoutAskingTheServer(): void
    {
        $this->connection->executeStatement('UPDATE mailbox SET import_floor_uid = 1 WHERE id = ?', [$this->mailboxId]);
        $this->em->clear();

        $server = $this->server([]);

        self::assertSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(0, (int) $this->row()['import_floor_uid']);
        self::assertSame([], $server->received('UID SEARCH'), 'no search for a range that cannot exist');
    }

    /**
     * A folder the server gives no plan for used to be asked again every
     * minute, for good, and the account said "Importing" with it (#1369).
     */
    public function testAFolderWithoutAUidNextIsLeftToTheSyncAfterFiveTries(): void
    {
        $this->unplan();

        $server = $this->server($this->mails([1, 2, 3]));
        $server->on('EXAMINE', static fn (): array => ['* 3 EXISTS', '* OK [UIDVALIDITY 1] UIDs valid', 'OK [READ-ONLY] Examined']);

        $this->assertGivesUpPlanning($server);

        // The mark for new mail never moved, so the sync brings in all of it.
        $this->sync($server);

        self::assertSame([1, 2, 3], $this->storedUids());
    }

    public function testAFolderTheServerWillNotOpenIsReadWholeOnceItDoes(): void
    {
        $this->unplan();

        $server          = $this->server($this->mails([1, 2, 3]));
        $server->folders = [];

        $this->assertGivesUpPlanning($server);

        $server->folders = ['INBOX' => []];
        $this->sync($server);

        self::assertSame([1, 2, 3], $this->storedUids());
    }

    /**
     * A folder planned again with its mark left where it was — a mirror folder
     * re-read for forgotten copies — is imported below that mark when the
     * server gives no plan. The sync reads above the mark only, so finishing
     * it instead would have given up the mail below without a word.
     */
    public function testAFolderPlannedAgainBelowItsMarkIsImportedFromTheMark(): void
    {
        // The newest thirty are here; the hundred below them are not.
        $this->importer->importPage($this->mailboxId, $this->session($this->server($this->mails(range(101, self::TOP)))));
        self::assertSame(range(101, self::TOP), $this->storedUids());

        $this->connection->executeStatement(
            'UPDATE mailbox SET import_floor_uid = NULL, import_total = NULL, import_remaining = NULL, import_page_attempts = 0 WHERE id = ?',
            [$this->mailboxId],
        );
        $this->em->clear();

        $server                  = $this->server($this->mails(range(1, self::TOP)));
        $server->states['INBOX'] = ['exists' => self::TOP, 'uidNext' => null];

        for ($try = 1; $try < ImapMailboxImporter::MAX_PAGE_ATTEMPTS; ++$try) {
            self::assertSame(ImapImportOutcome::Waiting, $this->importer->importPage($this->mailboxId, $this->session($server)));
        }

        self::assertSame(ImapImportOutcome::More, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(100, (int) $this->row()['import_total'], 'the history is what is missing below the mark');

        while (ImapImportOutcome::Finished !== $this->importer->importPage($this->mailboxId, $this->session($server))) {
        }

        self::assertSame(range(1, self::TOP), $this->storedUids());
        self::assertSame(self::TOP, (int) $this->row()['last_seen_uid'], 'the mark for new mail stays where it was');
    }

    public function testAPlanThatComesLateIsStillFollowed(): void
    {
        $this->unplan();

        $server          = $this->server($this->mails([1, 2, 3]));
        $server->folders = [];

        self::assertSame(ImapImportOutcome::Waiting, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(1, (int) $this->row()['import_page_attempts']);

        $server->folders = ['INBOX' => []];

        self::assertSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame([1, 2, 3], $this->storedUids());
        self::assertSame(3, (int) $this->row()['last_seen_uid']);
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    private function assertGivesUpPlanning(FakeImapServer $server): void
    {
        for ($try = 1; $try < ImapMailboxImporter::MAX_PAGE_ATTEMPTS; ++$try) {
            self::assertSame(ImapImportOutcome::Waiting, $this->importer->importPage($this->mailboxId, $this->session($server)));
            self::assertNull($this->row()['import_floor_uid'], 'a later try may still plan it');
        }

        self::assertSame(ImapImportOutcome::Finished, $this->importer->importPage($this->mailboxId, $this->session($server)));
        self::assertSame(0, (int) $this->row()['import_floor_uid'], 'off the importer\'s list');
        self::assertSame(0, (int) $this->row()['import_page_attempts']);
        self::assertSame([], $this->storedUids());
    }

    private function sync(FakeImapServer $server): void
    {
        $mailbox = $this->em->find(Mailbox::class, $this->mailboxId);
        self::assertNotNull($mailbox);

        static::getContainer()->get(MessageSyncer::class)->syncMailbox($mailbox, $this->session($server));
    }

    /** The folder as it is before anybody has looked at it. */
    private function unplan(): void
    {
        $this->connection->executeStatement(
            'UPDATE mailbox SET import_floor_uid = NULL, last_seen_uid = 0 WHERE id = ?',
            [$this->mailboxId],
        );
        $this->em->clear();
    }

    /**
     * A server whose INBOX holds these messages.
     *
     * @param array<int, string|null> $messages UID => the message, or null for one never returned
     */
    private function server(array $messages): FakeImapServer
    {
        $server                    = new FakeImapServer(static::getContainer()->get(ImapLoop::class));
        $server->messages['INBOX'] = $messages;

        return $server;
    }

    /** One session per server, as one import job holds one connection. */
    private function session(FakeImapServer $server): ImapSession
    {
        return $this->sessions[spl_object_id($server)] ??= $server->session();
    }

    /** @return list<int> */
    private function storedUids(): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT l.imap_uid FROM message m JOIN message_location l ON l.message_id = m.id WHERE l.mailbox_id = ? ORDER BY l.imap_uid',
            [$this->mailboxId],
        ));
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        $this->em->clear();

        return (array) $this->connection->fetchAssociative(
            'SELECT last_seen_uid, import_floor_uid, import_total, import_remaining, import_page_attempts, failed_uid, failed_uid_attempts FROM mailbox WHERE id = ?',
            [$this->mailboxId],
        );
    }

    /**
     * @param list<int> $uids
     *
     * @return array<int, string>
     */
    private function mails(array $uids): array
    {
        $mails = [];

        foreach ($uids as $uid) {
            $raw = "From: Sender <sender@example.test>\r\n"
                . "To: {$this->account->email}\r\n"
                . "Subject: History {$uid}\r\n"
                . "Date: Mon, 21 Sep 2026 10:00:00 +0200\r\n"
                . "Message-ID: <history-{$uid}@example.test>\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n\r\nHello.\r\n";

            $mails[$uid] = $raw;
        }

        return $mails;
    }
}
