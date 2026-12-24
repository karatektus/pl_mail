<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sending from shared mailboxes (#1004): who wrote and sent a message, apart
 * from its From address, and each member's own sender name and signature for
 * a mailbox shared with them.
 */
final class Version20261210090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record who sent a message; per-member sender name and signature on shared mailboxes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD sent_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE message ADD CONSTRAINT FK_MESSAGE_SENT_BY FOREIGN KEY (sent_by_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_message_sent_by ON message (sent_by_id) WHERE sent_by_id IS NOT NULL');
        $this->addSql('ALTER TABLE shared_mailbox_preference ADD sender_name VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE shared_mailbox_preference ADD signature TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shared_mailbox_preference DROP signature');
        $this->addSql('ALTER TABLE shared_mailbox_preference DROP sender_name');
        $this->addSql('DROP INDEX idx_message_sent_by');
        $this->addSql('ALTER TABLE message DROP CONSTRAINT FK_MESSAGE_SENT_BY');
        $this->addSql('ALTER TABLE message DROP sent_by_id');
    }
}
