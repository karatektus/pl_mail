<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * message.labels_touched_at: the instant a local label change (archive, trash,
 * a label put on or taken off) was queued for Gmail and not yet confirmed
 * (#810, Message::$labelsTouchedAt). flags_touched_at's counterpart for labels.
 *
 * Nullable, so adding it rewrites nothing: no row has a change in flight. The
 * partial index is flags_touched_at's, for the same reason — almost every row
 * is null.
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add message.labels_touched_at, a Gmail label change not yet confirmed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD labels_touched_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_message_labels_touched_at ON message (labels_touched_at) WHERE labels_touched_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_message_labels_touched_at');
        $this->addSql('ALTER TABLE message DROP labels_touched_at');
    }
}
