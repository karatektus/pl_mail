<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupImporter;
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
