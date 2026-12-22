<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;

/**
 * Makes an installation empty, for the tests that restore into one.
 *
 * Only inside a transaction that is rolled back: it truncates every table the
 * schema manager lists except the record of which migrations have run.
 */
trait EmptiesDatabase
{
    private function truncateEveryTable(Connection $connection): void
    {
        $tables = array_filter(
            $connection->createSchemaManager()->introspectTableNames(),
            static fn (OptionallyQualifiedName $table): bool => 'doctrine_migration_versions' !== $table->getUnqualifiedName()->getValue(),
        );

        $connection->executeStatement(sprintf(
            'TRUNCATE TABLE %s CASCADE',
            // toSQL() quotes, which "user" needs: it is a reserved word.
            implode(', ', array_map(
                static fn (OptionallyQualifiedName $table): string => $table->toSQL($connection->getDatabasePlatform()),
                $tables,
            )),
        ));
    }
}
