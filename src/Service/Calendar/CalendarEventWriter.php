<?php

declare(strict_types=1);

namespace App\Service\Calendar;

use App\Domain\DTO\Calendar\EventAlert;
use App\Domain\Enum\Calendar\EventStatus;
use App\Domain\Enum\Calendar\SyncState;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use App\Service\Calendar\Alert\AlertReader;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one place an event is written, so the canonical JSCalendar object and the
 * columns projected from it cannot disagree.
 *
 * Without this there are two truths: a caller sets $title and forgets
 * jscalendar['title'], the calendar looks right, and the .ics export is blank.
 * Every writer — the controller now, extraction and CalDAV sync later — goes
 * through here, and re-materialises occurrences as part of the same call
 * because an event whose rows are stale is an event that is not in the view.
 *
 * Does not flush; it joins the caller's unit of work.
 */
final readonly class CalendarEventWriter
{
    /**
     * Every key toJsCalendar() decides for itself. A base object passed to
     * write() contributes everything EXCEPT these, which is what lets an edit
     * keep a property it has no field for without letting a stale copy of one
     * it does have win.
     */
    private const array DERIVED_KEYS = [
        '@type', 'uid', 'title', 'start', 'duration', 'status', 'privacy', 'timeZone',
        'showWithoutTime', 'description', 'locations', 'recurrenceRules',
        'recurrenceOverrides', 'participants', 'alerts', 'color',
    ];

    /**
     * The `$color` that means "this event has no colour of its own": it is
     * drawn in its calendar's again, and the COLOR line leaves the next PUT.
     *
     * An empty string rather than a second flag, because null is already
     * taken: it means "no opinion, keep what is stored", which is what every
     * caller without a colour field — the sync engine, an extractor, a JMAP
     * patch that does not name `color` — has to say.
     */
    public const string NO_COLOR = '';

    /** The overlay keys whose explicit [] means "none", not "not stated". */
    private const array STATED_EMPTY_CLEARS = ['alerts', 'participants', 'recurrenceOverrides'];

    public function __construct(
        private RecurrenceMaterialiser $materialiser,
        private AlertReader            $alerts,
        private EntityManagerInterface $em,
        private CalendarTimeResolver   $time,
    ) {
    }

    /**
     * @param array<string,mixed>|null $recurrenceRule    a JSCalendar RecurrenceRule, or null for a one-off
     * @param array<string,mixed>|null $jscalendarOverlay a canonical object an extractor already built. A
     *                                                    driver that read the WHOLE remote object states an
     *                                                    empty `alerts`, `participants` or
     *                                                    `recurrenceOverrides` as [] rather than leaving the
     *                                                    key out, and that clears the stored one
     * @param list<EventAlert>|null    $alerts            the alerts this write means; null keeps whatever is
     *                                                    stored, and an empty list clears them
     * @param array<string,mixed>|null $base              the stored object an edit is made to. Its keys this
     *                                                    writer does not derive — freeBusyStatus, keywords,
     *                                                    a verbatim `plmail:rrule` — are carried across, so an
     *                                                    edit with no field for them does not erase them
     * @param string|null              $color             the event's own colour (#616) as it is to be stored:
     *                                                    a CSS name, or whatever value the caller is keeping.
     *                                                    Null keeps what is stored; NO_COLOR clears it
     */
    public function write(
        CalendarEvent     $event,
        Calendar          $calendar,
        User              $user,
        string            $title,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
        ?string           $timeZone,
        bool              $isAllDay = false,
        ?string           $location = null,
        ?string           $description = null,
        EventStatus       $status = EventStatus::Confirmed,
        ?array            $recurrenceRule = null,
        ?array            $jscalendarOverlay = null,
        ?array            $alerts = null,
        ?array            $base = null,
        ?string           $color = null,
    ): CalendarEvent {
        // Before any column moves: this is the only record of where the series
        // started, and it is what its override keys are relative to.
        $previous = $event->jscalendar;

        $event->calendar = $calendar;
        $event->usr      = $user;
        $event->title    = $title;
        $event->location = $location;
        $event->status   = $status;
        $event->isAllDay = $isAllDay;
        $event->timeZone = true === $isAllDay ? null : $timeZone;
        $event->startsAt = $startsAt->setTimezone(new DateTimeZone('UTC'));
        $event->endsAt   = $endsAt->setTimezone(new DateTimeZone('UTC'));

        $event->floatingZone = true === $event->hasFloatingTime()
            ? $this->time->calendarZone($calendar)->getName()
            : null;

        $this->placeFloatingStart($event, $jscalendarOverlay);

        if ('' === $event->uid) {
            $event->uid = $this->newUid();
        }

        $event->jscalendar = $this->toJsCalendar($event, $description, $recurrenceRule, $alerts, $color);

        // Under the derived object, never over it: the keys this writer owns
        // are the ones the caller has just stated, and a base carrying the old
        // title or the old rule must not win against them.
        if (null !== $base) {
            $event->jscalendar = array_merge(
                array_diff_key($base, array_flip(self::DERIVED_KEYS)),
                $event->jscalendar,
            );
        }

        // Only a local edit moves the overrides with the series. An overlay is
        // somebody else's whole object, and its overrides are already keyed on
        // the series as THEY now have it.
        if (null === $jscalendarOverlay) {
            $this->shiftOverrides($event, $previous);
        }

        // An extractor has already built the canonical object, and it carries
        // things no parameter list should have to thread through —
        // participants, alerts, the sender's own recurrence rule. It wins,
        // with the derived version as the floor. Merged HERE rather than by
        // the caller afterwards so the event is complete before occurrences
        // are materialised from it.
        if (null !== $jscalendarOverlay) {
            $stored = $event->jscalendar;

            $event->jscalendar = array_merge($event->jscalendar, $jscalendarOverlay);
            $event->jscalendar = $this->keepAnswersAlreadyGiven($event->jscalendar, $stored);

            // An overlay that states one of these as empty is a full remote
            // object saying there are none. Without this, a key the driver left
            // out fell through to the stored value above, so an alert or an
            // exclusion removed in Google, Outlook or on a CalDAV server stayed
            // here forever. Dropped rather than stored empty, for the reason
            // toJsCalendar() gives about empty maps.
            foreach (self::STATED_EMPTY_CLEARS as $key) {
                if ([] === ($jscalendarOverlay[$key] ?? null)) {
                    unset($event->jscalendar[$key]);
                }
            }

            // The same statement for a scalar. A CalDAV resource with no COLOR
            // line is an event whose colour was taken off on the phone, and the
            // converter says so with `color: null`; a driver that knows nothing
            // about colours — Google's, Graph's, an invitation's — leaves the
            // key out, and a colour picked here survives its next pull.
            if (true === array_key_exists('color', $jscalendarOverlay) && false === is_string($jscalendarOverlay['color'])) {
                unset($event->jscalendar['color']);
            }
        }

        $this->em->persist($event);

        // Occurrences are what a view reads, so they are not optional and not
        // something a caller can forget: the event is not visible until they
        // exist, and stale ones are worse than none.
        $this->materialiser->materialise($event);

        return $event;
    }

    /**
     * File per-instance patches onto a series and redraw it.
     *
     * The other half of write(): a remote reports a moved or cancelled instance
     * separately from the series it belongs to, so there is no full object to
     * write and nothing to project onto the columns — the series' own title,
     * times and rule are unchanged, and only its recurrenceOverrides are not.
     * Going through the writer anyway is what keeps "the object and the
     * occurrences cannot disagree" true: the patches decide which instances are
     * drawn where, so they are worth nothing until the occurrences are written
     * again from them.
     *
     * $replaceExisting is the difference between the two kinds of window a
     * provider can give. A delta window names the instances that changed and
     * says nothing about the others, so its patches merge; a full read is the
     * whole truth about every series it mentions, so its patches replace — which
     * is the only way an instance that was moved back stops being drawn where it
     * used to be.
     *
     * Does not flush, like everything else here.
     *
     * @param array<string,array<string,mixed>> $patches keyed by the instance's
     *                                                   original LocalDateTime,
     *                                                   which is what
     *                                                   RecurrenceMaterialiser
     *                                                   looks them up by
     */
    public function overrideInstances(CalendarEvent $event, array $patches, bool $replaceExisting = false): void
    {
        $stored = $event->jscalendar['recurrenceOverrides'] ?? null;
        $kept   = true === $replaceExisting || false === is_array($stored) ? [] : $stored;

        $jscalendar = $event->jscalendar;
        $overrides  = array_merge($kept, $patches);

        // Removed rather than left empty: an empty map is not a fact about the
        // series, and leaving one behind would make every event that ever had an
        // override carry a key that reads as though it still does.
        if ([] === $overrides) {
            unset($jscalendar['recurrenceOverrides']);
        } else {
            $jscalendar['recurrenceOverrides'] = $overrides;
        }

        $event->jscalendar = $jscalendar;

        $this->em->persist($event);
        $this->materialiser->materialise($event);
    }

    /**
     * Give a series its own colour, or take it away, without rewriting it.
     *
     * For the editor's "this event" scope, which does not call write(): a
     * per-instance edit is a patch on the series, and a colour belongs to the
     * series — JSCalendar would let an override carry one, but neither the
     * views nor COLOR on a CalDAV override VEVENT would be read back, so the
     * picker in an editor opened on one occurrence colours them all.
     *
     * Occurrences are not re-materialised: they carry no colour, every view
     * reads it off the event (CalendarEvent::$displayColor).
     */
    public function recolor(CalendarEvent $event, string $color): void
    {
        $jscalendar = $event->jscalendar;

        if (self::NO_COLOR === $color) {
            unset($jscalendar['color']);
        } else {
            $jscalendar['color'] = $color;
        }

        $event->jscalendar = $jscalendar;
    }

    /**
     * A user edit is a decision. Recording it is what stops a later message
     * about the same booking quietly reverting what the user just fixed.
     */
    public function markUserEdited(CalendarEvent $event): void
    {
        if (true === $event->isExtracted()) {
            $event->isUserEdited = true;
        }
    }

    /**
     * This row has changed here and the remote has not been told.
     *
     * Called by whatever made the change, never by write() itself — write() is
     * also how the sync engine applies what it just *read* from the remote, and
     * marking there would make every pull queue a push of the remote's own
     * data straight back at it.
     *
     * A no-op on a calendar that mirrors nothing, so the editor and the
     * reconciler can call it unconditionally rather than each carrying its own
     * copy of the "is this synced?" question.
     */
    public function markLocallyChanged(CalendarEvent $event): void
    {
        if (null === $event->calendar || false === $event->calendar->isSynced()) {
            return;
        }

        $event->syncState = $event->syncState->afterLocalEdit();
    }

    /**
     * markLocallyChanged(), but only when the write actually changed the event.
     *
     * For the writers that are handed a whole event and cannot tell an edit
     * from an echo: a CalDAV client PUTs the event back when its reminder is
     * dismissed (Apple Calendar adds ACKNOWLEDGED to the VALARM, Thunderbird
     * X-MOZ-LASTACK), and a JMAP client may save without changing anything.
     * Neither stamp is stored, so the row comes out of the write as it went
     * in — and was still pushed. On a Google birthday that push was a write
     * Google refuses (#622), on nobody's edit: the reminder went off and the
     * calendar stopped syncing.
     *
     * $before is snapshot() of the row taken before the write.
     *
     * @param array<string,mixed> $before
     */
    public function markLocallyChangedIfChanged(CalendarEvent $event, array $before): void
    {
        if ($before == $this->snapshot($event)) {
            return;
        }

        $this->markLocallyChanged($event);
    }

    /**
     * What a push would carry, as one comparable value.
     *
     * Deliberately the whole JSCalendar object rather than a list of the
     * fields each driver sends: every difference counts, so a field no
     * comparison here thought of errs towards a push, which is what happened
     * before. Compared with ==, so key order does not count as a change.
     * `sequence` is left out: it counts versions, it is not content.
     *
     * @return array<string,mixed>
     */
    public function snapshot(CalendarEvent $event): array
    {
        return [
            'calendar'   => $event->calendar?->id,
            'title'      => $event->title,
            'startsAt'   => $event->startsAt?->getTimestamp(),
            'endsAt'     => $event->endsAt?->getTimestamp(),
            'timeZone'   => $event->timeZone,
            'isAllDay'   => $event->isAllDay,
            'location'   => $event->location,
            'status'     => $event->status,
            'privacy'    => $event->privacy,
            'jscalendar' => $event->jscalendar,
        ];
    }

    /**
     * A create that has never been at the remote, so the push is a POST rather
     * than a PUT.
     *
     * Separate from markLocallyChanged() because afterLocalEdit() cannot tell
     * the two apart from the state alone — a brand-new event is Clean, like an
     * event in step with the remote — and guessing from a null remoteId would
     * be wrong for the one case that matters: an event whose create is still
     * pending is also remoteId-less.
     */
    public function markLocallyCreated(CalendarEvent $event): void
    {
        if (null === $event->calendar || false === $event->calendar->isSynced()) {
            return;
        }

        $event->syncState = SyncState::PendingCreate;
    }

    /**
     * Delete an event that a remote also holds — the row survives until the
     * remote has been told, because the row is the only record that it is
     * there to tell.
     *
     * The occurrences go now. Every calendar view reads occurrences and none
     * reads events, so dropping them is what makes the deletion look immediate
     * without any view having to learn that PendingDelete exists. Returns
     * whether the caller still has to remove the entity itself: false means
     * this row is now the pusher's problem.
     *
     * A hand-made event on a local calendar, or one the remote never saw, is
     * not this method's business — it answers true and the caller removes it,
     * which is what the delete path did before sync existed.
     */
    public function markLocallyDeleted(CalendarEvent $event): bool
    {
        if (null === $event->calendar || false === $event->calendar->isSynced()) {
            return true;
        }

        if (null === $event->remoteId) {
            return true;
        }

        $event->syncState = SyncState::PendingDelete;

        $this->materialiser->clear($event);

        return false;
    }

    /**
     * How long something lasts, as the ISO 8601 duration JSCalendar says it
     * with.
     *
     * Public because an override's `duration` is the same fact about one
     * instance that the series' own `duration` is about the series, and
     * RecurrenceMaterialiser reads both back through the same DateInterval. A
     * second implementation beside this one would agree until the day one of
     * them learned about weeks — see EventInstanceEditor, which is the caller.
     *
     * Negative input clamps to zero: an end before its start is an input to
     * survive, and "P-1D" is not a duration any reader accepts.
     */
    public function isoDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        if (0 === $seconds) {
            return 'PT0S';
        }

        $days    = intdiv($seconds, 86400);
        $hours   = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest    = $seconds % 60;

        $duration = 'P' . (0 < $days ? $days . 'D' : '');
        $time     = (0 < $hours ? $hours . 'H' : '')
            . (0 < $minutes ? $minutes . 'M' : '')
            . (0 < $rest ? $rest . 'S' : '');

        return '' === $time ? $duration : $duration . 'T' . $time;
    }

    /**
     * An answer already recorded here is not un-answered by re-reading the mail
     * that asked the question.
     *
     * The invitation is the organiser's copy of the question, and it says
     * NEEDS-ACTION about us forever — that is what it said when it was sent.
     * Re-running extraction over stored mail is routine (a mapper improves, a
     * bug is repaired, `app:backfill events`), and without this every RSVP the
     * user had given reverted to unanswered while the organiser, who was told
     * at the time, went on knowing better than the screen.
     *
     * Only ever keeps; never invents. An incoming entry that states an actual
     * answer wins, because that is the organiser's updated attendee list coming
     * back to us and it knows about replies from people other than this user.
     *
     * @param array<string,mixed> $merged
     * @param array<string,mixed> $stored
     *
     * @return array<string,mixed>
     */
    private function keepAnswersAlreadyGiven(array $merged, array $stored): array
    {
        $incoming = $merged['participants'] ?? null;
        $previous = $stored['participants'] ?? null;

        if (false === is_array($incoming) || false === is_array($previous)) {
            return $merged;
        }

        foreach ($incoming as $key => $participant) {
            if (false === is_array($participant) || false === is_array($previous[$key] ?? null)) {
                continue;
            }

            $answered = (string) ($previous[$key]['participationStatus'] ?? '');
            $arriving = (string) ($participant['participationStatus'] ?? '');

            if ('' === $answered || 'needs-action' === $answered) {
                continue;
            }

            if ('' === $arriving || 'needs-action' === $arriving) {
                $incoming[$key]['participationStatus'] = $answered;
            }
        }

        $merged['participants'] = $incoming;

        return $merged;
    }

    /**
     * A floating event from somebody else's object, put on the calendar's clock.
     *
     * The object's `start` is the digits that were written, and a file or a
     * mail does not know which calendar it is going to, so the instants beside
     * it are only right by luck. Read here, where the calendar is known. A
     * caller without an overlay states instants it has read in a zone itself.
     *
     * @param array<string,mixed>|null $overlay
     */
    private function placeFloatingStart(CalendarEvent $event, ?array $overlay): void
    {
        $start = $overlay['start'] ?? null;

        if (false === $event->hasFloatingTime() || false === is_string($start)) {
            return;
        }

        $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $start, $event->localZone());

        if (false === $local) {
            return;
        }

        $length          = $event->endsAt->getTimestamp() - $event->startsAt->getTimestamp();
        $event->startsAt = $local->setTimezone(new DateTimeZone('UTC'));
        $event->endsAt   = $event->startsAt->modify(sprintf('%+d seconds', $length));
    }

    /**
     * @param array<string,mixed>|null $recurrenceRule
     * @param list<EventAlert>|null    $alerts
     *
     * @return array<string,mixed>
     */
    private function toJsCalendar(
        CalendarEvent $event,
        ?string       $description,
        ?array        $recurrenceRule,
        ?array        $alerts = null,
        ?string       $color = null,
    ): array {
        // JSCalendar times are LocalDateTime — no offset, no trailing Z — with
        // timeZone naming the zone they are local to (RFC 8984 §4.1.2).
        $local = $event->startsAt->setTimezone($event->localZone());

        $jscalendar = [
            '@type'    => 'Event',
            'uid'      => $event->uid,
            'title'    => (string) $event->title,
            'start'    => $local->format('Y-m-d\TH:i:s'),
            'duration' => $this->duration($event),
            'status'   => $event->status->value,
            'privacy'  => $event->privacy->value,
        ];

        if (null !== $event->timeZone) {
            $jscalendar['timeZone'] = $event->timeZone;
        }

        if (true === $event->isAllDay) {
            $jscalendar['showWithoutTime'] = true;
        }

        if (null !== $description && '' !== $description) {
            $jscalendar['description'] = $description;
        }

        if (null !== $event->location && '' !== $event->location) {
            $jscalendar['locations'] = [
                '1' => ['@type' => 'Location', 'name' => $event->location],
            ];
        }

        if (null !== $recurrenceRule) {
            $jscalendar['recurrenceRules'] = [$recurrenceRule];
        }

        // Overrides survive an edit: they are per-instance decisions the user
        // made, and rewriting the series is not a reason to lose them.
        if (true === isset($event->jscalendar['recurrenceOverrides'])) {
            $jscalendar['recurrenceOverrides'] = $event->jscalendar['recurrenceOverrides'];
        }

        // Participants survive for the same reason, and one more: they carry
        // the RSVP. This object is rebuilt from the columns, the editor has no
        // participants field, and without this line correcting the title of a
        // meeting silently un-answers an invitation that was already accepted
        // — locally only, since the organiser was told long ago.
        if (true === isset($event->jscalendar['participants'])) {
            $jscalendar['participants'] = $event->jscalendar['participants'];
        }

        // Alerts have a field in the editor, so unlike participants they are
        // not simply carried across: a caller that states them is telling this
        // event what its alerts ARE, and an empty list is the user unticking
        // every box. Null is the other case and it is the common one — every
        // extractor, every sync pull and every per-instance edit calls write()
        // without an opinion about alerts, and none of them may silently strip
        // the reminder somebody set on a meeting they then corrected the title
        // of.
        $stored = null === $alerts
            ? ($event->jscalendar['alerts'] ?? null)
            : $this->alerts->toJsCalendar($alerts);

        // An empty map is not a fact about an event, and one left behind makes
        // every event that ever had an alert read as though it still does —
        // which for a sync means a PUT that keeps re-asserting nothing. Same
        // treatment recurrenceOverrides gets in overrideInstances().
        if (true === is_array($stored) && [] !== $stored) {
            $jscalendar['alerts'] = $stored;
        }

        // The editor states it on every save; nothing else has a field for it,
        // and dropping it there would turn a phone's colour back to the
        // calendar's the first time somebody renamed the meeting here — and
        // push that to the phone.
        $colour = $color ?? ($event->jscalendar['color'] ?? null);

        if (true === is_string($colour) && self::NO_COLOR !== $colour) {
            $jscalendar['color'] = $colour;
        }

        return $jscalendar;
    }

    /**
     * Move every per-instance patch with the series.
     *
     * Overrides are keyed by the instance's ORIGINAL local start, so moving a
     * weekly 09:00 meeting to 10:00 left every key at 09:00: the rule no longer
     * visited any of them, and every instance somebody had cancelled or moved
     * came back as if nothing had happened. The keys — and a moved instance's
     * own `start` — are shifted by the same wall-clock difference the series
     * moved by, and a key that still lands on no instance (the rule itself
     * changed) is dropped rather than exported as a date nothing repeats on.
     *
     * Wall clock, not elapsed time: a 09:00 series moved to 10:00 is an hour
     * later on both sides of a daylight-saving change, and a key is a
     * LocalDateTime for exactly that reason.
     *
     * @param array<string,mixed> $previous the object as it was before this write
     */
    private function shiftOverrides(CalendarEvent $event, array $previous): void
    {
        $overrides = $event->jscalendar['recurrenceOverrides'] ?? null;
        $was       = $previous['start'] ?? null;
        $now       = $event->jscalendar['start'] ?? null;

        if (false === is_array($overrides) || [] === $overrides || false === is_string($was) || false === is_string($now)) {
            return;
        }

        $from = $this->localSeconds($was);
        $to   = $this->localSeconds($now);

        // Unreadable either side says nothing about how far the series moved,
        // and guessing would shift every override by a nonsense amount.
        $delta = null === $from || null === $to ? 0 : $to - $from;

        if (0 !== $delta) {
            $shifted = [];

            foreach ($overrides as $key => $patch) {
                if (true === is_array($patch) && true === is_string($patch['start'] ?? null)) {
                    $patch['start'] = $this->shiftLocal($patch['start'], $delta);
                }

                $shifted[$this->shiftLocal((string) $key, $delta)] = $patch;
            }

            $overrides = $shifted;
        }

        // Asked after every edit rather than only after a shift: a series whose
        // rule changed from weekly to monthly has keys no rule will visit again
        // whether or not its start moved.
        $jscalendar = $event->jscalendar;

        $jscalendar['recurrenceOverrides'] = $overrides;
        $event->jscalendar                 = $jscalendar;

        foreach ($this->materialiser->keysOffTheRule($event, array_map(strval(...), array_keys($overrides))) as $dead) {
            unset($overrides[$dead]);
        }

        if ([] === $overrides) {
            unset($jscalendar['recurrenceOverrides']);
        } else {
            $jscalendar['recurrenceOverrides'] = $overrides;
        }

        $event->jscalendar = $jscalendar;
    }

    /** A LocalDateTime as seconds on a clock with no zone, for wall-clock arithmetic. */
    private function localSeconds(string $local): ?int
    {
        try {
            return new DateTimeImmutable($local, new DateTimeZone('UTC'))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    private function shiftLocal(string $local, int $seconds): string
    {
        try {
            return new DateTimeImmutable($local, new DateTimeZone('UTC'))
                ->modify(sprintf('%+d seconds', $seconds))
                ->format('Y-m-d\TH:i:s');
        } catch (\Exception) {
            return $local;
        }
    }

    /** ISO 8601 duration, which is how JSCalendar says how long something is. */
    private function duration(CalendarEvent $event): string
    {
        return $this->isoDuration($event->endsAt->getTimestamp() - $event->startsAt->getTimestamp());
    }

    /**
     * Globally unique and ours. The domain part is a literal rather than the
     * install's hostname on purpose: a UID must not change when someone puts
     * the app behind a different name, because it is the identity every other
     * calendar matches this event on.
     *
     * Public for exactly one caller, EventCopyResolver, and for a reason worth
     * stating: putting one new meeting on three calendars is three rows that
     * MUST share a UID, and write() mints only for a row that has none — so
     * left to it, the three would get three UIDs and draw three chips. The
     * resolver mints once and stamps them, and it calls this rather than
     * spelling out a second way of making a UID, because two spellings would
     * agree until one of them learned about the domain part.
     */
    public function newUid(): string
    {
        return bin2hex(random_bytes(16)) . '@plmail';
    }
}
