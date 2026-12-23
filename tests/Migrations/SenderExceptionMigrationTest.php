<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The image allowlist renamed to sender_exception (#1181): what was in it
 * before stays an image entry, and the way back drops only what the old table
 * could not hold.
 */
final class SenderExceptionMigrationTest extends KernelTestCase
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

    public function testAnEntryFromBeforeComesThroughAsAnImageEntry(): void
    {
        $user = $this->seedUser();

        $this->migrate('down');
        $this->connection->executeStatement(
            "INSERT INTO trusted_image_sender (usr_id, address, created_at, updated_at) VALUES (?, 'news@shop.example', NOW(), NOW())",
            [$user],
        );

        $this->migrate('up');

        self::assertSame(
            [['address' => 'news@shop.example', 'purpose' => 'images']],
            $this->connection->fetchAllAssociative('SELECT address, purpose FROM sender_exception WHERE usr_id = ?', [$user]),
        );
    }

    public function testTheWayBackKeepsTheImageEntriesOnly(): void
    {
        $user = $this->seedUser();

        foreach (['images', 'as_sent'] as $purpose) {
            $this->connection->executeStatement(
                "INSERT INTO sender_exception (usr_id, purpose, address, created_at, updated_at) VALUES (?, ?, 'news@shop.example', NOW(), NOW())",
                [$user, $purpose],
            );
        }

        $this->migrate('down');

        self::assertSame(
            ['news@shop.example'],
            $this->connection->fetchFirstColumn('SELECT address FROM trusted_image_sender WHERE usr_id = ?', [$user]),
        );
    }

    private function seedUser(): int
    {
        $user            = new User();
        $user->email     = 'exceptions-' . uniqid('', true) . '@plmail.test';
        $user->nameFirst = 'Sender';
        $user->nameLast  = 'Exceptions';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return (int) $user->id;
    }

    private function migrate(string $direction): void
    {
        // Migrations are not autoloaded; the runner loads them by path, and
        // so does this — see ContactKeyMigrationTest.
        $file = self::getContainer()->getParameter('kernel.project_dir') . '/migrations/Version20261217120000.php';
        require_once $file;

        $class = 'DoctrineMigrations\\' . pathinfo($file, PATHINFO_FILENAME);
        /** @var AbstractMigration $migration */
        $migration = new $class($this->connection, new NullLogger());
        $migration->{$direction}(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
