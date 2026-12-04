<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * JIT off for plMail's database (#922).
 *
 * The list counters are planned at a cost far above `jit_above_cost` on a
 * big mailbox while they return a handful of rows, so a stock Postgres
 * compiled them on every click: 313 ms of a 558 ms count was JIT on one
 * install. plMail's queries are short OLTP reads that JIT never pays back.
 *
 * On the database rather than in the compose files, so a database plMail did
 * not start itself is covered as well, and rather than a SET per connection,
 * which would cost a round trip on every request. It applies to sessions
 * opened after it; the update restarts every process anyway.
 *
 * Only the database's owner (or a superuser) may change it. A role that is
 * not gets a notice instead of a failed migration: the setting is a speed-up,
 * and an install whose operator manages the server keeps theirs.
 */
final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Turn JIT off for the database plMail runs in';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::alter('SET jit = off'));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(self::alter('RESET jit'));
    }

    private static function alter(string $setting): string
    {
        return <<<SQL
            DO \$\$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_database WHERE datname = current_database() AND pg_has_role(current_user, datdba, 'USAGE')) THEN
                    EXECUTE format('ALTER DATABASE %I {$setting}', current_database());
                ELSE
                    RAISE NOTICE 'plMail: not the owner of database %, leaving jit as it is', current_database();
                END IF;
            END
            \$\$
            SQL;
    }
}
