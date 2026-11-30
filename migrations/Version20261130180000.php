<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What Gmail answered for a message it would not hand over (#843).
 *
 * Nullable and not backfilled: the rows that exist were written without it, and
 * a message deleted in Gmail cannot be told from one refused along with a
 * token. They are kept for the same reason, since forgetting them would relist
 * every Gmail mailbox on the next boot to ask mostly for deleted mail;
 * `app:gmail:skipped --forget` does it for the account that needs it.
 */
final class Version20261130180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep what Gmail answered for a message it would not hand over';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE gmail_skipped_message ADD status SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE gmail_skipped_message DROP status');
    }
}
