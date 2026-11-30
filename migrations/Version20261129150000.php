<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * account.nickname: what the user calls the account, shown instead of its
 * address wherever plMail names it (#673, Account::$nickname).
 *
 * Nullable, so adding it rewrites nothing: every account keeps showing its
 * address until somebody names it.
 */
final class Version20261129150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add account.nickname, the name the interface shows for an account';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account ADD nickname VARCHAR(40) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account DROP nickname');
    }
}
