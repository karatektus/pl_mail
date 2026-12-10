<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Assigning a conversation in a shared mailbox (#1051): one member per
 * conversation, cleared when that person is deleted.
 */
final class Version20261218090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Shared mailboxes: a conversation\'s assignee';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_thread ADD assignee_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE message_thread ADD CONSTRAINT FK_MESSAGE_THREAD_ASSIGNEE FOREIGN KEY (assignee_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_message_thread_assignee ON message_thread (assignee_id) WHERE assignee_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_message_thread_assignee');
        $this->addSql('ALTER TABLE message_thread DROP CONSTRAINT FK_MESSAGE_THREAD_ASSIGNEE');
        $this->addSql('ALTER TABLE message_thread DROP assignee_id');
    }
}
