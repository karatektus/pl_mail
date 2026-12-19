<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Organisation mailboxes (#1092): the user row that holds one is marked, so it
 * never signs in and is never listed among people.
 */
final class Version20261222090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the users that hold organisation mailboxes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD mailbox_holder BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP mailbox_holder');
    }
}
