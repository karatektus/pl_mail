<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A mailbox's copy of a person's rule remembers the rule it was copied from
 * (#1347), so the copies stay one filter. Set null when the person's rule is
 * deleted: the copy belongs to the mailbox.
 *
 * Copies made before this, when a mailbox was shared, are not linked after the
 * fact. Matching them by name and content would guess, and a wrong guess would
 * let the author's next edit reach a mailbox it was never meant for.
 */
final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Link a mailbox\'s copy of a rule to the person\'s rule it was copied from.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mail_rule ADD template_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE mail_rule ADD CONSTRAINT FK_MAIL_RULE_TEMPLATE FOREIGN KEY (template_id) REFERENCES mail_rule (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_EBA33FA55DA0FB8 ON mail_rule (template_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mail_rule DROP CONSTRAINT FK_MAIL_RULE_TEMPLATE');
        $this->addSql('DROP INDEX IDX_EBA33FA55DA0FB8');
        $this->addSql('ALTER TABLE mail_rule DROP template_id');
    }
}
