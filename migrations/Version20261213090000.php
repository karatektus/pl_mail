<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A shared mailbox's own rules (#1016): mail_rule.usr_id may be null, and
 * then the rule is its account's. One of the two is always set.
 */
final class Version20261213090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mail rules can belong to a shared mailbox';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mail_rule ALTER usr_id DROP NOT NULL');
        $this->addSql('ALTER TABLE mail_rule ADD CONSTRAINT chk_mail_rule_owner CHECK (usr_id IS NOT NULL OR account_id IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM mail_rule WHERE usr_id IS NULL');
        $this->addSql('ALTER TABLE mail_rule DROP CONSTRAINT chk_mail_rule_owner');
        $this->addSql('ALTER TABLE mail_rule ALTER usr_id SET NOT NULL');
    }
}
