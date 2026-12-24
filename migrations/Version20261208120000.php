<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The switches in the headings of the Administration tree (#595): team
 * features, and whether the developer tools are listed.
 *
 * A new install starts with both off, which is what having no row means. An
 * install that already has users had every developer page in its navigation
 * until today, so it gets a row with developer tools on: an upgrade that took
 * Performance and Logs out of the menu would read as a bug, and somebody who
 * never wanted them can switch them off in one click. Team features start off
 * everywhere, because off is plMail as it has always been.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the instance_features singleton, keeping developer tools listed on existing installs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE instance_features (
                id SERIAL NOT NULL,
                singleton INT DEFAULT 1 NOT NULL,
                team_features BOOLEAN DEFAULT false NOT NULL,
                developer_tools BOOLEAN DEFAULT false NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
            SQL);

        $this->addSql('CREATE UNIQUE INDEX uniq_instance_features_singleton ON instance_features (singleton)');

        $this->addSql(<<<'SQL'
            INSERT INTO instance_features (singleton, team_features, developer_tools, created_at, updated_at)
            SELECT 1, false, true, NOW(), NOW()
            WHERE EXISTS (SELECT 1 FROM "user")
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE instance_features');
    }
}
