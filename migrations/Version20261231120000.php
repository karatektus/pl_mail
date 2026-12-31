<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A font of the user's own as the interface typeface (#1378): the name it is
 * stored under, the uploaded file's name to show, whether it carries its own
 * weights, and whether it is the face worn. Nobody has one yet, so the columns
 * are added with their defaults and nothing is backfilled.
 */
final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let a user upload their own interface font: its stored name, its file name, whether it is variable, and whether it is worn.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD appearance_font_custom VARCHAR(24) DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD appearance_font_custom_name VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD appearance_font_custom_variable BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE "user" ADD appearance_font_custom_active BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP appearance_font_custom_active');
        $this->addSql('ALTER TABLE "user" DROP appearance_font_custom_variable');
        $this->addSql('ALTER TABLE "user" DROP appearance_font_custom_name');
        $this->addSql('ALTER TABLE "user" DROP appearance_font_custom');
    }
}
