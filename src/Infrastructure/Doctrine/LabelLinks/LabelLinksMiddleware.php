<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\LabelLinks;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Makes giving a message or a conversation a label it already has a no-op,
 * rather than a failed write (#1097).
 *
 * Doctrine writes a many-to-many collection as the difference between the list
 * it loaded and the list it holds now, one INSERT per label added. That
 * difference is only as fresh as the load, and labels are written by several
 * processes at once: a Gmail re-read on one ingest worker, the IMAP side of a
 * Gmailified account on another, the user labelling the same mail in the web
 * app or over JMAP. When another process gives a message a label between this
 * one loading the message and flushing it, both add the same label, and the
 * second insert hits message_label's primary key. On prod that failed a whole
 * Gmail batch, and its flush closed the entity manager. A batch of one that
 * fails like that is written off as Unstorable by
 * SyncGmailMessageBatchHandler::refused().
 *
 * The two writers do not disagree, though. Both want the same row, and the row
 * is there. So the insert Doctrine generates for these two join tables gets
 * `ON CONFLICT DO NOTHING`, the clause the raw-SQL writers of the same tables
 * (LabelRepository, MessageBulkSeedRepository) already carry.
 *
 * ## Why not lock the message
 *
 * #1097 first proposed `SELECT … FOR UPDATE` on the message before applying a
 * provider's labels. Every path that writes labels would need that lock and a
 * transaction that lasts until its flush. That is the Gmail re-read, Graph's
 * folders and categories, IMAP copies, the JMAP client sync, every user action,
 * and the conversation's thread_label as well. A path that forgot it would
 * fail as before. The lock would also hold rows for the whole of a Gmail
 * batch, whose writes are flushed together at its end. One rule here covers
 * every writer, the ones not written yet included.
 *
 * Nothing is lost by not locking. Doctrine writes only the labels a pass added
 * and removed, never the whole list, so two passes over the same message
 * combine. The one thing a stale list decides wrongly is a label another
 * process added a moment before: a provider re-read that says it should not
 * be there does not take it off, because it never saw it. Those two writes
 * happened together, and the next re-read settles it.
 *
 * ## Why only these two tables
 *
 * The rewrite is an exact string match on the statement
 * ManyToManyPersister::getInsertRowSQL() builds, so an entity insert, or any
 * SQL anyone writes by hand, is never touched. The other join tables
 * (booking_page_calendar, calendar_share_link_calendar) are written by one
 * person editing one form, and a duplicate there would still be an error
 * worth seeing.
 *
 * At the driver, beside TimingMiddleware, because that is the one place every
 * statement passes through.
 */
#[AsMiddleware]
final readonly class LabelLinksMiddleware implements Middleware
{
    /**
     * The statements ManyToManyPersister builds for these tables, exactly:
     * owning-side join columns first, then the inverse side.
     *
     * @var array<string, true>
     */
    private const array INSERTS = [
        'INSERT INTO message_label (message_id, label_id) VALUES (?, ?)'       => true,
        'INSERT INTO thread_label (message_thread_id, label_id) VALUES (?, ?)' => true,
    ];

    public function wrap(Driver $driver): Driver
    {
        return new LabelLinksDriver($driver);
    }

    /**
     * The statement to send in place of $sql. Anything that is not one of the
     * inserts above is returned unchanged.
     */
    public static function rewrite(string $sql): string
    {
        if (false === isset(self::INSERTS[$sql])) {
            return $sql;
        }

        return $sql . ' ON CONFLICT DO NOTHING';
    }
}
