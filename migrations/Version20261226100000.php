<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tells a time in UTC from a time with no zone (#1133).
 *
 * Both were stored with a null time_zone. Null means floating now, and an
 * event holding a floating time names the clock it was put on in the new
 * floating_zone, so the rows there are have to be sorted into the two.
 *
 * What came from a server, a file or a mail was converted to UTC, so it is
 * labelled that and stays exactly where it is drawn today. Most of it was in
 * UTC to begin with. The few that were floating cannot be told from the rest
 * by the row, so the calendars holding any are read again in full, and the
 * new reader sorts them: the etag goes as well, because an unchanged one would
 * skip the event. Only a row that owes the server nothing loses its etag.
 *
 * What an app wrote here without a zone is floating, and FloatingEventUpgradeTask
 * places it: that takes the install's default zone, which no SQL can know.
 *
 * Every relabelled event goes in the change log, so that the apps, which drew
 * these at their UTC digits, fetch them again.
 */
final class Version20261226100000 extends AbstractMigration
{
    private const string RELABELLED = "time_zone IS NULL AND is_all_day = false AND source <> 'manual'";

    public function getDescription(): string
    {
        return 'Add calendar_event.floating_zone and label the events that are in UTC';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE calendar_event ADD floating_zone VARCHAR(64) DEFAULT NULL');

        $this->addSql(sprintf(<<<'SQL'
            INSERT INTO calendar_change_log (user_id, calendar_id, event_id, event_uid, change_kind, created_at, updated_at)
            SELECT usr_id, calendar_id, id, uid, 'updated', NOW() AT TIME ZONE 'UTC', NOW() AT TIME ZONE 'UTC'
            FROM calendar_event WHERE %s ORDER BY id
            SQL, self::RELABELLED));

        $this->addSql(sprintf(<<<'SQL'
            UPDATE calendar SET sync_token = NULL
            WHERE id IN (SELECT calendar_id FROM calendar_event WHERE source = 'remoteSync' AND %s)
            SQL, self::RELABELLED));

        $this->addSql(sprintf(<<<'SQL'
            UPDATE calendar_event
            SET time_zone   = 'UTC',
                jscalendar  = jsonb_set(jscalendar, '{timeZone}', '"UTC"'),
                remote_etag = CASE WHEN source = 'remoteSync' AND sync_state = 'clean' THEN NULL ELSE remote_etag END
            WHERE %s
            SQL, self::RELABELLED));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE calendar_event DROP floating_zone');
    }
}
