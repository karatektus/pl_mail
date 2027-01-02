<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupUsers;
use App\Service\Mail\MailboxHolders;
use App\Service\Backup\ConfigBackupImporter;
use App\Service\Mail\UnifiedInboxes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Who may reach a shared mailbox travels with a config backup (#597), keyed by
 * the owner's address, the mailbox's address and the person or group, since
 * ids mean nothing on another install.
 */
final class ConfigBackupMailboxAccessTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM account_access');
        $this->em->getConnection()->executeStatement('DELETE FROM shared_mailbox_preference');
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testTheExportKeysEachRowByMailboxAndMember(): void
    {
        $owner   = $this->user('owner');
        $mailbox = $this->mailbox($owner);
        $alex    = $this->user('alex');
        $support = new Group('Support');
        $this->em->persist($support);

        $row            = AccountAccess::forUser($mailbox, $alex);
        $row->mailRight = MailRight::Organize;
        $row->sendRight = SendRight::OnBehalf;
        $this->em->persist($row);

        $groupRow         = AccountAccess::forGroup($mailbox, $support);
        $groupRow->manage = true;
        $this->em->persist($groupRow);
        $this->em->flush();

        $exported = self::getContainer()->get(ConfigBackupDatabase::class)->export()[ConfigBackupDatabase::MAILBOX_ACCESS];

        $prefix = $owner->email . '|' . $mailbox->email . '|';

        self::assertSame([
            $prefix . 'group:Support' => ['mail' => 'read', 'send' => 'none', 'manage' => true, 'alwaysVisible' => false, 'allowedAddresses' => []],
            $prefix . 'user:' . $alex->email => ['mail' => 'organize', 'send' => 'on_behalf', 'manage' => false, 'alwaysVisible' => false, 'allowedAddresses' => []],
        ], $exported);
    }

    public function testARestoreBringsBackRowsForMailboxesAndMembersThisInstallHas(): void
    {
        $owner   = $this->user('owner');
        $mailbox = $this->mailbox($owner);
        $alex    = $this->user('alex');

        $prefix = strtoupper((string) $owner->email) . '|' . $mailbox->email . '|';

        self::getContainer()->get(ConfigBackupImporter::class)->apply([
            'database' => [
                ConfigBackupDatabase::GROUPS         => [
                    'Support' => ['ssoValue' => null, 'members' => []],
                ],
                ConfigBackupDatabase::MAILBOX_ACCESS => [
                    $prefix . 'user:' . $alex->email     => ['mail' => 'organize', 'send' => 'as', 'manage' => false, 'alwaysVisible' => true, 'allowedAddresses' => []],
                    $prefix . 'group:Support'            => ['mail' => 'read', 'send' => 'none', 'manage' => false, 'alwaysVisible' => false, 'allowedAddresses' => []],
                    $prefix . 'user:nobody@example.test' => ['mail' => 'read', 'send' => 'none'],
                    $prefix . 'user:' . $owner->email    => ['mail' => 'read', 'send' => 'none'],
                    'gone@example.test|' . $mailbox->email . '|user:' . $alex->email => ['mail' => 'read', 'send' => 'none'],
                    $prefix . 'group:Nobody'             => ['mail' => 'read', 'send' => 'none'],
                    $prefix . 'user:x@example.test'      => ['mail' => 'everything', 'send' => 'none'],
                    'not a key'                          => ['mail' => 'read', 'send' => 'none'],
                ],
            ],
        ]);
        $this->em->clear();

        $restored = [];

        foreach (self::getContainer()->get(AccountAccessRepository::class)->findAllWithOwners() as $row) {
            $restored[null !== $row->grp ? $row->grp->name : (string) $row->usr?->email] = [$row->mailRight, $row->sendRight, $row->alwaysVisible];
        }

        ksort($restored);

        self::assertEquals([
            'Support'                => [MailRight::Read, SendRight::None, false],
            (string) $alex->email    => [MailRight::Organize, SendRight::As, true],
        ], $restored, 'unknown mailboxes, people, groups and rights, the owner and unreadable keys are skipped');
    }

    /**
     * A member's own name, colour, order, hidden and inbox for a shared
     * mailbox (#1000) go out with it and come back, the inbox by its place
     * among the member's inboxes.
     */
    public function testAMembersOwnSettingsTravelWithTheBackup(): void
    {
        $owner   = $this->user('owner');
        $mailbox = $this->mailbox($owner);
        $alex    = $this->user('alex');
        $inboxes = self::getContainer()->get(UnifiedInboxes::class)->all($alex);

        $this->em->persist(AccountAccess::forUser($mailbox, $alex));

        $mine              = new SharedMailboxPreference($mailbox, $alex);
        $mine->nickname    = 'Our desk';
        $mine->colorIndex  = 2;
        $mine->sortOrder   = 3;
        $mine->inbox       = $inboxes[1];
        $mine->showLabels  = false;
        $mine->senderName  = 'Alex from Support';
        $mine->signature   = '<p>Alex, Support desk</p>';
        $this->em->persist($mine);
        $this->em->flush();

        $database = self::getContainer()->get(ConfigBackupDatabase::class);
        $key      = $owner->email . '|' . $mailbox->email . '|user:' . $alex->email;
        $exported = $database->export()[ConfigBackupDatabase::SHARED_MAILBOX_PREFERENCES];

        self::assertSame([$key => ['hidden' => false, 'nickname' => 'Our desk', 'colorIndex' => 2, 'customColor' => null, 'sortOrder' => 3, 'inbox' => 1, 'showLabels' => false, 'senderName' => 'Alex from Support', 'signature' => '<p>Alex, Support desk</p>']], $exported);

        $this->em->remove($mine);
        $this->em->flush();

        self::getContainer()->get(ConfigBackupImporter::class)->apply([
            'database' => [
                ConfigBackupDatabase::MAILBOX_ACCESS => [
                    $key => ['mail' => 'read', 'send' => 'none'],
                ],
                ConfigBackupDatabase::SHARED_MAILBOX_PREFERENCES => [
                    $key => ['hidden' => true, 'nickname' => 'Our desk', 'colorIndex' => 99, 'customColor' => '#ABCDEF', 'sortOrder' => 3, 'inbox' => 1, 'showLabels' => false, 'senderName' => ' Alex from Support ', 'signature' => '<p>Alex, Support desk</p>'],
                    $owner->email . '|' . $mailbox->email . '|user:' . $owner->email => ['nickname' => 'Mine'],
                    $owner->email . '|' . $mailbox->email . '|group:Support' => ['nickname' => 'Group'],
                ],
            ],
        ]);
        $this->em->clear();

        $rows = self::getContainer()->get(SharedMailboxPreferenceRepository::class)->findAllWithOwners();

        self::assertCount(1, $rows, 'the owner and a group keep no settings of their own');
        self::assertSame('Our desk', $rows[0]->nickname);
        self::assertTrue($rows[0]->hidden);
        self::assertNull($rows[0]->colorIndex, 'a colour outside the palette is dropped');
        self::assertSame('#abcdef', $rows[0]->customColor);
        self::assertSame($inboxes[1]->id, $rows[0]->inbox?->id);
        self::assertFalse($rows[0]->showLabels);
        self::assertSame('Alex from Support', $rows[0]->senderName);
        self::assertSame('<p>Alex, Support desk</p>', $rows[0]->signature);
    }

    /**
     * An organisation mailbox (#1092): its holder goes out with the users,
     * marked, so it comes back unable to sign in; and its rows come back,
     * found by the holder's address like any owner's.
     */
    public function testAnOrganisationMailboxTravelsWithItsHolder(): void
    {
        $holder  = self::getContainer()->get(MailboxHolders::class)->holder('Support');
        $this->em->flush();
        $mailbox = $this->mailbox($holder);
        $alex    = $this->user('alex');

        $users = self::getContainer()->get(ConfigBackupUsers::class)->export();
        self::assertArrayHasKey((string) $holder->email, $users, 'the holder, and with it its mailboxes, was left out');
        self::assertTrue($users[(string) $holder->email]['mailboxHolder']);
        self::assertFalse($users[(string) $alex->email]['mailboxHolder']);

        self::getContainer()->get(ConfigBackupImporter::class)->apply([
            'database' => [
                ConfigBackupDatabase::MAILBOX_ACCESS => [
                    $holder->email . '|' . $mailbox->email . '|user:' . $alex->email => ['mail' => 'organize', 'send' => 'as', 'manage' => true],
                ],
            ],
        ]);
        $this->em->clear();

        $row = self::getContainer()->get(AccountAccessRepository::class)->findOneBy(['account' => $mailbox->id]);
        self::assertInstanceOf(AccountAccess::class, $row);
        self::assertSame($alex->id, $row->usr?->id);
        self::assertTrue($row->manage);
    }

    private function mailbox(User $owner): Account
    {
        $account            = new Account();
        $account->usr       = $owner;
        $account->email     = 'support-' . uniqid('', true) . '@example.test';
        $account->username  = 'support';
        $account->imapHost  = 'imap.example.test';
        $account->authType  = 'password';
        $account->managed   = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function user(string $tag): User
    {
        $user = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Backup';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
