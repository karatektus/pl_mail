<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Mail\GmailSkipReason;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\GmailSkippedMessage;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Tests\Command\MailFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261130120000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which accounts come out of the update linked to a Gmail account (#842): the
 * ones Gmail already files mail for, and not the one that only shares the Gmail
 * address, which is the bug. Switching everybody off would list every collected
 * message twice from the update on; switching everybody on would keep #842.
 *
 * Only the backfill is run, as in SendSwitchMigrationTest.
 */
final class GmailCollectedByMigrationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user = MailFixtures::user($this->em, 'collectedby');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testExistingPairsStayLinkedAndASharedAddressDoesNot(): void
    {
        $gmail = $this->account('my.name@gmail.com', true);
        $off   = $this->account('switched.off@gmail.com', true);
        $off->setSetting('gmailSyncGmailifyEnabled', false);

        $work      = $this->account('me@work.test');
        $forwarded = $this->account('me@forwarded.test');
        $icloud    = $this->account('myname+apple@googlemail.com');
        $sameBox   = $this->account('myname@gmail.com');
        $stopped   = $this->account('me@stopped.test');
        $nothing   = $this->account('me@nothing.test');

        $this->carried($work, $gmail, located: true);
        $this->carried($forwarded, $gmail, located: false);
        $this->carried($icloud, $gmail, located: false);
        $this->carried($sameBox, $gmail, located: false);
        $this->carried($sameBox, $gmail, located: true);
        $this->carried($stopped, $off, located: true);
        $this->em->flush();

        $this->backfill();

        self::assertSame($gmail->id, $this->collectedBy($work));
        self::assertSame($gmail->id, $this->collectedBy($forwarded), 'another address needs no copy of its own');
        self::assertNull($this->collectedBy($icloud), 'the Gmail address in another spelling, and nothing on its own server');
        self::assertSame($gmail->id, $this->collectedBy($sameBox), 'the Gmail mailbox connected twice');
        self::assertNull($this->collectedBy($stopped), 'switched off stays off');
        self::assertNull($this->collectedBy($nothing));
    }

    /** @return iterable<string, array{string|null, string}> */
    public static function ownCopiesWithoutAFolder(): iterable
    {
        yield 'JMAP'    => ['jmapId', 'jmap-1'];
        yield 'Outlook' => ['graphId', 'graph-1'];
        yield 'POP3'    => [null, ''];
    }

    /** The Gmail mailbox connected a second time, and not over IMAP. */
    #[DataProvider('ownCopiesWithoutAFolder')]
    public function testASharedAddressWithCopiesOfItsOwnStaysLinkedWhateverFetchedThem(?string $property, string $value): void
    {
        $gmail   = $this->account('me@gmail.com', true);
        $sameBox = $this->account('me@gmail.com');

        $copy                    = $this->carried($sameBox, $gmail, located: false);
        $copy->providerThreadKey = null === $property ? null : 'thread';

        if (null !== $property) {
            $copy->{$property} = $value;
        }

        $this->em->flush();
        $this->backfill();

        self::assertSame($gmail->id, $this->collectedBy($sameBox));
    }

    /**
     * Forwarded from one Gmail account to another: the second copy is skipped
     * and written down, so no message is carried. Unlinked by the update, every
     * new one would be listed on both.
     */
    public function testTwoGmailAccountsAreLinkedByWhatOneOfThemSkipped(): void
    {
        $first  = $this->account('first@gmail.com', true);
        $second = $this->account('second@gmail.com', true);
        $third  = $this->account('third@gmail.com', true);
        $imap   = $this->account('imap@work.test');

        $this->skipped($first, 'Me <Second@gmail.com>');
        $this->skipped($first, 'xthird@gmail.com, imap@work.test');
        $this->skipped($first, 'third@gmail.com', GmailSkipReason::Unattributable);
        $this->em->flush();

        $this->backfill();

        self::assertSame($first->id, $this->collectedBy($second));
        self::assertNull($this->collectedBy($third), 'named by part of another address, and by a record of something else');
        self::assertNull($this->collectedBy($imap), 'only a Gmail account is skipped for');
        self::assertNull($this->collectedBy($first));
    }

    /** An address the account was not connected as counts too. */
    public function testASkippedMessageToAnAliasLinksTheAccountThatHasIt(): void
    {
        $first  = $this->account('first@gmail.com', true);
        $second = $this->account('second@gmail.com', true);
        $alias  = new EmailAlias($second, 'other@custom.test', EmailAliasSource::Provider);

        $second->addAlias($alias);
        $this->em->persist($alias);
        $this->skipped($first, 'other@custom.test');
        $this->em->flush();

        $this->backfill();

        self::assertSame($first->id, $this->collectedBy($second));
    }

    /** The page allows one direction, and would show No for the other. */
    public function testOfTwoAccountsCollectingForEachOtherOnlyOneIsLinked(): void
    {
        $first  = $this->account('first@gmail.com', true);
        $second = $this->account('second@gmail.com', true);

        $this->skipped($first, 'second@gmail.com');
        $this->skipped($second, 'first@gmail.com');
        $this->skipped($second, 'first@gmail.com');
        $this->em->flush();

        $this->backfill();

        self::assertSame($second->id, $this->collectedBy($first), 'more of its mail is collected');
        self::assertNull($this->collectedBy($second));
    }

    /** As much either way still links one. */
    public function testATieLinksOneDirection(): void
    {
        $first  = $this->account('first@gmail.com', true);
        $second = $this->account('second@gmail.com', true);

        $this->skipped($first, 'second@gmail.com');
        $this->skipped($second, 'first@gmail.com');
        $this->em->flush();

        $this->backfill();

        self::assertCount(1, array_filter([$this->collectedBy($first), $this->collectedBy($second)]));
    }

    /** With two Gmail accounts carrying its mail, the one that carries more. */
    public function testTheGmailAccountCarryingMoreIsTheOneLinked(): void
    {
        $little = $this->account('little@gmail.com', true);
        $much   = $this->account('much@gmail.com', true);
        $work   = $this->account('me@work.test');

        $this->carried($work, $little, located: false);
        $this->carried($work, $much, located: false);
        $this->carried($work, $much, located: false);
        $this->em->flush();

        $this->backfill();

        self::assertSame($much->id, $this->collectedBy($work));
    }

    private function account(string $email, bool $gmail = false): Account
    {
        $account        = MailFixtures::account($this->em, $this->user);
        $account->email = $email;

        if (true === $gmail) {
            $account->authType      = AuthType::OAuth2->value;
            $account->oauthProvider = 'google';
        }

        $this->em->flush();

        return $account;
    }

    private function carried(Account $owner, Account $carrier, bool $located): Message
    {
        $message                      = new Message();
        $message->account             = $owner;
        $message->gmailId             = uniqid('carried-', true);
        $message->gmailCarrierAccount = $carrier;
        $message->providerThreadKey   = uniqid('thread-', true);
        $message->messageId           = uniqid('', true) . '@example.test';
        $message->hasAttachments      = false;
        $message->flags               = [];
        $this->em->persist($message);

        if (true === $located) {
            $mailbox                = new Mailbox();
            $mailbox->account       = $owner;
            $mailbox->name          = 'INBOX';
            $mailbox->fullPath      = 'INBOX';
            $mailbox->isSyncEnabled = true;
            $mailbox->isIdleEnabled = false;
            $this->em->persist($mailbox);

            $message->addLocation($mailbox, 1);
        }

        return $message;
    }

    private function skipped(Account $account, string $to, GmailSkipReason $reason = GmailSkipReason::HeldElsewhere): void
    {
        $this->em->persist(new GmailSkippedMessage($account, uniqid('skipped-', true), $reason, ['INBOX'], ['to' => $to]));
    }

    private function backfill(): void
    {
        // Read by Doctrine's loader, not Composer's, so required here.
        require_once dirname(__DIR__, 2) . '/migrations/Version20261130120000.php';

        $migration = new Version20261130120000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            if (true === str_contains($query->getStatement(), 'UPDATE account')) {
                $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        }
    }

    private function collectedBy(Account $account): ?int
    {
        $id = $this->connection->fetchOne('SELECT gmail_collected_by_id FROM account WHERE id = ?', [$account->id]);

        return null === $id ? null : (int) $id;
    }
}
