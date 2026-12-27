<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The recurring jobs that keep a deployment healthy.
 *
 * Consumed by `messenger:consume scheduler_default` — see the scheduler
 * service in compose. Nothing runs these otherwise: without that worker the
 * commands below simply never fire, which is the state this project was in
 * before, with logs and orphaned blobs growing without bound.
 *
 * Stateful, so a worker that was down over a scheduled run catches up when it
 * comes back rather than silently skipping the day. Only the last missed run
 * is replayed — these are all idempotent sweeps, so running yesterday's
 * backlog five times over would be pure waste.
 *
 * Times are spread across the small hours rather than stacked on midnight:
 * they share a single worker, and a long prune should not hold up a sync.
 */
#[AsSchedule]
final class MaintenanceSchedule implements ScheduleProviderInterface
{
    public function __construct(
        private readonly CacheInterface $cache,
    ) {
    }

    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(
                // Neither Gmail push nor Graph subscriptions guarantee
                // delivery, and IDLE connections drop. Polling is the backstop
                // that notices what the push paths missed.
                //
                // Every minute, but each account only when its own interval
                // has run out (Account::$syncIntervalMinutes, #202): a tick
                // with nothing due is one query and no dispatch.
                RecurringMessage::cron('* * * * *', new RunCommandMessage('app:mail:sync --due')),

                // Gmail watches last 7 days, Graph subscriptions ~3. Daily
                // renewal with the command's own thresholds leaves ample
                // headroom; --repair also re-registers accounts whose push has
                // gone degraded.
                RecurringMessage::cron('0 4 * * *', new RunCommandMessage('app:push:renew --repair')),

                // Snooze is only a snooze if something brings the thread
                // back. Every minute, because a minute is the unit people
                // pick a wake time in, and the sweep costs one indexed query
                // when nothing is due — which is almost always.
                RecurringMessage::cron('* * * * *', new RunCommandMessage('app:mail:wake-snoozed')),

                // Pins that ran out (#654). The lists already stop showing them
                // at the top when they end; this tells JMAP clients. Every
                // fifteen minutes: pins are set in days, and an app hearing a
                // few minutes late costs nothing.
                RecurringMessage::cron('*/15 * * * *', new RunCommandMessage('app:mail:unpin-ended')),

                // The counter journal into the counters (#1309). The badges
                // add up the journal as well, so this is not what makes them
                // right; every minute keeps the journal a minute long, which
                // is what keeps adding it up cheap during an import.
                RecurringMessage::cron('* * * * *', new RunCommandMessage('app:mail:fold-counts')),

                // The search index rebuild after an update that changed how
                // search_vector is built (#477): a twenty-second pass, newest
                // mail first, until no message is waiting. Then one probe of an
                // empty partial index. See IndexPendingSearchCommand.
                RecurringMessage::cron('* * * * *', new RunCommandMessage('app:search:index-pending')),

                // The backstop for mail held out of the tabs for the assistant.
                // Two things release it sooner and both live on the live
                // worker; this is what releases it if that worker is not
                // there. Every minute for the same reason as the line above:
                // one indexed query that finds nothing, almost always, and the
                // one time it finds something a minute is already too long.
                RecurringMessage::cron('* * * * *', new RunCommandMessage('app:mail:release-held')),

                // Polling is the mechanism for CalDAV and the backstop for the
                // other two. Two of the three providers DO offer push and this
                // comment used to say none did: Google Calendar has watch
                // channels on events (a plain webhook, not the Pub/Sub path
                // Gmail uses) and Graph has subscriptions on a calendar's
                // events, which is the same mechanism GraphSubscriptionManager
                // already runs for mail. Both need a publicly reachable HTTPS
                // callback, which a self-hosted install cannot be assumed to
                // have, so neither can replace this sweep — they only make it
                // arrive late rather than first.
                //
                // Offset off the quarter hour so it does not stack on the mail
                // sweep above; they share one worker, and a full calendar read
                // should not hold up mail.
                RecurringMessage::cron('7-59/15 * * * *', new RunCommandMessage('app:calendar:sync --stale')),

                // Task lists keep their own tokens, and so their own sweep. Off
                // the calendar's minute, as that one is off the mail's: they
                // share a worker, and a full read should not wait behind another.
                RecurringMessage::cron('13-59/15 * * * *', new RunCommandMessage('app:tasks:sync --stale')),

                // The same polling for CardDAV address books, which have no
                // push mechanism at all. Offset again, off both sweeps above,
                // for the same shared-worker reason.
                RecurringMessage::cron('11-59/15 * * * *', new RunCommandMessage('app:contacts:sync --stale')),

                // What makes the two providers above actually push. Hourly
                // rather than daily like app:push:renew, and not because
                // anything expires that fast — a Google channel lasts a week
                // and a Graph calendar subscription just under three days.
                // Subscribing to a calendar now tries to open a channel there
                // and then, so this is the retry rather than the only way in.
                // The two are not redundant: registration fails for deployment
                // reasons (no public HTTPS address yet, a Cloud project whose
                // domain verification is pending) that have nothing to do with
                // the click that connected the calendar, and a subscribe that
                // failed for one of those must not leave the calendar polling
                // forever. Hourly means such an install starts pushing within
                // the hour of being fixed; daily means tomorrow. It costs
                // nothing when there is nothing to do — an install with no
                // public address stops before its first HTTP request, and a
                // live channel is a column read.
                RecurringMessage::cron('20 * * * *', new RunCommandMessage('app:calendar:push')),

                // An alert is only an alert if something fires it. Every
                // minute, for the same reason app:mail:wake-snoozed is: a
                // minute is the unit people set a reminder in, and the interval
                // is the bound on how late one can be — at five minutes a "five
                // minutes before" alert could arrive after the meeting started.
                // Cheap when nothing is due: the candidate query is bounded on
                // starts_at and asks for a jsonb key most events do not have.
                RecurringMessage::cron('* * * * *', new RunCommandMessage('app:calendar:alerts')),

                // The same bound on lateness, for the same one indexed query.
                RecurringMessage::cron('* * * * *', new RunCommandMessage('app:tasks:alerts')),

                // The sweep two docblocks already claimed was running. An
                // event's occurrences are drawn when it is saved and the window
                // never moved afterwards, so a weekly standup created today ran
                // out of dates in two years and took its reminders with it —
                // silently, because the event still exists and still says it
                // repeats. Nightly is ample for a window measured in years, and
                // re-drawing is idempotent, so a missed night costs nothing.
                RecurringMessage::cron('50 3 * * *', new RunCommandMessage('app:calendar:materialise')),

                // Demo instances only — the command returns immediately
                // anywhere else. Every ten minutes rather than nightly because
                // what accumulates here is one user, one account and ten
                // threads per person who followed the link, and a demo that is
                // being talked about somewhere gets a lot of them in an hour.
                RecurringMessage::cron('*/10 * * * *', new RunCommandMessage('app:demo:reap')),

                // A worker killed mid-bulk-action leaves its job row in
                // `running` forever, and nothing else will ever touch it — the
                // only code that writes it is the handler that died. Three
                // "Marking as read" jobs sat in one user's indicator at partial
                // progress for weeks because of it.
                //
                // Every five minutes, which is the same order as the five
                // minutes a failure then stays on screen: the point is that the
                // user is told once, reasonably soon, rather than left with a
                // progress bar that never moves again. The sweep costs one
                // indexed query when there is nothing stranded, which is every
                // run on a healthy install.
                RecurringMessage::cron('*/5 * * * *', new RunCommandMessage('app:jobs:reap')),

                // Log entries, push deliveries and dead heartbeats.
                RecurringMessage::cron('30 4 * * *', new RunCommandMessage('app:monitoring:prune')),

                // The backstop for semantic search's index. Mail is no longer
                // embedded as it arrives — that spent a round trip to the model
                // host on every message ever received, to answer a question
                // almost nobody asks, since mail you might search for is rarely
                // mail you read ten minutes ago. Indexing happens instead in the
                // warm window after somebody searches, and here.
                //
                // Once a day, because that is what "as a backup" means and
                // because the daytime trigger does the useful half. Bounded per
                // mailbox: see the command, which explains at length why an
                // unbounded version of it would be EmbeddingBackfill with no
                // pause button. Twenty past three, in the gap before the
                // calendar re-draw at 03:50 — they share one worker, and this
                // one only dispatches.
                RecurringMessage::cron('20 3 * * *', new RunCommandMessage('app:ai:index-new-mail')),

                // Old mail, asked about by the assistant after an import rather
                // than during it — see ClassificationCatchUp. Often and small,
                // unlike the line above: the command posts nothing while its
                // queue still holds the last pass, so this is how soon an empty
                // queue is noticed and not how hard the host is pushed. Offset
                // from the quarter-hour mail sync so the two do not start
                // together.
                RecurringMessage::cron('5-59/15 * * * *', new RunCommandMessage('app:ai:classify-backlog')),

                // Counts and durations of model calls. Its own line rather than
                // a fourth window on app:monitoring:prune above, because it is
                // the retention of a FEATURE rather than of the deployment: the
                // table is empty on installations that never switched the AI
                // on, and fills a hundred thousand rows in an afternoon during
                // a backfill. Ten past five, after the monitoring sweep and
                // before the weekly blob walk — they share one worker, and
                // stacking two DELETEs on the same minute buys nothing.
                RecurringMessage::cron('10 5 * * *', new RunCommandMessage('app:ai:prune-metrics')),

                // The JMAP change log, which every sync appends to and nothing
                // else ever removed. Sixty days: a client away longer than that
                // is told to resync. Twenty past five, clear of the prunes on
                // either side of it on the same worker.
                RecurringMessage::cron('20 5 * * *', new RunCommandMessage('app:jmap:prune-changes')),

                // Shared mailboxes' activity logs (#1010), kept a year.
                // Half past five, after the JMAP prune on the same worker.
                RecurringMessage::cron('30 5 * * *', new RunCommandMessage('app:mailbox:prune-activity')),

                // One-time repairs this installation has not run yet — see
                // UpgradeTaskInterface, which carries the reasoning for why
                // they are neither migrations nor entrypoint work.
                //
                // EVERY TEN MINUTES for something that is, by definition,
                // finished after it has run once. That is not a contradiction:
                // what runs every ten minutes is the QUESTION, and the question
                // is one indexed lookup per registered task against a table
                // with single-digit rows in it. What it guards is the interval
                // between an update landing and the repair happening — a
                // nightly slot would leave somebody who updated at eight in the
                // evening looking at damaged mail until morning, for no saving
                // worth having.
                //
                // Permanent, unlike the tasks it runs. Individual tasks are
                // deleted once every install has plausibly seen them; this line
                // is the mechanism and stays.
                RecurringMessage::cron('*/10 * * * *', new RunCommandMessage('app:upgrade:run')),

                // Whether the update channel has a newer build (Admin →
                // Updates). Hourly, at an odd minute: the registry and GitHub's
                // unauthenticated API are shared with everybody else's
                // installations, and on the hour is when everything else asks.
                // One check is a handful of small requests; each new build is
                // announced once, however often it is found.
                RecurringMessage::cron('37 * * * *', new RunCommandMessage('app:updates:check')),

                // Sender pictures (#639): re-ask about stale answers, forget
                // senders gone quiet, delete files nothing names. Daily, at
                // twenty to five, clear of the push renewal and the prunes. A
                // run with lookups off still prunes; see the command.
                RecurringMessage::cron('40 4 * * *', new RunCommandMessage('app:sender-pictures:refresh')),

                // Expired JMAP uploads and files orphaned by deleted rows.
                // Weekly: it walks three directory trees, and a week of
                // orphans is a rounding error on disk.
                RecurringMessage::cron('0 5 * * 0', new RunCommandMessage('app:prune:blobs')),
            );
    }
}
