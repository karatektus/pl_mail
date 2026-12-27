<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Let two writers of one conversation take turns, and let the database derive
 * everything a conversation shows from its emails (#1309).
 *
 * ── The race ────────────────────────────────────────────────────────────────
 * Every value a conversation derives from its emails was worked out from what
 * the writer could see, and a writer does not see another's changes before
 * they commit. Four places were wrong for that one reason:
 *
 *   counters     The refresh read a conversation's recorded state in one
 *                statement and deleted it in the next (Version20261226120000).
 *                A second writer waiting on the DELETE found the row gone and
 *                inserted the key the first had just inserted: "duplicate key
 *                value violates unique constraint thread_count_state_pkey",
 *                which a Gmail batch writes the message off for, since it is
 *                no retryable error. Or it subtracted a state the first had
 *                already replaced, and the count drifted.
 *   bin flag     A reply arriving while the conversation's last email was
 *                binned: the reply's trigger looked only at conversations
 *                already binned, the bin side could not see the reply, and the
 *                conversation stayed binned with a live email in it — new mail
 *                missing from the Inbox (Version20261022160000).
 *   aggregates   unread_count, last_message_at, message_count and
 *                attachment_count were written by PHP from the emails the
 *                request had loaded, so the last writer won: a conversation
 *                marked read while a reply arrived could stay read.
 *   labels       ThreadLabelSynchronizer rebuilt the conversation's labels as
 *                the union of its emails' labels, from memory. One request
 *                taking label L off one email while another put L on a second
 *                left the conversation without L.
 *
 * ── Taking turns ────────────────────────────────────────────────────────────
 * Every recompute starts by locking the conversation rows it is about to read
 * (plmail_lock_threads: FOR NO KEY UPDATE, in id order). A second writer of
 * the same conversation waits there until the first commits, and its next
 * statement sees everything the first wrote. Whoever recomputes last has seen
 * every committed change and its own, and a change not yet committed will
 * recompute again when its own trigger gets the lock — so the stored answer is
 * always the answer for what is there. The one rule this needs is that every
 * write that changes a derived value fires a recompute of that conversation.
 *
 * The conversation row rather than an advisory lock, which #1309 also weighed.
 * An UPDATE of message_thread already holds that row before its triggers run,
 * so an advisory lock taken in a trigger would be taken in the other order
 * from a recompute that locks first and updates the row second, and the two
 * would deadlock as soon as a click met a sync. The cost is the one #1309
 * names: a label write waits for an open update of the same conversation even
 * when that update moves nothing. Writers of different conversations do not
 * wait for each other.
 *
 * An email without a conversation locks its own row instead.
 *
 * ── The database owns what a conversation derives ───────────────────────────
 * plmail_refresh_threads() recomputes, for the conversations a write touched,
 * their labels (the union of their emails'), unread_count, last_message_at,
 * message_count, attachment_count and binned, under the lock, from the tables
 * as they are. Its rules are MessageThread::unreadAmong() and
 * lastActivityAmong() and #268's bin rule, in SQL. PHP still computes the same
 * values for the request it is in, so what it renders after a change is
 * right, but what it writes is overruled: a write of those columns from
 * outside a trigger recomputes them, and a conversation label deleted that an
 * email still wears is put back. Locking in PHP instead was turned down for
 * the reason LabelLinksMiddleware gives: every writer would have to remember
 * it, and one that forgot would race as before.
 *
 * A conversation with no email keeps its labels, its counts and
 * last_message_at: there is nothing to derive them from, and the threads the
 * tests and the list samples build by hand are exactly that. Only its bin flag
 * is worked out, by #268's rule as before.
 *
 * ── Counters without a shared row to wait on ────────────────────────────────
 * mail_count was updated in place, so a change that moved a count held the
 * account's All Mail and Unread rows until it committed, and every other
 * conversation's change waited for it — through a whole import flush. Rows
 * locked in a different order by two such transactions deadlocked. Now a
 * change only inserts its difference into mail_count_delta, which locks
 * nothing anybody else wants; readers add mail_count and the deltas up
 * (the mail_count_now view), and plmail_fold_mail_count(), run every minute by
 * app:mail:fold-counts, moves the deltas into mail_count. A delta is only
 * folded once it is committed, since the fold deletes what it can see.
 *
 * No foreign keys on mail_count_delta: a label deleted while somebody else's
 * delta for it is being written must not fail that write. The fold drops the
 * deltas of labels and accounts that are gone.
 *
 * ── Cost ────────────────────────────────────────────────────────────────────
 * An email arriving, leaving, moving or being read recomputes its
 * conversation: a few index reads over the conversation's emails and their
 * labels. A label going on or off an email only adds or drops it from the
 * conversation, unless it is Spam or Trash (see plmail_message_label_threads).
 * An arriving email with two labels costs about 2.5 ms more than before,
 * measured on the test stack. The bin flag used to cost a primary-key lookup
 * for an arrival; it is part of the one recompute now. Nothing is backfilled:
 * values already off are put right the next time their conversation changes.
 */
final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let writers of one conversation take turns, derive its labels, unread count and activity in the database, and write counters as deltas (#1309).';
    }

    public function up(Schema $schema): void
    {
        // ── Delta journal ────────────────────────────────────────────────────
        // Insert-only. Indexed the way readers ask: an account's rows of one
        // bucket.
        //
        // DELIBERATELY NO IDENTITY COLUMN, and so no primary key. Doctrine
        // learns the id of a row it inserted from LASTVAL(), the last value
        // any sequence handed out in the session, and these rows are written
        // by triggers in the middle of Doctrine's own inserts: a sequence here
        // gave every new conversation the id of a journal row, and its emails
        // failed their foreign key. Nothing addresses a journal row alone —
        // the fold takes all of them it can see.
        $this->addSql(<<<'SQL'
            CREATE TABLE mail_count_delta (
                account_id INT NOT NULL,
                bucket VARCHAR(16) NOT NULL,
                label_id INT DEFAULT NULL,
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
                live_unread_emails INT DEFAULT 0 NOT NULL
            )
        SQL);
        $this->addSql('CREATE INDEX idx_mail_count_delta_account_bucket ON mail_count_delta (account_id, bucket)');

        // What readers read: the folded numbers plus what is not folded yet.
        // Grouped on the key, so a reader's conditions on it reach both
        // tables' indexes; GROUP BY puts NULLs together, as the key's
        // NULLS NOT DISTINCT does. Journal rows of a label or an account that
        // is gone are left out here, as the cascade takes mail_count's: the
        // journal has no foreign key to do it (see the fold).
        $this->addSql(<<<'SQL'
            CREATE VIEW mail_count_now AS
            SELECT account_id, bucket, label_id, role, category, user_category_id,
                   SUM(threads)::INT AS threads, SUM(unread_threads)::INT AS unread_threads,
                   SUM(live_threads)::INT AS live_threads, SUM(live_unread_threads)::INT AS live_unread_threads,
                   SUM(emails)::INT AS emails, SUM(unread_emails)::INT AS unread_emails,
                   SUM(live_emails)::INT AS live_emails, SUM(live_unread_emails)::INT AS live_unread_emails
              FROM (
                  SELECT account_id, bucket, label_id, role, category, user_category_id,
                         threads, unread_threads, live_threads, live_unread_threads,
                         emails, unread_emails, live_emails, live_unread_emails
                    FROM mail_count
                  UNION ALL
                  SELECT account_id, bucket, label_id, role, category, user_category_id,
                         threads, unread_threads, live_threads, live_unread_threads,
                         emails, unread_emails, live_emails, live_unread_emails
                    FROM mail_count_delta d
                   WHERE EXISTS (SELECT 1 FROM account a WHERE a.id = d.account_id)
                     AND (d.label_id IS NULL OR EXISTS (SELECT 1 FROM label l WHERE l.id = d.label_id))
              ) c
             GROUP BY account_id, bucket, label_id, role, category, user_category_id
        SQL);

        // Move what is committed into mail_count, in key order so two folds
        // at once take the rows in the same order. A delta inserted by a
        // transaction still open is not visible to the DELETE and waits for
        // the next fold. Rows left at zero everywhere are dropped.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_fold_mail_count() RETURNS INT
            LANGUAGE plpgsql AS $$
            DECLARE
                folded INT;
            BEGIN
                WITH gone AS (
                    DELETE FROM mail_count_delta RETURNING *
                ), sums AS (
                    SELECT account_id, bucket, label_id, role, category, user_category_id,
                           SUM(threads) AS threads, SUM(unread_threads) AS unread_threads,
                           SUM(live_threads) AS live_threads, SUM(live_unread_threads) AS live_unread_threads,
                           SUM(emails) AS emails, SUM(unread_emails) AS unread_emails,
                           SUM(live_emails) AS live_emails, SUM(live_unread_emails) AS live_unread_emails
                      FROM gone
                     GROUP BY 1, 2, 3, 4, 5, 6
                )
                INSERT INTO mail_count AS c (account_id, bucket, label_id, role, category, user_category_id,
                                             threads, unread_threads, live_threads, live_unread_threads,
                                             emails, unread_emails, live_emails, live_unread_emails)
                SELECT s.account_id, s.bucket, s.label_id, s.role, s.category, s.user_category_id,
                       s.threads, s.unread_threads, s.live_threads, s.live_unread_threads,
                       s.emails, s.unread_emails, s.live_emails, s.live_unread_emails
                  FROM sums s
                 WHERE EXISTS (SELECT 1 FROM account a WHERE a.id = s.account_id)
                   AND (s.label_id IS NULL OR EXISTS (SELECT 1 FROM label l WHERE l.id = s.label_id))
                 ORDER BY s.account_id, s.bucket, s.label_id, s.role, s.category, s.user_category_id
                ON CONFLICT ON CONSTRAINT uniq_mail_count_key DO UPDATE
                   SET threads = c.threads + EXCLUDED.threads,
                       unread_threads = c.unread_threads + EXCLUDED.unread_threads,
                       live_threads = c.live_threads + EXCLUDED.live_threads,
                       live_unread_threads = c.live_unread_threads + EXCLUDED.live_unread_threads,
                       emails = c.emails + EXCLUDED.emails,
                       unread_emails = c.unread_emails + EXCLUDED.unread_emails,
                       live_emails = c.live_emails + EXCLUDED.live_emails,
                       live_unread_emails = c.live_unread_emails + EXCLUDED.live_unread_emails;

                GET DIAGNOSTICS folded = ROW_COUNT;

                DELETE FROM mail_count
                 WHERE threads = 0 AND unread_threads = 0 AND live_threads = 0 AND live_unread_threads = 0
                   AND emails = 0 AND unread_emails = 0 AND live_emails = 0 AND live_unread_emails = 0;

                RETURN folded;
            END
            $$
        SQL);

        // ── Taking turns ─────────────────────────────────────────────────────
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_lock_threads(ids INT[]) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM 1 FROM message_thread WHERE id = ANY (ids) ORDER BY id FOR NO KEY UPDATE;
            END
            $$
        SQL);

        // ── What a conversation derives ──────────────────────────────────────
        // `prune` is false only for a conversation label being added: that
        // insert may come before its email's in the same flush, and taking it
        // off to put it back a statement later moves every count twice.
        //
        // Per email: set aside is Spam or Trash (Message::isSetAside()), the
        // instant is Message::occurredAt(), a draft is unsent and flagged
        // (Message::isUnsentDraft()). jsonb_exists() rather than the `?`
        // operator, which DBAL would read as a placeholder.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_refresh_threads(ids INT[], prune BOOLEAN DEFAULT true) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                IF ids IS NULL OR cardinality(ids) = 0 THEN
                    RETURN;
                END IF;

                PERFORM plmail_lock_threads(ids);

                INSERT INTO thread_label (message_thread_id, label_id)
                SELECT DISTINCT m.thread_id, ml.label_id
                  FROM message m
                  JOIN message_label ml ON ml.message_id = m.id
                  JOIN message_thread t ON t.id = m.thread_id
                 WHERE m.thread_id = ANY (ids)
                ON CONFLICT DO NOTHING;

                IF prune THEN
                    DELETE FROM thread_label tl
                     WHERE tl.message_thread_id = ANY (ids)
                       AND EXISTS (SELECT 1 FROM message m WHERE m.thread_id = tl.message_thread_id)
                       AND NOT EXISTS (
                           SELECT 1 FROM message m
                             JOIN message_label ml ON ml.message_id = m.id
                            WHERE m.thread_id = tl.message_thread_id AND ml.label_id = tl.label_id
                       );
                END IF;

                UPDATE message_thread t
                   SET unread_count = CASE WHEN a.n = 0 THEN t.unread_count ELSE a.unread END,
                       last_message_at = COALESCE(a.last_at, t.last_message_at),
                       message_count = CASE WHEN a.n = 0 THEN t.message_count ELSE a.n END,
                       attachment_count = CASE WHEN a.n = 0 THEN t.attachment_count ELSE a.attachments END,
                       binned = a.binned
                  FROM (
                      SELECT c.id,
                             COUNT(e.id) AS n,
                             COUNT(e.id) FILTER (WHERE e.has_attachments) AS attachments,
                             CASE WHEN bool_or(NOT e.aside) IS TRUE
                                  THEN COUNT(e.id) FILTER (WHERE NOT e.aside AND e.seen_at IS NULL)
                                  ELSE COUNT(e.id) FILTER (WHERE e.seen_at IS NULL)
                             END AS unread,
                             COALESCE(
                                 MAX(e.at) FILTER (WHERE NOT e.aside AND NOT e.draft),
                                 MAX(e.at) FILTER (WHERE NOT e.aside AND e.draft),
                                 MAX(e.at) FILTER (WHERE e.aside AND NOT e.draft),
                                 MAX(e.at) FILTER (WHERE e.aside AND e.draft)
                             ) AS last_at,
                             EXISTS (
                                 SELECT 1 FROM thread_label tl JOIN label l ON l.id = tl.label_id
                                  WHERE tl.message_thread_id = c.id AND l.role = 'trash'
                             ) AND bool_or(NOT e.trashed) IS NOT TRUE AS binned
                        FROM unnest(ids) AS c(id)
                        LEFT JOIN LATERAL (
                            SELECT m.id, m.seen_at, m.has_attachments,
                                   COALESCE(m.received_at, m.sent_at, m.created_at) AS at,
                                   (m.sent_at IS NULL AND jsonb_exists(m.flags::jsonb, '\Draft')) AS draft,
                                   EXISTS (
                                       SELECT 1 FROM message_label ml JOIN label l ON l.id = ml.label_id
                                        WHERE ml.message_id = m.id AND l.role IN ('spam', 'trash')
                                   ) AS aside,
                                   EXISTS (
                                       SELECT 1 FROM message_label ml JOIN label l ON l.id = ml.label_id
                                        WHERE ml.message_id = m.id AND l.role = 'trash'
                                   ) AS trashed
                              FROM message m
                             WHERE m.thread_id = c.id
                        ) e ON true
                       GROUP BY c.id
                  ) a
                 WHERE t.id = a.id
                   AND (t.unread_count, t.last_message_at, t.message_count, t.attachment_count, t.binned)
                       IS DISTINCT FROM (CASE WHEN a.n = 0 THEN t.unread_count ELSE a.unread END,
                                         COALESCE(a.last_at, t.last_message_at),
                                         CASE WHEN a.n = 0 THEN t.message_count ELSE a.n END,
                                         CASE WHEN a.n = 0 THEN t.attachment_count ELSE a.attachments END,
                                         a.binned);
            END
            $$
        SQL);

        // The bin flag's triggers and functions: the recompute above holds
        // the rule now, under the lock.
        foreach ([
            'message_label_binned_insert ON message_label',
            'message_label_binned_delete ON message_label',
            'thread_label_binned_insert ON thread_label',
            'thread_label_binned_delete ON thread_label',
            'message_binned_insert ON message',
            'message_binned_move ON message',
            'message_binned_delete ON message',
        ] as $trigger) {
            $this->addSql(sprintf('DROP TRIGGER IF EXISTS %s', $trigger));
        }
        foreach ([
            'plmail_message_binned_deleted()',
            'plmail_message_binned()',
            'plmail_thread_label_binned()',
            'plmail_message_label_binned()',
            'plmail_refresh_thread_binned(bigint[])',
        ] as $function) {
            $this->addSql(sprintf('DROP FUNCTION IF EXISTS %s', $function));
        }

        // An email's labels. Only what the labels that changed can move, under
        // the same lock: the union gains a label that went on, and loses one
        // that came off when no other email of the conversation still wears
        // it. The unread count, the activity and the bin flag read labels only
        // through Spam and Trash, so only those (or a label deleted with this
        // statement, whose role is gone) recompute the conversation whole.
        //
        // Narrow because Doctrine writes each label of an email as a statement
        // of its own: recomputing whole for each, an email arriving with two
        // labels was three full recomputes. Measured on the test stack, one
        // email with two labels into each of 200 conversations of 1 to 100
        // emails: the whole recompute each time added 5–8 ms an email, more
        // the longer the conversation; this adds about 2.5 ms, whatever its
        // length. Correct whatever the order, as the whole recompute
        // is: a label leaving and the same label arriving on another email
        // take turns on the lock, and whoever comes second sees the first.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_label_threads() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                touched INT[];
                whole INT[];
            BEGIN
                SELECT array_agg(DISTINCT m.thread_id) INTO touched
                  FROM changed c
                  JOIN message m ON m.id = c.message_id
                 WHERE m.thread_id IS NOT NULL;

                IF touched IS NULL THEN
                    RETURN NULL;
                END IF;

                PERFORM plmail_lock_threads(touched);

                IF TG_OP = 'INSERT' THEN
                    INSERT INTO thread_label (message_thread_id, label_id)
                    SELECT DISTINCT m.thread_id, c.label_id
                      FROM changed c
                      JOIN message m ON m.id = c.message_id
                     WHERE m.thread_id IS NOT NULL
                    ON CONFLICT DO NOTHING;
                ELSE
                    DELETE FROM thread_label tl
                     USING (
                         SELECT DISTINCT m.thread_id, c.label_id
                           FROM changed c
                           JOIN message m ON m.id = c.message_id
                          WHERE m.thread_id IS NOT NULL
                     ) gone
                     WHERE tl.message_thread_id = gone.thread_id
                       AND tl.label_id = gone.label_id
                       AND NOT EXISTS (
                           SELECT 1 FROM message m
                             JOIN message_label ml ON ml.message_id = m.id
                            WHERE m.thread_id = gone.thread_id AND ml.label_id = gone.label_id
                       );
                END IF;

                SELECT array_agg(DISTINCT m.thread_id) INTO whole
                  FROM changed c
                  JOIN message m ON m.id = c.message_id
                  LEFT JOIN label l ON l.id = c.label_id
                 WHERE m.thread_id IS NOT NULL
                   AND (l.id IS NULL OR l.role IN ('spam', 'trash'));

                PERFORM plmail_refresh_threads(whole);
                RETURN NULL;
            END
            $$
        SQL);
        foreach (['INSERT' => 'NEW', 'DELETE' => 'OLD'] as $event => $table) {
            $this->addSql(sprintf(<<<'SQL'
                CREATE TRIGGER message_label_threads_%s AFTER %s ON message_label
                REFERENCING %s TABLE AS changed
                FOR EACH STATEMENT EXECUTE FUNCTION plmail_message_label_threads()
            SQL, strtolower($event), $event, $table));
        }

        // A conversation's own labels, written from PHP. Only at depth 1 —
        // straight from the application — because the recompute writes this
        // table itself, and a label deleted by a cascade belongs to a label
        // that is gone. A deletion is put back if an email still wears it,
        // which is the stale union of race 4 above; an addition settles the
        // bin flag of a conversation without emails.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_thread_label_threads() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF pg_trigger_depth() = 1 THEN
                    PERFORM plmail_refresh_threads(
                        ARRAY(SELECT DISTINCT message_thread_id FROM changed),
                        TG_OP = 'DELETE'
                    );
                END IF;
                RETURN NULL;
            END
            $$
        SQL);
        foreach (['INSERT' => 'NEW', 'DELETE' => 'OLD'] as $event => $table) {
            $this->addSql(sprintf(<<<'SQL'
                CREATE TRIGGER thread_label_threads_%s AFTER %s ON thread_label
                REFERENCING %s TABLE AS changed
                FOR EACH STATEMENT EXECUTE FUNCTION plmail_thread_label_threads()
            SQL, strtolower($event), $event, $table));
        }

        // An email arriving, moving, changing what it adds, or leaving. Per
        // row on insert and update, for the reason the counters' triggers
        // are: an update that changes none of this costs nothing.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_threads() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    PERFORM plmail_refresh_threads(ARRAY[NEW.thread_id]);
                ELSE
                    PERFORM plmail_refresh_threads(ARRAY(
                        SELECT DISTINCT id FROM unnest(ARRAY[OLD.thread_id, NEW.thread_id]) AS id WHERE id IS NOT NULL
                    ));
                END IF;
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_threads_insert AFTER INSERT ON message
            FOR EACH ROW WHEN (NEW.thread_id IS NOT NULL)
            EXECUTE FUNCTION plmail_message_threads()
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_threads_update AFTER UPDATE ON message
            FOR EACH ROW WHEN (
                OLD.thread_id IS DISTINCT FROM NEW.thread_id
                OR (OLD.seen_at IS NULL) IS DISTINCT FROM (NEW.seen_at IS NULL)
                OR OLD.has_attachments IS DISTINCT FROM NEW.has_attachments
                OR OLD.received_at IS DISTINCT FROM NEW.received_at
                OR OLD.sent_at IS DISTINCT FROM NEW.sent_at
                OR OLD.created_at IS DISTINCT FROM NEW.created_at
                OR jsonb_exists(OLD.flags::jsonb, '\Draft') IS DISTINCT FROM jsonb_exists(NEW.flags::jsonb, '\Draft')
            )
            EXECUTE FUNCTION plmail_message_threads()
        SQL);

        // Once per DELETE, for the reason Version20261119150000 gives: a bulk
        // delete recomputes each conversation once, not once per email.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_threads_deleted() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_refresh_threads(ARRAY(
                    SELECT DISTINCT thread_id FROM gone WHERE thread_id IS NOT NULL
                ));
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_threads_delete AFTER DELETE ON message
            REFERENCING OLD TABLE AS gone
            FOR EACH STATEMENT EXECUTE FUNCTION plmail_message_threads_deleted()
        SQL);

        // PHP writing a derived column: overruled with what the emails say,
        // under the lock. Not from a trigger (the recompute's own UPDATE), and
        // not for a conversation without emails, whose numbers nothing else
        // can supply.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_thread_derived_written() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF pg_trigger_depth() = 1 AND EXISTS (SELECT 1 FROM message WHERE thread_id = NEW.id) THEN
                    PERFORM plmail_refresh_threads(ARRAY[NEW.id]);
                END IF;
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER message_thread_derived_written AFTER UPDATE ON message_thread
            FOR EACH ROW WHEN (
                OLD.unread_count IS DISTINCT FROM NEW.unread_count
                OR OLD.last_message_at IS DISTINCT FROM NEW.last_message_at
                OR OLD.message_count IS DISTINCT FROM NEW.message_count
                OR OLD.attachment_count IS DISTINCT FROM NEW.attachment_count
            )
            EXECUTE FUNCTION plmail_thread_derived_written()
        SQL);

        // ── Counters ─────────────────────────────────────────────────────────
        // An email's state remembers its conversation, so the email's
        // deletion can still lock it.
        $this->addSql('ALTER TABLE message_count_state ADD thread_id INT DEFAULT NULL');
        $this->addSql('UPDATE message_count_state s SET thread_id = m.thread_id FROM message m WHERE m.id = s.message_id');

        // Locked before the recorded state is read, so the state a refresh
        // subtracts is the one it replaces. Under the lock the delete and the
        // insert cannot meet another writer's.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_refresh_thread_counts(ids INT[]) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                IF ids IS NULL OR cardinality(ids) = 0 THEN
                    RETURN;
                END IF;

                PERFORM plmail_lock_threads(ids);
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

        // Emails lock their conversations — the ones they are in and the ones
        // their state recorded, for an email that moved or is gone — so an
        // email arriving and its conversation changing tab take turns, and
        // the arrival is counted in the tab the conversation ends up in.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_refresh_message_counts(ids INT[]) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                IF ids IS NULL OR cardinality(ids) = 0 THEN
                    RETURN;
                END IF;

                PERFORM plmail_lock_threads(ARRAY(
                    SELECT thread_id FROM message WHERE id = ANY (ids) AND thread_id IS NOT NULL
                    UNION
                    SELECT thread_id FROM message_count_state WHERE message_id = ANY (ids) AND thread_id IS NOT NULL
                ));
                PERFORM 1 FROM message WHERE id = ANY (ids) AND thread_id IS NULL ORDER BY id FOR NO KEY UPDATE;
                PERFORM plmail_begin_count_delta();

                INSERT INTO plmail_count_side
                SELECT -1, s.account_id, s.category, s.user_category_id, s.unread, s.live, s.starred, s.label_ids, s.roles
                  FROM message_count_state s
                 WHERE s.message_id = ANY (ids);

                DELETE FROM message_count_state WHERE message_id = ANY (ids);

                WITH labelled AS (
                    SELECT m.id, m.thread_id, m.account_id, t.category, t.user_category_id,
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
                    INSERT INTO message_count_state (message_id, account_id, category, user_category_id,
                                                     unread, live, starred, label_ids, roles, thread_id)
                    SELECT b.id, b.account_id, b.category, b.user_category_id, b.unread,
                           ('trash' = ANY (b.roles)) IS NOT TRUE, b.starred, b.label_ids, b.roles, b.thread_id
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

        // The difference goes into the journal; nothing waits on anything.
        // Rows of a label or an account deleted in this statement are still
        // skipped, so a cascade does not write a delta for what it removes.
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

                EXECUTE format($f$
                    INSERT INTO mail_count_delta (account_id, bucket, label_id, role, category, user_category_id, %1$I, %2$I, %3$I, %4$I)
                    SELECT account_id, bucket, label_id, role, category, user_category_id, n, unread, live, live_unread
                      FROM plmail_count_delta
                $f$, grain, 'unread_' || grain, 'live_' || grain, 'live_unread_' || grain);
            END
            $$
        SQL);

        // A change of tab moves the conversation's emails too: which ones is
        // asked after the lock, so an email arriving meanwhile is among them.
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

        // A truncate takes the journal's rows of that level with it.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_truncate_counts() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_fold_mail_count();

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
    }

    public function down(Schema $schema): void
    {
        // The counters go back to being written in place: fold the journal
        // first, so nothing it holds is lost.
        $this->addSql('SELECT plmail_fold_mail_count()');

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

        $this->addSql('ALTER TABLE message_count_state DROP thread_id');

        $this->addSql('DROP TRIGGER IF EXISTS message_thread_derived_written ON message_thread');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_thread_derived_written()');
        $this->addSql('DROP TRIGGER IF EXISTS message_threads_delete ON message');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_message_threads_deleted()');
        $this->addSql('DROP TRIGGER IF EXISTS message_threads_update ON message');
        $this->addSql('DROP TRIGGER IF EXISTS message_threads_insert ON message');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_message_threads()');
        $this->addSql('DROP TRIGGER IF EXISTS thread_label_threads_insert ON thread_label');
        $this->addSql('DROP TRIGGER IF EXISTS thread_label_threads_delete ON thread_label');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_thread_label_threads()');
        $this->addSql('DROP TRIGGER IF EXISTS message_label_threads_insert ON message_label');
        $this->addSql('DROP TRIGGER IF EXISTS message_label_threads_delete ON message_label');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_message_label_threads()');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_refresh_threads(INT[], BOOLEAN)');
        $this->addSql('DROP FUNCTION IF EXISTS plmail_lock_threads(INT[])');

        // The bin flag as Version20261022160000 and Version20261119150000
        // left it.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_refresh_thread_binned(thread_ids bigint[]) RETURNS void
            LANGUAGE sql AS $$
                UPDATE message_thread t
                   SET binned = s.binned
                  FROM (
                      SELECT c.id,
                             EXISTS (
                                 SELECT 1 FROM thread_label tl
                                 JOIN label l ON l.id = tl.label_id
                                 WHERE tl.message_thread_id = c.id AND l.role = 'trash'
                             )
                             AND NOT EXISTS (
                                 SELECT 1 FROM message m
                                 WHERE m.thread_id = c.id
                                   AND NOT EXISTS (
                                       SELECT 1 FROM message_label ml
                                       JOIN label l ON l.id = ml.label_id
                                       WHERE ml.message_id = m.id AND l.role = 'trash'
                                   )
                             ) AS binned
                        FROM message_thread c
                       WHERE c.id = ANY (thread_ids)
                  ) s
                 WHERE t.id = s.id
                   AND t.binned IS DISTINCT FROM s.binned
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_label_binned() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_refresh_thread_binned(ARRAY(
                    SELECT DISTINCT m.thread_id
                      FROM changed c
                      JOIN label l ON l.id = c.label_id AND l.role = 'trash'
                      JOIN message m ON m.id = c.message_id
                     WHERE m.thread_id IS NOT NULL
                ));
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_thread_label_binned() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_refresh_thread_binned(ARRAY(
                    SELECT DISTINCT c.message_thread_id
                      FROM changed c
                      JOIN label l ON l.id = c.label_id AND l.role = 'trash'
                ));
                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_binned() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP IN ('INSERT', 'UPDATE') AND NEW.thread_id IS NOT NULL
                   AND EXISTS (SELECT 1 FROM message_thread WHERE id = NEW.thread_id AND binned) THEN
                    PERFORM plmail_refresh_thread_binned(ARRAY[NEW.thread_id::bigint]);
                END IF;

                IF TG_OP IN ('DELETE', 'UPDATE') AND OLD.thread_id IS NOT NULL THEN
                    PERFORM plmail_refresh_thread_binned(ARRAY[OLD.thread_id::bigint]);
                END IF;

                RETURN NULL;
            END
            $$
        SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION plmail_message_binned_deleted() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM plmail_refresh_thread_binned(ARRAY(
                    SELECT DISTINCT c.thread_id
                      FROM gone c
                     WHERE c.thread_id IS NOT NULL
                ));
                RETURN NULL;
            END
            $$
        SQL);
        foreach (['insert' => 'INSERT', 'delete' => 'DELETE'] as $name => $event) {
            $table = 'INSERT' === $event ? 'NEW' : 'OLD';
            $this->addSql(sprintf('CREATE TRIGGER message_label_binned_%s AFTER %s ON message_label REFERENCING %s TABLE AS changed FOR EACH STATEMENT EXECUTE FUNCTION plmail_message_label_binned()', $name, $event, $table));
            $this->addSql(sprintf('CREATE TRIGGER thread_label_binned_%s AFTER %s ON thread_label REFERENCING %s TABLE AS changed FOR EACH STATEMENT EXECUTE FUNCTION plmail_thread_label_binned()', $name, $event, $table));
        }
        $this->addSql('CREATE TRIGGER message_binned_insert AFTER INSERT ON message FOR EACH ROW WHEN (NEW.thread_id IS NOT NULL) EXECUTE FUNCTION plmail_message_binned()');
        $this->addSql('CREATE TRIGGER message_binned_move AFTER UPDATE OF thread_id ON message FOR EACH ROW WHEN (OLD.thread_id IS DISTINCT FROM NEW.thread_id) EXECUTE FUNCTION plmail_message_binned()');
        $this->addSql('CREATE TRIGGER message_binned_delete AFTER DELETE ON message REFERENCING OLD TABLE AS gone FOR EACH STATEMENT EXECUTE FUNCTION plmail_message_binned_deleted()');

        $this->addSql('DROP FUNCTION IF EXISTS plmail_fold_mail_count()');
        $this->addSql('DROP VIEW IF EXISTS mail_count_now');
        $this->addSql('DROP TABLE IF EXISTS mail_count_delta');
    }
}
