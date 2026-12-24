<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * message.mailbox_id, message.imap_uid and message.copies_confirmed_at go
 * (#434). Where a message is kept is message_location since #415; the two
 * columns were mirrored into it while the code moved over, and the third
 * served the ghost repair that came out with them.
 *
 * Only once the install has done what #415 left for it: given every copy in a
 * synced folder its size (MessageImapRepository::backfillSizes()), and folded
 * the duplicates the merge job folds (ImapCopyMerger). Until then the code removed
 * in this release is what keeps mail without a size from being stored twice
 * when another client moves it, so the migration refuses to run, and says
 * which of the two is not done. Both are one sync of every folder under
 * v0.5.0 or earlier — v0.4.1 at least, which brought them.
 *
 * Only accounts whose mail is switched on count (#1200). One that is kept for
 * its calendar alone is never synced, so its folders are never swept, and
 * waiting for them held the upgrade back for good. Nothing it holds can be
 * stored twice while nothing reaches the server, and switched back on, each
 * folder's sweep sizes its copies before the sync asks for any new mail
 * (MessageSyncer::syncMailbox()).
 *
 * And only copies a sweep can still size. A sweep gives a size to every copy
 * the server describes, so one that was there for a sweep and has none after
 * it never gets one: a message deleted but not expunged, which iCloud lists and
 * will not hand out. One of those held an install back for good (#1200). It
 * is let through because waiting changes nothing, and a copy the server will
 * not hand out is not one another client moves.
 */
final class Version20261215120000 extends AbstractMigration
{
    /**
     * Copies in synced folders of mail stored without a size, unless their
     * folder has been swept since, by a release that fills sizes in.
     *
     * swept_at alone does not say which release swept: the column is older
     * than the sizes. So the sweep has to come after the migration that added
     * them, and some mail of the account has to have one. The second is for an
     * upgrade from before v0.4.1 straight to here: this check stops it with
     * that migration already recorded, and the old release then goes on
     * sweeping without sizing anything.
     */
    public const string UNSIZED = <<<'SQL'
        SELECT count(*) FROM message m
        JOIN message_location l ON l.message_id = m.id
        JOIN mailbox mb ON mb.id = l.mailbox_id
        JOIN account a ON a.id = mb.account_id
        WHERE l.imap_uid IS NOT NULL AND m.rfc822_size IS NULL
          AND mb.is_sync_enabled = true AND a.mail_enabled = true
          AND NOT (
            mb.swept_at IS NOT NULL
            AND mb.swept_at > m.created_at
            AND mb.swept_at > (
                SELECT v.executed_at FROM doctrine_migration_versions v
                WHERE v.version = 'DoctrineMigrations\Version20261029160000'
            )
            AND EXISTS (SELECT 1 FROM message s WHERE s.account_id = a.id AND s.rfc822_size IS NOT NULL)
          ) IS TRUE
        SQL;

    /**
     * Groups of messages the merge job would fold into one: its own rule
     * (MessageImapRepository::findDuplicateCopyGroups()), account-wide, in
     * the accounts it runs for: it is queued by a sweep.
     */
    public const string UNMERGED = <<<'SQL'
        SELECT count(*) FROM (
            SELECT 1 FROM message m
            JOIN account a ON a.id = m.account_id
            WHERE m.message_id IS NOT NULL AND m.rfc822_size IS NOT NULL AND a.mail_enabled = true
              AND EXISTS (SELECT 1 FROM message_location l WHERE l.message_id = m.id)
            GROUP BY m.account_id, m.message_id, m.rfc822_size
            HAVING count(*) > 1 AND count(DISTINCT m.server_email_id) <= 1
        ) d
        SQL;

    public function getDescription(): string
    {
        return 'Drop message.mailbox_id, imap_uid and copies_confirmed_at, once every copy is sized and merged';
    }

    public function up(Schema $schema): void
    {
        $unsized  = (int) $this->connection->fetchOne(self::UNSIZED);
        $unmerged = (int) $this->connection->fetchOne(self::UNMERGED);

        $this->abortIf(
            0 < $unsized || 0 < $unmerged,
            sprintf(
                'plMail cannot upgrade this database yet: %d stored copies have no size and %d messages are stored more than once.'
                . ' Run the previous release until every synced folder has synced once, then upgrade again (#434).',
                $unsized,
                $unmerged,
            ),
        );

        $this->addSql('ALTER TABLE message DROP COLUMN mailbox_id');
        $this->addSql('ALTER TABLE message DROP COLUMN imap_uid');
        $this->addSql('ALTER TABLE message DROP COLUMN copies_confirmed_at');
    }

    /**
     * The columns back, filled from each message's first location as the
     * primary was chosen: a real folder before a mirror, the oldest first.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD mailbox_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE message ADD imap_uid INT DEFAULT NULL');
        $this->addSql('ALTER TABLE message ADD copies_confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE message m SET mailbox_id = p.mailbox_id, imap_uid = p.imap_uid
            FROM (
                SELECT DISTINCT ON (l.message_id) l.message_id, l.mailbox_id, l.imap_uid
                FROM message_location l JOIN mailbox mb ON mb.id = l.mailbox_id
                ORDER BY l.message_id, mb.mirrors_other_folders, l.id
            ) p
            WHERE p.message_id = m.id
            SQL);
        $this->addSql('CREATE INDEX IDX_B6BD307F66EC35CC ON message (mailbox_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_message_mailbox_imap_uid ON message (mailbox_id, imap_uid)');
        $this->addSql('CREATE INDEX idx_message_unseen_mailbox ON message (mailbox_id) WHERE seen_at IS NULL');
        $this->addSql('ALTER TABLE message ADD CONSTRAINT FK_B6BD307F66EC35CC FOREIGN KEY (mailbox_id) REFERENCES mailbox (id) ON DELETE CASCADE NOT DEFERRABLE');
    }
}
