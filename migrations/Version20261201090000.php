<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The sweep believes a mass disappearance and recovers from a wrong one (#845).
 *
 * mailbox.bulk_vanish_* go: they counted a refused purge of the bin or spam
 * towards being believed (#756), and no listing is refused for its size now.
 * What they hold is a count in progress, so there is nothing to carry over.
 *
 * unstored_uids and recovers_mail are ImapMailRecovery's. Empty to begin with:
 * the first two sweeps of a folder fill them.
 */
final class Version20261201090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace mailbox.bulk_vanish_* with the UIDs a folder has to recover';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mailbox DROP bulk_vanish_hash');
        $this->addSql('ALTER TABLE mailbox DROP bulk_vanish_since');
        $this->addSql('ALTER TABLE mailbox DROP bulk_vanish_sweeps');
        $this->addSql("ALTER TABLE mailbox ADD unstored_uids JSON DEFAULT '{}' NOT NULL");
        $this->addSql('ALTER TABLE mailbox ADD recovers_mail BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mailbox DROP recovers_mail');
        $this->addSql('ALTER TABLE mailbox DROP unstored_uids');
        $this->addSql('ALTER TABLE mailbox ADD bulk_vanish_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE mailbox ADD bulk_vanish_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE mailbox ADD bulk_vanish_sweeps INT DEFAULT 0 NOT NULL');
    }
}
