<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * account.gmail_collected_by_id: the Gmail account that collects this
 * account's mail, said by the user instead of guessed from addresses (#842).
 *
 * Null is "no Gmail account does", and the new default. An install where Gmail
 * already files mail for another account keeps doing so: the account is linked
 * to the Gmail account carrying most of its mail, unless that one's Gmailify
 * switch was off.
 *
 * One pair is left unlinked on purpose: both accounts at the same address, and
 * not one carried message that the other account's own server has. That is
 * #842 itself, an Apple ID that happens to be the Gmail address, whose account
 * was handed the whole Gmail mailbox. A Gmail mailbox connected twice
 * has the same address too, but its own copies tell it apart, by the rule of
 * GmailifyLinks::isOwnCopy(): an IMAP folder, a JMAP or Graph id, or no Gmail
 * conversation, which is what POP3 fetched.
 *
 * Two Gmail accounts leave no carried mail: a message both have is kept by the
 * one it was addressed to, and the other writes it down as held elsewhere. Those
 * records say whom it was for, and stand in for it. Of two accounts that each
 * collect for the other, only the one with more of its mail collected is
 * linked; GmailCollection allows one direction.
 *
 * Addresses are compared as GmailAddressFilter::normalise() does: case, dots,
 * a +tag and googlemail.com do not count. The carrier's primary alias is one of
 * its addresses there, so it is one here.
 *
 * Reads the mail, moves none of it.
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add account.gmail_collected_by_id, and keep the Gmailify pairs that exist';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account ADD gmail_collected_by_id INT DEFAULT NULL');
        $this->addSql(
            'ALTER TABLE account ADD CONSTRAINT fk_account_gmail_collected_by '
            . 'FOREIGN KEY (gmail_collected_by_id) REFERENCES account (id) ON DELETE SET NULL',
        );
        $this->addSql('CREATE INDEX idx_account_gmail_collected_by ON account (gmail_collected_by_id)');

        $address = static fn (string $column): string => sprintf(
            "REPLACE(REGEXP_REPLACE(SPLIT_PART(LOWER(TRIM(%1\$s)), '@', 1), '[+].*$', ''), '.', '') || '@' || "
            . "REPLACE(SPLIT_PART(LOWER(TRIM(%1\$s)), '@', 2), 'googlemail.com', 'gmail.com')",
            $column,
        );

        $this->addSql(sprintf(
            <<<'SQL'
                WITH pair AS (
                    SELECT m.account_id,
                           m.gmail_carrier_account_id AS carrier_id,
                           COUNT(*) AS carried,
                           BOOL_OR(
                               m.jmap_id IS NOT NULL OR m.graph_id IS NOT NULL OR m.provider_thread_key IS NULL
                               OR EXISTS (SELECT 1 FROM message_location l WHERE l.message_id = m.id)
                           ) AS has_own_copy
                      FROM message m
                     WHERE m.gmail_carrier_account_id IS NOT NULL
                       AND m.gmail_carrier_account_id <> m.account_id
                     GROUP BY m.account_id, m.gmail_carrier_account_id
                     UNION ALL
                    SELECT owner.id, skipped.account_id, COUNT(*), true
                      FROM gmail_skipped_message skipped
                      JOIN account carrier ON carrier.id = skipped.account_id
                      JOIN account owner ON owner.usr_id = carrier.usr_id AND owner.id <> carrier.id
                       AND owner.auth_type = 'oauth2' AND owner.oauth_provider = 'google'
                     WHERE skipped.reason = 'held_elsewhere'
                       AND EXISTS (
                           SELECT 1
                             FROM REGEXP_SPLIT_TO_TABLE(
                                      LOWER(CONCAT_WS(' ', skipped.headers ->> 'delivered-to', skipped.headers ->> 'to', skipped.headers ->> 'cc')),
                                      '[[:space:]<>,;"]+'
                                  ) AS named
                            WHERE named = LOWER(owner.email)
                               OR named IN (SELECT LOWER(alias.address) FROM email_alias alias WHERE alias.account_id = owner.id)
                       )
                     GROUP BY owner.id, skipped.account_id
                ), chosen AS (
                    SELECT DISTINCT ON (pair.account_id) pair.account_id, pair.carrier_id, pair.carried
                      FROM pair
                      JOIN account owner ON owner.id = pair.account_id
                      JOIN account carrier ON carrier.id = pair.carrier_id AND carrier.usr_id = owner.usr_id
                     WHERE COALESCE(carrier.settings::jsonb ->> 'gmailSyncGmailifyEnabled', 'true') <> 'false'
                       AND (
                           pair.has_own_copy
                           OR owner.email IS NULL
                           OR (
                               %1$s <> COALESCE(%2$s, '')
                               AND NOT EXISTS (
                                   SELECT 1 FROM email_alias alias
                                    WHERE alias.account_id = carrier.id
                                      AND alias.status = 'primary'
                                      AND %3$s = %1$s
                               )
                           )
                       )
                     ORDER BY pair.account_id, pair.carried DESC, pair.carrier_id
                )
                UPDATE account SET gmail_collected_by_id = chosen.carrier_id
                  FROM chosen
                 WHERE account.id = chosen.account_id
                   AND NOT EXISTS (
                       SELECT 1 FROM chosen reverse
                        WHERE reverse.account_id = chosen.carrier_id
                          AND reverse.carrier_id = chosen.account_id
                          AND (reverse.carried, reverse.account_id) > (chosen.carried, chosen.account_id)
                   )
                SQL,
            $address('owner.email'),
            $address('carrier.email'),
            $address('alias.address'),
        ));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account DROP CONSTRAINT fk_account_gmail_collected_by');
        $this->addSql('DROP INDEX idx_account_gmail_collected_by');
        $this->addSql('ALTER TABLE account DROP gmail_collected_by_id');
    }
}
