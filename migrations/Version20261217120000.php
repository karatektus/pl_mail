<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The image allowlist becomes the per-sender exceptions (#1181): the same
 * table, renamed, with a purpose beside each entry, so "always show … as sent"
 * is a second list in it rather than a second table matched the same way.
 *
 * Every existing row is an image entry. The unique constraint now includes the
 * purpose, so one sender can be on both lists, and stays idempotent within
 * each.
 */
final class Version20261217120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename trusted_image_sender to sender_exception, with a purpose per entry';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trusted_image_sender RENAME TO sender_exception');
        $this->addSql('ALTER INDEX idx_d291d89bc69d3fb RENAME TO IDX_25C06A9BC69D3FB');
        $this->addSql('ALTER TABLE sender_exception RENAME CONSTRAINT fk_d291d89bc69d3fb TO FK_25C06A9BC69D3FB');
        $this->addSql("ALTER TABLE sender_exception ADD purpose VARCHAR(16) DEFAULT 'images' NOT NULL");
        $this->addSql('ALTER TABLE sender_exception ALTER purpose DROP DEFAULT');
        $this->addSql('DROP INDEX uniq_trusted_image_sender');
        $this->addSql('CREATE UNIQUE INDEX uniq_sender_exception ON sender_exception (usr_id, purpose, address)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM sender_exception WHERE purpose <> 'images'");
        $this->addSql('DROP INDEX uniq_sender_exception');
        $this->addSql('ALTER TABLE sender_exception DROP purpose');
        $this->addSql('CREATE UNIQUE INDEX uniq_trusted_image_sender ON sender_exception (usr_id, address)');
        $this->addSql('ALTER TABLE sender_exception RENAME CONSTRAINT fk_25c06a9bc69d3fb TO FK_D291D89BC69D3FB');
        $this->addSql('ALTER INDEX idx_25c06a9bc69d3fb RENAME TO IDX_D291D89BC69D3FB');
        $this->addSql('ALTER TABLE sender_exception RENAME TO trusted_image_sender');
    }
}
