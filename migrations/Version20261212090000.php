<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A shared mailbox's labels are its own (#1014): label.account_id beside
 * label.usr_id, exactly one of them set, and account.owns_labels for the
 * mailboxes whose labels moved over.
 */
final class Version20261212090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Labels owned by a shared mailbox';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account ADD owns_labels BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE label ADD account_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE label ALTER usr_id DROP NOT NULL');
        $this->addSql('ALTER TABLE label ADD CONSTRAINT FK_LABEL_ACCOUNT FOREIGN KEY (account_id) REFERENCES account (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_label_account ON label (account_id)');
        $this->addSql('ALTER TABLE label ADD CONSTRAINT chk_label_one_owner CHECK ((usr_id IS NULL) <> (account_id IS NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM label WHERE account_id IS NOT NULL');
        $this->addSql('ALTER TABLE label DROP CONSTRAINT chk_label_one_owner');
        $this->addSql('ALTER TABLE label DROP CONSTRAINT FK_LABEL_ACCOUNT');
        $this->addSql('DROP INDEX idx_label_account');
        $this->addSql('ALTER TABLE label DROP account_id');
        $this->addSql('ALTER TABLE label ALTER usr_id SET NOT NULL');
        $this->addSql('ALTER TABLE account DROP owns_labels');
    }
}
