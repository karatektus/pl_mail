<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Who answered, and who started a draft (#1050): the member who first saved a
 * draft, apart from sent_by_id, which every save overwrites; and whether a
 * send went out on behalf of the mailbox. Drafts written before this read as
 * started by whoever last saved them, which is all that was recorded.
 */
final class Version20261217090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Shared mailboxes: who started a draft, and whether it went on behalf';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD started_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE message ADD sent_on_behalf BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('UPDATE message SET started_by_id = sent_by_id WHERE sent_by_id IS NOT NULL');
        $this->addSql('ALTER TABLE message ADD CONSTRAINT FK_MESSAGE_STARTED_BY FOREIGN KEY (started_by_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_message_started_by ON message (started_by_id) WHERE started_by_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_message_started_by');
        $this->addSql('ALTER TABLE message DROP CONSTRAINT FK_MESSAGE_STARTED_BY');
        $this->addSql('ALTER TABLE message DROP sent_on_behalf');
        $this->addSql('ALTER TABLE message DROP started_by_id');
    }
}
