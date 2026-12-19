<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reactions (#1151): a message that is one carries its emoji, so the
 * conversation can draw it on the message it reacts to. Nullable and empty for
 * every row there is; the backfill fills it for reactions already stored.
 */
final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let a message carry the emoji it reacts with';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD reaction VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message DROP reaction');
    }
}
