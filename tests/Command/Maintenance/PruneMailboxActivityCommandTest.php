<?php

declare(strict_types=1);

namespace App\Tests\Command\Maintenance;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Retention for shared mailboxes' activity logs (#1010): a line past the
 * period goes, a recent one stays.
 *
 * The cutoff is decades back so the prune, which is install-wide, touches only
 * this test's rows in a shared database; the transaction is rolled back.
 */
final class PruneMailboxActivityCommandTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOldLinesGoAndRecentOnesStay(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $owner           = new User();
        $owner->email    = 'prune-' . uniqid('', true) . '@example.test';
        $owner->nameFirst = 'Prune';
        $owner->nameLast  = 'Test';
        $owner->roles    = ['ROLE_USER'];
        $owner->password = 'x';
        $em->persist($owner);

        $mailbox           = new Account();
        $mailbox->usr      = $owner;
        $mailbox->email    = 'support@example.test';
        $mailbox->username = 'support';
        $mailbox->imapHost = 'imap.example.test';
        $mailbox->authType = 'password';
        $em->persist($mailbox);
        $em->flush();

        $account = $mailbox->id;

        foreach (['old' => "now() - interval '40 years'", 'recent' => 'now()'] as $subject => $at) {
            $this->connection->executeStatement(
                "INSERT INTO mailbox_activity (account_id, created_at, updated_at, action, actor_name, subject, count) VALUES (?, {$at}, {$at}, 'archived', 'Someone', ?, 1)",
                [$account, 'prune-test-' . $subject],
            );
        }

        $tester = new CommandTester(new Application(self::$kernel)->find('app:mailbox:prune-activity'));
        $tester->execute(['--days' => '10000']);

        $tester->assertCommandIsSuccessful();
        self::assertSame(
            ['prune-test-recent'],
            $this->connection->fetchFirstColumn("SELECT subject FROM mailbox_activity WHERE subject LIKE 'prune-test-%'"),
        );
    }
}
