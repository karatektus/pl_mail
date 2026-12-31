<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Whether the assistant's tab answer is where a message is filed.
 *
 * Version20261206223000 gave the assistant's answer its own column, and the
 * thread resolution took it whenever no filter had filed the message — past
 * Gmail's own label, past a person the reader writes to, past a filter into a
 * built-in tab and past a reader who sorts by rules. The categorizer now
 * decides that, beside the category, and records it here.
 *
 * Defaults to false: an answer already on a row counts again once the
 * categorizer next runs on it (`app:backfill category`, or any re-sort).
 */
final class Version20261207120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'message.ai_tab_decides: whether the assistant\'s tab answer counts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD ai_tab_decides BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message DROP COLUMN IF EXISTS ai_tab_decides');
    }
}
