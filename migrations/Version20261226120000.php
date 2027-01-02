<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Keep the list counters as stored numbers, instead of counting them again on
 * every view (#961).
 *
 * Every badge, every tab of the strip and every pager total was a COUNT over
 * the reader's mail: on a mailbox of 436,628 messages the tab counts took
 * 600–950 ms, the sidebar's per-role badges 580 ms, JMAP's per-label counts
 * up to a second, and a page asks several of them. They change only when mail
 * does, so they are kept in mail_count and changed with it, and a view reads a
 * few rows per account.
 *
 * ── What is counted ──────────────────────────────────────────────────────────
 * One row per account and "bucket", each holding conversations and emails,
 * all of them and the unread ones, with and without what is in the bin:
 *
 *   label        one label (label_id): what JMAP and a label list count
 *   role         one system role (role), so a conversation wearing two labels
 *                of a role counts once; the Inbox is split by tab (category,
 *                user_category_id), and the NULL category is mail held for
 *                the assistant, which is in the Inbox and in no tab
 *   labelled     carrying at least one custom label: the collapsed LABELS
 *                heading, which cannot add up the labels' own numbers
 *   starred      starred
 *   all_mail     outside Spam
 *   unread_view  outside Spam and Snoozed
 *
 * "Live" is outside the bin: a conversation once it is binned (#268), an
 * email once it wears Trash. The readers pick the column their list uses.
 * Account switches, hidden accounts, workspaces and shared mailboxes are not
 * stored: they choose which accounts' rows a reader adds up.
 *
 * ── Kept by the database ─────────────────────────────────────────────────────
 * For the reason Version20261022160000 gives for `binned`: what changes a
 * count is scattered over the ORM, raw SQL and cascades, and a number kept
 * from PHP would be right on the paths somebody remembered. Triggers see
 * every write.
 *
 * Each conversation and each email records what it last added to the counts
 * (thread_count_state, message_count_state). A write recomputes what the ones
 * it touched add now, from the tables as they are, takes the difference to
 * what they recorded, and adds that. So the order of the statements in a
 * flush does not matter, a second recompute changes nothing, and the binned
 * trigger, which updates the conversation in the middle of a label write, is
 * simply one more write. Adjusting the counts by what each statement seemed
 * to change was the obvious alternative, and wrong as soon as two triggers
 * each saw half of one change.
 *
 * A count row is only ever written for a label and an account that still
 * exist: a label or an account being deleted takes its rows with it, and the
 * cascade that removes their mail must not write them back.
 *
 * ── Cost ─────────────────────────────────────────────────────────────────────
 * A label going on or off, a read state, a star, a tab or the bin changing
 * recomputes that conversation or email: a few index reads and an upsert of
 * the rows that moved. Flag changes that move no count (listed_at, pins,
 * snoozes' timestamps) fire nothing, by the WHEN clauses. The fill at the end
 * reads every conversation and email once.
 */
final class Version20261226120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the list counters per account, kept by triggers, so views stop counting the mailbox (#961).';
    }

    public function up(Schema $schema): void
    {
        // Names spelled out by the reader in MailCountRepository::BUCKETS.
        // NULLS NOT DISTINCT because most keys leave label, role or tab empty,
        // and the upsert has to find the one row for each of those.
        $this->addSql(<<<'SQL'
            CREATE TABLE mail_count (
                account_id INT NOT NULL REFERENCES account (id) ON DELETE CASCADE,
                bucket VARCHAR(16) NOT NULL,
                label_id INT DEFAULT NULL REFERENCES label (id) ON DELETE CASCADE,
                role VARCHAR(255) DEFAULT NULL,
                category VARCHAR(255) DEFAULT NULL,
                user_category_id INT DEFAULT NULL,
                threads INT DEFAULT 0 NOT NULL,
                unread_threads INT DEFAULT 0 NOT NULL,
                live_threads INT DEFAULT 0 NOT NULL,
                live_unread_threads INT DEFAULT 0 NOT NULL,
                emails INT DEFAULT 0 NOT NULL,
                unread_emails INT DEFAULT 0 NOT NULL,
                live_emails INT DEFAULT 0 NOT NULL,
                live_unread_emails INT DEFAULT 0 NOT NULL,
                CONSTRAINT uniq_mail_count_key UNIQUE NULLS NOT DISTINCT (account_id, bucket, label_id, role, category, user_category_id)
            )
        SQL);
        $this->addSql('CREATE INDEX idx_mail_count_label ON mail_count (label_id) WHERE label_id IS NOT NULL');

        // What each conversation and email last added: the inputs of
        // plmail_count_rows(), not its rows, so a state is one row however
        // many labels it has. No foreign key: the state of a deleted row is
        // what its deletion subtracts.
        foreach (['thread' => 'thread_id', 'message' => 'message_id'] as $kind => $id) {
            $this->addSql(sprintf(<<<'SQL'
                CREATE TABLE %s_count_state (
                    %s INT NOT NULL PRIMARY KEY,
                    account_id INT NOT NULL,
                    category VARCHAR(255) DEFAULT NULL,
                    user_category_id INT DEFAULT NULL,
                    unread BOOLEAN NOT NULL,
                    live BOOLEAN NOT NULL,
                    starred BOOLEAN NOT NULL,
                    label_ids INT[] NOT NULL,
                    roles VARCHAR(255)[] NOT NULL
                )
            SQL, $kind, $id));
        }

        // The buckets a conversation or an email is counted in, from what it
        // is. One definition for both levels and for both sides of a delta.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_count_rows(
                account_id INT, category VARCHAR, user_category_id INT,
                unread BOOLEAN, live BOOLEAN, starred BOOLEAN,
                label_ids INT[], roles VARCHAR[]
            ) RETURNS TABLE (
                account_id INT, bucket VARCHAR, label_id INT, role VARCHAR,
                category VARCHAR, user_category_id INT, unread BOOLEAN, live BOOLEAN
            )
            LANGUAGE sql IMMUTABLE AS $$
                SELECT $1, 'label', l, NULL, NULL, NULL, $4, $5 FROM unnest($7) AS l
                UNION ALL
                SELECT $1, 'role', NULL, r,
                       CASE WHEN r = 'inbox' THEN $2 END,
                       CASE WHEN r = 'inbox' THEN $3 END,
                       $4, $5
                  FROM (SELECT DISTINCT r FROM unnest($8) AS r WHERE r IS NOT NULL) roles
                UNION ALL
                SELECT $1, 'labelled', NULL, NULL, NULL, NULL, $4, $5
                 WHERE EXISTS (SELECT 1 FROM unnest($8) AS r WHERE r IS NULL)
                UNION ALL
                SELECT $1, 'starred', NULL, NULL, NULL, NULL, $4, $5 WHERE $6
                UNION ALL
                SELECT $1, 'all_mail', NULL, NULL, NULL, NULL, $4, $5
                 WHERE ('spam' = ANY ($8)) IS NOT TRUE
                UNION ALL
                SELECT $1, 'unread_view', NULL, NULL, NULL, NULL, $4, $5
                 WHERE NOT ($8 && ARRAY['spam', 'snoozed']::VARCHAR[])
            $$
        SQL);

        // The two scratch tables a recount works in, per transaction: what the
        // touched rows recorded and are now, and the difference per counter.
        // Emptied rather than created at each call, which is most calls.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_begin_count_delta() RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                IF to_regclass('pg_temp.plmail_count_side') IS NULL THEN
                    CREATE TEMP TABLE plmail_count_side (
                        sign INT, account_id INT, category VARCHAR, user_category_id INT,
                        unread BOOLEAN, live BOOLEAN, starred BOOLEAN, label_ids INT[], roles VARCHAR[]
                    ) ON COMMIT DROP;
                    CREATE TEMP TABLE plmail_count_delta (
                        account_id INT, bucket VARCHAR, label_id INT, role VARCHAR,
                        category VARCHAR, user_category_id INT,
                        n INT, unread INT, live INT, live_unread INT
                    ) ON COMMIT DROP;
                ELSE
                    TRUNCATE plmail_count_side, plmail_count_delta;
                END IF;
            END
            $$
        SQL);

        // Recount the conversations a write touched: what they recorded goes
        // in with -1, what they are now with +1, and plmail_apply_count_delta()
        // adds up the difference. Three statements, not one: a statement that
        // deletes a conversation's state and inserts its new one collides with
        // itself on the key, since both see the table as it was before it.
        // `roles` keeps one entry per label, NULL for a custom one, so
        // plmail_count_rows() can tell a conversation carrying a custom label.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_refresh_thread_counts(ids INT[]) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_begin_count_delta();

                INSERT INTO plmail_count_side
                SELECT -1, s.account_id, s.category, s.user_category_id, s.unread, s.live, s.starred, s.label_ids, s.roles
                  FROM thread_count_state s
                 WHERE s.thread_id = ANY (ids);

                DELETE FROM thread_count_state WHERE thread_id = ANY (ids);

                WITH fresh AS (
                    INSERT INTO thread_count_state
                    SELECT t.id, t.account_id, t.category, t.user_category_id,
                           t.unread_count > 0, NOT t.binned, t.starred_at IS NOT NULL,
                           COALESCE(array_agg(l.id) FILTER (WHERE l.id IS NOT NULL), '{}'),
                           COALESCE(array_agg(l.role) FILTER (WHERE l.id IS NOT NULL), '{}')
                      FROM message_thread t
                      LEFT JOIN thread_label tl ON tl.message_thread_id = t.id
                      LEFT JOIN label l ON l.id = tl.label_id
                     WHERE t.id = ANY (ids)
                     GROUP BY t.id
                    RETURNING *
                )
                INSERT INTO plmail_count_side
                SELECT 1, f.account_id, f.category, f.user_category_id, f.unread, f.live, f.starred, f.label_ids, f.roles
                  FROM fresh f;

                PERFORM plmail_apply_count_delta('threads');
            END
            $$
        SQL);

        // The same for emails. An email's tab is its conversation's; an email
        // is live until it wears Trash.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_refresh_message_counts(ids INT[]) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_begin_count_delta();

                INSERT INTO plmail_count_side
                SELECT -1, s.account_id, s.category, s.user_category_id, s.unread, s.live, s.starred, s.label_ids, s.roles
                  FROM message_count_state s
                 WHERE s.message_id = ANY (ids);

                DELETE FROM message_count_state WHERE message_id = ANY (ids);

                WITH labelled AS (
                    SELECT m.id, m.account_id, t.category, t.user_category_id,
                           m.seen_at IS NULL AS unread, m.starred_at IS NOT NULL AS starred,
                           COALESCE(array_agg(l.id) FILTER (WHERE l.id IS NOT NULL), '{}') AS label_ids,
                           COALESCE(array_agg(l.role) FILTER (WHERE l.id IS NOT NULL), '{}') AS roles
                      FROM message m
                      LEFT JOIN message_thread t ON t.id = m.thread_id
                      LEFT JOIN message_label ml ON ml.message_id = m.id
                      LEFT JOIN label l ON l.id = ml.label_id
                     WHERE m.id = ANY (ids)
                     GROUP BY m.id, t.id
                ), fresh AS (
                    INSERT INTO message_count_state
                    SELECT b.id, b.account_id, b.category, b.user_category_id, b.unread,
                           ('trash' = ANY (b.roles)) IS NOT TRUE, b.starred, b.label_ids, b.roles
                      FROM labelled b
                    RETURNING *
                )
                INSERT INTO plmail_count_side
                SELECT 1, f.account_id, f.category, f.user_category_id, f.unread, f.live, f.starred, f.label_ids, f.roles
                  FROM fresh f;

                PERFORM plmail_apply_count_delta('emails');
            END
            $$
        SQL);

        // Add the delta to the conversation or the email columns. In key
        // order, so two transactions moving the same rows take their locks in
        // the same order rather than deadlocking. Rows of a label or an
        // account deleted in this statement are skipped (see the class
        // docblock), and rows left at zero everywhere are dropped.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_apply_count_delta(grain TEXT) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO plmail_count_delta
                SELECT r.account_id, r.bucket, r.label_id, r.role, r.category, r.user_category_id,
                       SUM(d.sign), SUM(d.sign * r.unread::INT), SUM(d.sign * r.live::INT),
                       SUM(d.sign * (r.live AND r.unread)::INT)
                  FROM plmail_count_side d,
                       LATERAL plmail_count_rows(d.account_id, d.category, d.user_category_id, d.unread, d.live, d.starred, d.label_ids, d.roles) r
                 GROUP BY 1, 2, 3, 4, 5, 6;

                DELETE FROM plmail_count_delta
                 WHERE (n = 0 AND unread = 0 AND live = 0 AND live_unread = 0)
                    OR NOT EXISTS (SELECT 1 FROM account a WHERE a.id = plmail_count_delta.account_id)
                    OR (label_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM label l WHERE l.id = plmail_count_delta.label_id));

                IF NOT EXISTS (SELECT 1 FROM plmail_count_delta) THEN
                    RETURN;
                END IF;

                EXECUTE format($f$
                    INSERT INTO mail_count AS c (account_id, bucket, label_id, role, category, user_category_id, %1$I, %2$I, %3$I, %4$I)
                    SELECT account_id, bucket, label_id, role, category, user_category_id, n, unread, live, live_unread
                      FROM plmail_count_delta
                     ORDER BY account_id, bucket, label_id, role, category, user_category_id
                    ON CONFLICT ON CONSTRAINT uniq_mail_count_key DO UPDATE
                       SET %1$I = c.%1$I + EXCLUDED.%1$I,
                           %2$I = c.%2$I + EXCLUDED.%2$I,
                           %3$I = c.%3$I + EXCLUDED.%3$I,
                           %4$I = c.%4$I + EXCLUDED.%4$I
                $f$, grain, 'unread_' || grain, 'live_' || grain, 'live_unread_' || grain);

                DELETE FROM mail_count c
                 USING plmail_count_delta d
                 WHERE c.account_id = d.account_id AND c.bucket = d.bucket
                   AND c.label_id IS NOT DISTINCT FROM d.label_id AND c.role IS NOT DISTINCT FROM d.role
                   AND c.category IS NOT DISTINCT FROM d.category AND c.user_category_id IS NOT DISTINCT FROM d.user_category_id
                   AND c.threads = 0 AND c.unread_threads = 0 AND c.live_threads = 0 AND c.live_unread_threads = 0
                   AND c.emails = 0 AND c.unread_emails = 0 AND c.live_emails = 0 AND c.live_unread_emails = 0;
            END
            $$
        SQL);

        // ── Conversations ────────────────────────────────────────────────────
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_thread_label_counts() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_refresh_thread_counts(ARRAY(SELECT DISTINCT message_thread_id FROM changed));
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER thread_label_counts_insert AFTER INSERT ON thread_label
            REFERENCING NEW TABLE AS changed
            FOR EACH STATEMENT EXECUTE FUNCTION plmail_thread_label_counts()
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER thread_label_counts_delete AFTER DELETE ON thread_label
            REFERENCING OLD TABLE AS changed
            FOR EACH STATEMENT EXECUTE FUNCTION plmail_thread_label_counts()
        SQL);

        // A conversation's own columns. A new one with no label yet still
        // counts in All Mail; a deleted one subtracts what it added. A change
        // of tab moves its emails' Inbox rows too.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_thread_counts() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    PERFORM plmail_refresh_thread_counts(ARRAY[OLD.id]);
                    RETURN NULL;
                END IF;

                PERFORM plmail_refresh_thread_counts(ARRAY[NEW.id]);

                IF TG_OP = 'UPDATE' AND (OLD.category IS DISTINCT FROM NEW.category
                                         OR OLD.user_category_id IS DISTINCT FROM NEW.user_category_id) THEN
                    PERFORM plmail_refresh_message_counts(ARRAY(SELECT id FROM message WHERE thread_id = NEW.id));
                END IF;

                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_thread_counts_insert AFTER INSERT ON message_thread
            FOR EACH ROW EXECUTE FUNCTION plmail_thread_counts()
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_thread_counts_update AFTER UPDATE ON message_thread
            FOR EACH ROW WHEN (
                (OLD.unread_count > 0) IS DISTINCT FROM (NEW.unread_count > 0)
                OR OLD.binned IS DISTINCT FROM NEW.binned
                OR (OLD.starred_at IS NULL) IS DISTINCT FROM (NEW.starred_at IS NULL)
                OR OLD.category IS DISTINCT FROM NEW.category
                OR OLD.user_category_id IS DISTINCT FROM NEW.user_category_id
                OR OLD.account_id IS DISTINCT FROM NEW.account_id
            )
            EXECUTE FUNCTION plmail_thread_counts()
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_thread_counts_delete AFTER DELETE ON message_thread
            FOR EACH ROW EXECUTE FUNCTION plmail_thread_counts()
        SQL);

        // ── Emails ───────────────────────────────────────────────────────────
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_label_counts() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_refresh_message_counts(ARRAY(SELECT DISTINCT message_id FROM changed));
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_label_counts_insert AFTER INSERT ON message_label
            REFERENCING NEW TABLE AS changed
            FOR EACH STATEMENT EXECUTE FUNCTION plmail_message_label_counts()
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_label_counts_delete AFTER DELETE ON message_label
            REFERENCING OLD TABLE AS changed
            FOR EACH STATEMENT EXECUTE FUNCTION plmail_message_label_counts()
        SQL);

        // Per row, like the binned trigger on message and for its reason: an
        // UPDATE that moves no count — most of them — costs nothing.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_counts() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_refresh_message_counts(ARRAY[CASE WHEN TG_OP = 'DELETE' THEN OLD.id ELSE NEW.id END]);
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_counts_insert AFTER INSERT ON message
            FOR EACH ROW EXECUTE FUNCTION plmail_message_counts()
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_counts_update AFTER UPDATE ON message
            FOR EACH ROW WHEN (
                (OLD.seen_at IS NULL) IS DISTINCT FROM (NEW.seen_at IS NULL)
                OR (OLD.starred_at IS NULL) IS DISTINCT FROM (NEW.starred_at IS NULL)
                OR OLD.thread_id IS DISTINCT FROM NEW.thread_id
                OR OLD.account_id IS DISTINCT FROM NEW.account_id
            )
            EXECUTE FUNCTION plmail_message_counts()
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_counts_delete AFTER DELETE ON message
            FOR EACH ROW EXECUTE FUNCTION plmail_message_counts()
        SQL);

        // TRUNCATE fires no row or statement trigger, and app:reset and the
        // test support truncate the mail tables. Emptied with them, so a
        // reset mailbox does not keep its old numbers.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_truncate_counts() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_TABLE_NAME = 'message_thread' THEN
                    TRUNCATE thread_count_state;
                    UPDATE mail_count SET threads = 0, unread_threads = 0, live_threads = 0, live_unread_threads = 0;
                ELSE
                    TRUNCATE message_count_state;
                    UPDATE mail_count SET emails = 0, unread_emails = 0, live_emails = 0, live_unread_emails = 0;
                END IF;

                DELETE FROM mail_count
                 WHERE threads = 0 AND unread_threads = 0 AND live_threads = 0 AND live_unread_threads = 0
                   AND emails = 0 AND unread_emails = 0 AND live_emails = 0 AND live_unread_emails = 0;

                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql('CREATE TRIGGER message_thread_counts_truncate AFTER TRUNCATE ON message_thread FOR EACH STATEMENT EXECUTE FUNCTION plmail_truncate_counts()');
        $this->addSql('CREATE TRIGGER message_counts_truncate AFTER TRUNCATE ON message FOR EACH STATEMENT EXECUTE FUNCTION plmail_truncate_counts()');

        // What is there already.
        $this->addSql('SELECT plmail_refresh_thread_counts(ARRAY(SELECT id FROM message_thread))');
        $this->addSql('SELECT plmail_refresh_message_counts(ARRAY(SELECT id FROM message))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS message_counts_truncate ON message');
        $this->addSql('DROP TRIGGER IF EXISTS message_thread_counts_truncate ON message_thread');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_truncate_counts()');
        $this->addSql('DROP TRIGGER IF EXISTS message_counts_delete ON message');
        $this->addSql('DROP TRIGGER IF EXISTS message_counts_update ON message');
        $this->addSql('DROP TRIGGER IF EXISTS message_counts_insert ON message');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_message_counts()');
        $this->addSql('DROP TRIGGER IF EXISTS message_label_counts_delete ON message_label');
        $this->addSql('DROP TRIGGER IF EXISTS message_label_counts_insert ON message_label');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_message_label_counts()');
        $this->addSql('DROP TRIGGER IF EXISTS message_thread_counts_delete ON message_thread');
        $this->addSql('DROP TRIGGER IF EXISTS message_thread_counts_update ON message_thread');
        $this->addSql('DROP TRIGGER IF EXISTS message_thread_counts_insert ON message_thread');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_thread_counts()');
        $this->addSql('DROP TRIGGER IF EXISTS thread_label_counts_delete ON thread_label');
        $this->addSql('DROP TRIGGER IF EXISTS thread_label_counts_insert ON thread_label');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_thread_label_counts()');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_refresh_message_counts(INT[])');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_refresh_thread_counts(INT[])');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_apply_count_delta(TEXT)');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_begin_count_delta()');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_count_rows(INT, VARCHAR, INT, BOOLEAN, BOOLEAN, BOOLEAN, INT[], VARCHAR[])');
        $this->addSql('DROP TABLE IF EXISTS message_count_state');
        $this->addSql('DROP TABLE IF EXISTS thread_count_state');
        $this->addSql('DROP TABLE IF EXISTS mail_count');
    }
}
