<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Keep a user's imported colour palette alongside their appearance settings.
 *
 * Null means the account is using a built-in palette, so existing accounts
 * need no backfill. A rollback discards the imported colours and leaves the
 * built-in Light or Dark theme that was underneath them.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store imported theme colours with the user appearance settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD appearance_palette JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP appearance_palette');
    }
}
