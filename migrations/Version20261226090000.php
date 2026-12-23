<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Order mail by the date it is shown with, and put conversations back in place.
 *
 * The index is Email/query's default order. That order is now taken from the
 * date Email/get answers with, which falls back for mail sent from here
 * (#1186), and idx_message_account_received_at cannot serve an expression. The
 * old index stays: AI and summary reads bound by received_at still use it.
 *
 * The update is for conversations with a deleted reply. Their place in the list
 * only ever moved forward, so they are still where the deleted reply put them
 * (#1141). It is MessageThread::lastActivityAmong() for the case that can be
 * wrong: mail outside Spam and the bin, beside mail inside them. Only a
 * conversation carrying one of those labels can be affected, and the join on
 * thread_label is what keeps this from reading every message there is.
 *
 * Not reversed: the values it replaces were wrong.
 */
final class Version20261226090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index message by the date it is shown with, and re-place conversations whose newest mail was deleted';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_message_account_dated_at
                ON message (account_id, (COALESCE(received_at, sent_at, created_at)) DESC NULLS LAST, id DESC)
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE message_thread t SET last_message_at = kept.at
            FROM (
                SELECT m.thread_id, MAX(COALESCE(m.received_at, m.sent_at, m.created_at)) AS at
                FROM message m
                WHERE m.thread_id IN (
                    SELECT tl.message_thread_id FROM thread_label tl
                    JOIN label l ON l.id = tl.label_id
                    WHERE l.role IN ('trash', 'spam')
                )
                AND NOT EXISTS (
                    SELECT 1 FROM message_label ml
                    JOIN label l ON l.id = ml.label_id
                    WHERE ml.message_id = m.id AND l.role IN ('trash', 'spam')
                )
                AND (m.sent_at IS NOT NULL OR NOT jsonb_exists(m.flags::jsonb, '\Draft'))
                GROUP BY m.thread_id
            ) kept
            WHERE kept.thread_id = t.id AND kept.at < t.last_message_at
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_message_account_dated_at');
    }
}
