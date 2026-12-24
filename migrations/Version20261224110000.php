<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gives back the subject a reply written here took from its conversation
 * (#1223).
 *
 * A reply draft's first save renamed the conversation it answered: the guard
 * meant to rename only a thread holding nothing but the draft read
 * `messageCount`, which DraftPersister recounted only afterwards, so it still
 * said one. Every conversation answered from plMail has been listed under the
 * reply's "Re: …" since, and the list could not show the subject it started
 * with. MessageThreader asks the thread's messages now; this repairs the rows
 * already renamed.
 *
 * Narrow on purpose, because a thread's subject is not recomputed anywhere and
 * a wrong guess here would stick. Only a subject that is the first message's
 * own with reply or forward prefixes in front is put back, and only where that
 * first message (by date, drafts left out) carries no prefix itself: a
 * conversation that really began with "Re:" — the first mail of it synced here
 * was a reply — keeps the subject it was created with. The prefixes are
 * MessageThreader::REPLY_PREFIX_PATTERN's, with its `?` written `{0,1}` so the
 * statement holds no character Doctrine could take for a parameter.
 *
 * No down(): the subjects this replaces were never the conversation's.
 */
final class Version20261224110000 extends AbstractMigration
{
    private const string PREFIX = '^\s*((re|fwd|fw|aw|wg|antw|sv|vs|res|rif|tr|doorst)\s*(\[\d+\]){0,1}\s*:\s*)+';

    public function getDescription(): string
    {
        return 'Give conversations renamed by a reply draft their own subject back';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(sprintf(<<<'SQL'
            UPDATE message_thread t
            SET subject = f.subject
            FROM (
                SELECT DISTINCT ON (m.thread_id) m.thread_id, m.subject
                FROM message m
                WHERE m.thread_id IS NOT NULL
                  AND NOT jsonb_exists(m.flags::jsonb, '\Draft')
                ORDER BY m.thread_id, COALESCE(m.received_at, m.sent_at, m.created_at), m.id
            ) f
            WHERE f.thread_id = t.id
              AND f.subject IS NOT NULL
              AND t.subject IS DISTINCT FROM f.subject
              AND t.subject ~* '%1$s'
              AND f.subject !~* '%1$s'
              AND lower(trim(regexp_replace(t.subject, '%1$s', '', 'i'))) = lower(trim(f.subject))
            SQL, self::PREFIX));
    }

    public function down(Schema $schema): void
    {
    }
}
