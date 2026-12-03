<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A contact's strings become TEXT (#892).
 *
 * A card with a street longer than varchar(255) failed its insert, and the
 * whole address book's sync with it. Capping the value instead would have
 * sent the shortened value back to the server on the contact's next edit, so
 * the limits go; Contact's class comment has the reasoning.
 *
 * varchar to TEXT is binary-compatible in Postgres: no table rewrite, and the
 * unique indexes on (address_book_id, uid) and (contact_id, phone) carry over.
 * down() has to cut values to fit again, so it loses what is longer.
 */
final class Version20261203100000 extends AbstractMigration
{
    /** @var array<string, array<string, int>> table => column => old varchar length */
    private const array COLUMNS = [
        'contacts_contact' => [
            'uid'                  => 255,
            'href'                 => 1024,
            'etag'                 => 255,
            'display_name'         => 255,
            'given_name'           => 255,
            'family_name'          => 255,
            'name_prefix'          => 255,
            'middle_name'          => 255,
            'name_suffix'          => 255,
            'phonetic_given_name'  => 255,
            'phonetic_middle_name' => 255,
            'phonetic_family_name' => 255,
            'nickname'             => 255,
            'company'              => 255,
            'phonetic_company'     => 255,
            'department'           => 255,
            'job_title'            => 255,
            'office_location'      => 255,
        ],
        'contacts_contact_phone' => [
            'phone' => 64,
        ],
        'contacts_contact_address' => [
            'street'   => 255,
            'city'     => 255,
            'region'   => 255,
            'postcode' => 255,
            'country'  => 255,
        ],
    ];

    public function getDescription(): string
    {
        return 'Contacts: names, scalars, uid/href/etag, phones and addresses become TEXT';
    }

    public function up(Schema $schema): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->addSql(sprintf('ALTER TABLE %s %s', $table, implode(', ', array_map(
                static fn (string $column): string => sprintf('ALTER %s TYPE TEXT', $column),
                array_keys($columns),
            ))));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->addSql(sprintf('ALTER TABLE %s %s', $table, implode(', ', array_map(
                static fn (string $column, int $length): string => sprintf('ALTER %1$s TYPE VARCHAR(%2$d) USING LEFT(%1$s, %2$d)', $column, $length),
                array_keys($columns),
                $columns,
            ))));
        }
    }
}
