<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tabs become rows with a description, and Primary becomes one of them.
 *
 * WHY. The assistant could only answer with the five Gmail words, so a reader's
 * own tab stayed empty and the prompt had to be one large text describing every
 * tab at once. A tab now carries the description that decides what belongs in
 * it, and the prompt is built from those.
 *
 * WHAT MIGRATES. Every reader gets Primary plus the five Gmail tabs as rows.
 * A reader's existing tab whose NAME matches one of them (case-insensitively)
 * is adopted — given the provider key and the default description — rather than
 * duplicated, so a reader who already made a tab called "Updates" keeps that
 * row and its mail.
 *
 * WHAT DOES NOT. message.category stays the enum it was: it is the provider
 * label and the header cascade's answer, and it is where Gmail's own sorting
 * lands. The assistant's answer gets a column of its own
 * (message.ai_category_tab_id) so a filter or a drag still outranks it, and the
 * thread resolution prefers the filter's row to the assistant's.
 *
 * Existing mail is untouched: nothing points at a tab until something writes
 * one, and every category value already on a row keeps its meaning.
 */
final class Version20261206223000 extends AbstractMigration
{
    /**
     * key => [name, description]. The names are 'tabs.<key>'-translated in the
     * UI, so storing the English here is not a display string — the description
     * is the shipped text the reader can edit.
     *
     * A COPY, and deliberately: a migration is a record of the day it ran, so
     * it must not read today's list (App\Domain\Enum\Mail\DefaultTab) and go
     * on seeding tomorrow's tabs into a database that then ran the next
     * migration. Readers created after this one are seeded from that enum.
     */
    private const array DEFAULTS = [
        'primary'    => ['Primary', 'A message one person wrote to this reader and would notice a reply to. Everything that matches no other tab.'],
        'social'     => ['Social', 'A social network: follows, likes, mentions, new posts.'],
        'promotions' => ['Promotions', 'Bulk mail that is selling, offering or recommending: adverts, deals, newsletters, product news, job matches.'],
        'updates'    => ['Updates', 'A system reporting on something the reader started or owns: bookings, applications, account activation, password resets, security alerts.'],
        'forums'     => ['Forums', 'A mailing list or group, where replies reach many people.'],
    ];

    public function getDescription(): string
    {
        return 'Tabs carry a description and Primary is a tab; seed the default tabs per reader';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inbox_category ADD description TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE inbox_category ADD provider_key VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE inbox_category ADD is_primary BOOLEAN DEFAULT false NOT NULL');

        // The assistant's own answer, beside the filter's — a filter outranks
        // it, so they cannot share a column.
        $this->addSql('ALTER TABLE message ADD ai_category_tab_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE message ADD CONSTRAINT fk_message_ai_category_tab FOREIGN KEY (ai_category_tab_id) REFERENCES inbox_category (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_message_ai_category_tab ON message (ai_category_tab_id) WHERE (ai_category_tab_id IS NOT NULL)');

        // One tab set per reader, seeds included, without a per-user loop: the
        // defaults are cross-joined onto the users that have no Primary yet.
        foreach (self::DEFAULTS as $key => [$name, $description]) {
            $isPrimary = 'primary' === $key ? 'true' : 'false';

            $this->addSql(sprintf(
                <<<'SQL'
                    INSERT INTO inbox_category (usr_id, name, description, provider_key, is_primary, created_at, updated_at)
                    SELECT u.id, %s, %s, %s, %s, NOW(), NOW()
                      FROM "user" u
                     WHERE NOT EXISTS (
                           SELECT 1 FROM inbox_category c
                            WHERE c.usr_id = u.id AND c.provider_key = %s)
                       AND NOT EXISTS (
                           SELECT 1 FROM inbox_category c
                            WHERE c.usr_id = u.id AND LOWER(c.name) = LOWER(%s))
                    SQL,
                $this->q($name),
                $this->q($description),
                $this->q($key),
                $isPrimary,
                $this->q($key),
                $this->q($name),
            ));
        }

        // A tab the reader already made under one of those names IS that tab:
        // give it the key rather than leaving two Updates and a duplicate prompt
        // line for each.
        foreach (self::DEFAULTS as $key => [$name, $description]) {
            $this->addSql(sprintf(
                <<<'SQL'
                    UPDATE inbox_category c
                       SET provider_key = %s,
                           is_primary = %s,
                           description = COALESCE(c.description, %s),
                           updated_at = NOW()
                     WHERE c.provider_key IS NULL
                       AND LOWER(c.name) = LOWER(%s)
                       AND NOT EXISTS (
                           SELECT 1 FROM inbox_category d
                            WHERE d.usr_id = c.usr_id AND d.provider_key = %s)
                    SQL,
                $this->q($key),
                'primary' === $key ? 'true' : 'false',
                $this->q($description),
                $this->q($name),
                $this->q($key),
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_message_ai_category_tab');
        $this->addSql('ALTER TABLE message DROP CONSTRAINT IF EXISTS fk_message_ai_category_tab');
        $this->addSql('ALTER TABLE message DROP COLUMN IF EXISTS ai_category_tab_id');

        // The seeded rows go with the columns: a tab that only existed because
        // this migration made it has nothing left to be. ALL of them, not only
        // Primary — the other five would stay as ordinary tabs on the older
        // build, which draws the five from its enum, so the reader would see
        // each of them twice: once as a category and once as a tab of their own.
        //
        // That includes a reader's own row this migration ADOPTED (an
        // "Updates" they had made before it ran). user_category_id is ON
        // DELETE SET NULL, so the mail filed there falls back to the tab its
        // category names rather than to no tab. Left in place it would be
        // drawn twice.
        $this->addSql('DELETE FROM inbox_category WHERE provider_key IS NOT NULL');

        $this->addSql('ALTER TABLE inbox_category DROP COLUMN IF EXISTS is_primary');
        $this->addSql('ALTER TABLE inbox_category DROP COLUMN IF EXISTS provider_key');
        $this->addSql('ALTER TABLE inbox_category DROP COLUMN IF EXISTS description');
    }

    private function q(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
