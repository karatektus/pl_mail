<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A picture per account (#707), worn by its address and aliases in place of
 * the owner's profile picture. Empty for every account there is, which keeps
 * showing the profile picture as before.
 */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let an account have a picture of its own';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account ADD picture VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account DROP picture');
    }
}
