<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\ConfigBackupDatabase;
use App\Tests\Support\User\SystemMailFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The system mail sender (#97) survives a config backup: by the owner's and
 * the mailbox's address, not by ids, and no sender where the mailbox is gone.
 */
final class ConfigBackupSystemMailTest extends WebTestCase
{
    use SystemMailFixtures;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM system_mail_settings');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheSenderComesBackByAddress(): void
    {
        $owner   = $this->person('owner');
        $mailbox = $this->mailbox($owner, managed: true, alias: 'noreply@example.test');
        $this->useSender($mailbox, 'noreply@example.test');

        $database = static::getContainer()->get(ConfigBackupDatabase::class);
        $exported = $database->export()[ConfigBackupDatabase::SYSTEM_MAIL];

        self::assertSame(['owner' => $owner->email, 'mailbox' => $mailbox->email, 'address' => 'noreply@example.test'], $exported);

        $this->connection->executeStatement('UPDATE system_mail_settings SET account_id = NULL, address = NULL');
        $this->em->clear();

        $database->restoreSystemMail($exported);
        $this->em->flush();

        self::assertSame($mailbox->id, $this->settings()?->account?->id);
        self::assertSame('noreply@example.test', $this->settings()?->address);
    }

    public function testAMailboxThisInstallDoesNotHaveLeavesNoSender(): void
    {
        $database = static::getContainer()->get(ConfigBackupDatabase::class);

        $database->restoreSystemMail(['owner' => 'gone@example.test', 'mailbox' => 'gone@example.test', 'address' => 'noreply@example.test']);
        $this->em->flush();

        self::assertNull($this->settings()?->account);
        self::assertNull($this->settings()?->address);
        self::assertNull($database->export()[ConfigBackupDatabase::SYSTEM_MAIL]);
    }
}
