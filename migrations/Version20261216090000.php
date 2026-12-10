<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Publishing a shared mailbox's key (#1035): the addresses an administrator
 * put in the Web Key Directory for it, and key server rows that belong to a
 * mailbox key instead of a person's address key — one or the other, never
 * both.
 */
final class Version20261216090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Publishing shared mailbox keys: WKD addresses and key server rows';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE account ADD wkd_published JSON DEFAULT '[]' NOT NULL");
        $this->addSql('ALTER TABLE key_publication ALTER address_key_id DROP NOT NULL');
        $this->addSql('ALTER TABLE key_publication ADD mailbox_key_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_key_publication_mailbox_key ON key_publication (mailbox_key_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_key_publication_mailbox ON key_publication (mailbox_key_id, host, email)');
        $this->addSql('ALTER TABLE key_publication ADD CONSTRAINT FK_KEY_PUBLICATION_MAILBOX_KEY FOREIGN KEY (mailbox_key_id) REFERENCES mailbox_key (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE key_publication ADD CONSTRAINT chk_key_publication_one_key CHECK ((address_key_id IS NULL) <> (mailbox_key_id IS NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM key_publication WHERE mailbox_key_id IS NOT NULL');
        $this->addSql('ALTER TABLE key_publication DROP CONSTRAINT chk_key_publication_one_key');
        $this->addSql('ALTER TABLE key_publication DROP CONSTRAINT FK_KEY_PUBLICATION_MAILBOX_KEY');
        $this->addSql('DROP INDEX uniq_key_publication_mailbox');
        $this->addSql('DROP INDEX idx_key_publication_mailbox_key');
        $this->addSql('ALTER TABLE key_publication DROP mailbox_key_id');
        $this->addSql('ALTER TABLE key_publication ALTER address_key_id SET NOT NULL');
        $this->addSql('ALTER TABLE account DROP wkd_published');
    }
}
