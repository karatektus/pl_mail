<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Whether a dark theme reads mail on a dark sheet too (#230).
 *
 * On for every account, like the phone apps: only a dark theme is affected,
 * and every adapted message offers to be shown as it was sent.
 */
final class Version20261204150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the dark reading pane switch to the user appearance, on by default';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE "user" ADD appearance_dark_reading BOOLEAN DEFAULT true NOT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP appearance_dark_reading');
    }
}
