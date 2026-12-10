<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Organisation templates (#1059): a template is a person's own, or written by
 * an administrator for one group or for everyone — exactly one of the three.
 */
final class Version20261219090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Templates for a group or for everyone';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mail_template ALTER usr_id DROP NOT NULL');
        $this->addSql('ALTER TABLE mail_template ADD grp_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE mail_template ADD everyone BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE mail_template ADD CONSTRAINT FK_MAIL_TEMPLATE_GROUP FOREIGN KEY (grp_id) REFERENCES user_group (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_mail_template_group ON mail_template (grp_id) WHERE (grp_id IS NOT NULL)');
        $this->addSql('ALTER TABLE mail_template ADD CONSTRAINT chk_mail_template_one_owner CHECK ((usr_id IS NOT NULL)::int + (grp_id IS NOT NULL)::int + everyone::int = 1)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM mail_template WHERE usr_id IS NULL');
        $this->addSql('ALTER TABLE mail_template DROP CONSTRAINT chk_mail_template_one_owner');
        $this->addSql('DROP INDEX idx_mail_template_group');
        $this->addSql('ALTER TABLE mail_template DROP CONSTRAINT FK_MAIL_TEMPLATE_GROUP');
        $this->addSql('ALTER TABLE mail_template DROP everyone');
        $this->addSql('ALTER TABLE mail_template DROP grp_id');
        $this->addSql('ALTER TABLE mail_template ALTER usr_id SET NOT NULL');
    }
}
