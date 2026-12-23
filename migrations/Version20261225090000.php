<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gives a draft a Reply-To of its own (#1237).
 *
 * A JSON list beside to_addresses, cc_addresses and bcc_addresses, in their
 * {name, address} shape, because the composer fills and saves it the same way.
 * Nullable with no default: adding such a column changes no row, so it is
 * instant on a large message table, and every existing message simply has no
 * Reply-To written here — mail that came in keeps its own in `headers`.
 */
final class Version20261225090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add a Reply-To list to messages written in plMail';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD reply_to_addresses JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message DROP reply_to_addresses');
    }
}
