<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Other sender names (#764): an address can send under more names than its
 * own, each a From option of its own. A list on the alias row, empty for every
 * alias there is, so the column comes with its default and needs no backfill.
 */
final class Version20261224090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let an address send under more than one name';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE email_alias ADD other_names JSON DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE email_alias DROP other_names');
    }
}
