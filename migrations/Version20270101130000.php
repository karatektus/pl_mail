<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Whether a shared mailbox's labels join the member's merged label list
 * (#1347). On for every existing row: a mailbox in the inbox brings its labels.
 */
final class Version20270101130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let a member keep a shared mailbox\'s labels out of their merged label list.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shared_mailbox_preference ADD show_labels BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shared_mailbox_preference DROP show_labels');
    }
}
