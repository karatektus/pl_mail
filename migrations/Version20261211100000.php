<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * mailbox_activity takes its timestamps from TimestampableTrait like every
 * other table, so it gains updated_at; existing lines copy created_at.
 */
final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'updated_at on mailbox_activity';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mailbox_activity ADD updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('UPDATE mailbox_activity SET updated_at = created_at');
        $this->addSql('ALTER TABLE mailbox_activity ALTER updated_at SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mailbox_activity DROP updated_at');
    }
}
