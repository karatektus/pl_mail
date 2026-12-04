<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * That the migrated database carries `jit = off` for every session opened on
 * it (#922), which is what keeps a stock Postgres from compiling the list
 * counters on every click. The test database was migrated by the role that
 * owns it, as plMail's own database is, so the migration's owner branch ran.
 *
 * The non-owner branch, a notice instead of a failure, was checked by hand
 * against a role without ownership; a test cannot switch roles here without
 * creating one on the shared server.
 */
final class JitOffMigrationTest extends KernelTestCase
{
    public function testTheDatabaseTurnsJitOffForItsSessions(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get(Connection::class);

        self::assertSame('off', $connection->fetchOne('SHOW jit'));
        self::assertContains('jit=off', $this->databaseSettings($connection));
    }

    /** @return list<string> */
    private function databaseSettings(Connection $connection): array
    {
        $raw = $connection->fetchOne(
            'SELECT array_to_json(s.setconfig) FROM pg_db_role_setting s JOIN pg_database d ON d.oid = s.setdatabase
              WHERE d.datname = current_database() AND s.setrole = 0',
        );

        return false === $raw ? [] : json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);
    }
}
