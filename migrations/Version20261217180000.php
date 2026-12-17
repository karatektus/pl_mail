<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "Show images" and "Show as sent" pressed on one message, kept on that
 * message rather than for the visit only. Two flags with a constant default,
 * which Postgres adds without rewriting the table.
 */
final class Version20261217180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add message.images_shown and message.shown_as_sent';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD images_shown BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE message ADD shown_as_sent BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message DROP images_shown');
        $this->addSql('ALTER TABLE message DROP shown_as_sent');
    }
}
