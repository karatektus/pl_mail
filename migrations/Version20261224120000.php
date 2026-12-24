<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "Show images" and "Show as sent" pressed on one message, kept for that
 * message and the person who pressed it (#1188). A table of its own rather
 * than columns on message, because a shared mailbox's message has several
 * readers.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add message_display_choice, one person\'s choices for one message';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE message_display_choice (images_shown BOOLEAN DEFAULT NULL, shown_as_sent BOOLEAN DEFAULT NULL, message_id INT NOT NULL, usr_id INT NOT NULL, PRIMARY KEY (message_id, usr_id))');
        $this->addSql('CREATE INDEX idx_message_display_choice_message ON message_display_choice (message_id)');
        $this->addSql('CREATE INDEX idx_message_display_choice_user ON message_display_choice (usr_id)');
        $this->addSql('ALTER TABLE message_display_choice ADD CONSTRAINT FK_MDC_MESSAGE FOREIGN KEY (message_id) REFERENCES message (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE message_display_choice ADD CONSTRAINT FK_MDC_USER FOREIGN KEY (usr_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE message_display_choice');
    }
}
