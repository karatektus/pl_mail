<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Managed mailboxes (#988): whether an administrator set an account up, and
 * whether its owner has hidden it. Both false for every account there is, so
 * nothing changes until somebody uses them.
 */
final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the managed and hidden flags to account';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account ADD managed BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE account ADD hidden BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account DROP managed');
        $this->addSql('ALTER TABLE account DROP hidden');
    }
}
