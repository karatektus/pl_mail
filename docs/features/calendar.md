# Calendar

plMail keeps a calendar beside the mail rather than in a separate application, because most of
what ends up on a calendar arrives as mail in the first place. This page covers the calendar
itself: the four views, the two shapes it takes on screen, and everything the event editor can
do. Invitations and events read out of messages are in
[Invitations and events from mail](calendar-invitations.md); reminders are in
[Reminders](calendar-alerts.md); mirroring somebody else's calendar is in
[Connected calendars](calendar-sync.md).

![The calendar](../screenshots/calendar.png)

## The two shapes

The calendar is one feature rendered two ways, and which one you get depends on where you opened
it from rather than on any setting.

**A pane in your workspace.** The calendar is one of the panes you arrange beside the mail — next
to the list, above or below it, or on its own at full width (see [Workspaces](workspaces.md)). Add
it from any pane's **⋯** menu (**Split right** or **Split below**, then **Calendar**), or in edit
mode. Drag the gap beside it to resize it; each device remembers its own sizes. A new account
starts with the calendar beside the mail.

Choosing **7 days** or **Month** in the pane widens it to fit seven columns, taking the room from
the panes beside it; a calendar you dragged wider than that keeps its width, and going back to
**Day** does not narrow it again.

Below 1024px wide the panes of a workspace take turns: the tabs above them switch between the mail
list, the calendar and the rest.

**Its own page.** `/calendar` replaces the mail view entirely. This is what a phone gets, and what
anyone gets who navigates there directly or follows a link.

## The four views

Day, 7 days, Month and Agenda. A view is part of the URL — `/calendar/week/2026-08-05` — rather than
something the browser remembers, which means every view of every date is bookmarkable, the browser's
back button does the obvious thing, and the range behind it stays one indexed query.

| View | What it covers |
|---|---|
| **Day** | The one day. |
| **7 days** | The seven days from today — or from the day you moved to. Today comes first, because the days of this week that are already over are the least useful thing to spend columns on. The address still says `week`. |
| **Month** | Six weeks, starting on the Monday of the week the 1st falls in — so the days spilling in from the neighbouring months are shown, as a month grid always does. |
| **Agenda** | A rolling list of the next 30 days, skipping the empty time between entries. |

The toolbar above the grid holds **Previous**, **Today** and **Next**, the date or range you are
looking at, the view switcher, and a **New event** button. Previous and Next step by a month in
month view, by seven days in the 7-day view, and by a day everywhere else — agenda included, because it
is a rolling list rather than a page.

**On a narrow screen the toolbar tightens rather than scrolling.** Below about 590 pixels the view
switcher shows icons, and the date takes a short form: the month without its year while it is this
year's (**October**), a week as **Oct 20–26**, a day as **Oct 20**. On the narrowest phones **Today**
becomes today's date in a small box.

The full page opens on **7 days**. The calendar pane opens on **Agenda** — it is usually a share of
a row, and a month grid in a narrow pane is a lot of empty cells. The pane still offers all four views,
as icons rather than words, because the version that dropped the switcher entirely left the pane
able to show nothing but its agenda.

**In month view an entry is its title first**, on up to two lines, and under it the time it runs
and where: **Quartalsplanung Q4**, then **10:00–11:00 · Raum Elbe**. In a narrower day the end time
and the place go, and the title gets a third line in a smaller size; long words are hyphenated in
the language plMail is set to. An invitation you have not answered yet has a dashed bar, so the
week's open invitations can be seen at a glance.

A cell draws as many of its day's entries as fit and fades the last one where it runs
out, rather than counting them. It used to say **N more**, and the count could not be right: a cell's
height is the window's divided by six and an entry is one line or two depending on whether it has a
time, so the number was always a guess about a box nobody had measured. **The date is a link** — it
opens that day, which is where the rest of them are.

**Resting the pointer on a day floats that whole day out.** The cell becomes a small panel, wide
enough for the full titles and long enough for every entry. Nothing in it moves as it opens — it
grows right and down from exactly where the list already was — so the entry you were looking at is
still under the pointer. On a touch screen, which has no pointer to rest, **the first tap on a day
opens it** and does nothing else; the entries in it open on the next tap.

**Where a cell is too narrow for words it stops using them, and the day is listed under the
month instead.** Seven columns of a phone are about fifty pixels each, which is not a width a title
or even a time can finish in, so there an entry is drawn as a bar in its calendar's colour — how
many, and which calendars, at a glance — and the grid shrinks to make room for a list of one day
underneath, written out the way the agenda writes it. It starts on today; **tapping any day, bars
included, lists that day instead**. The list has its own **+**, which opens a new event on that day,
and the toolbar's **New event** adds to that day too.

The agenda groups its entries under a heading per day, which stays at the top of the list while that
day's events are on screen. The start and end time — or **All day** — sit in a lane of their own down
the left, so the titles line up down the list rather than starting wherever the time happened to
end.

### The time grid

Day and 7 days are drawn as a time grid: hours down the left, and every event drawn where it actually
starts and as long as it actually lasts. Overlapping events are placed in lanes, so three things
happening at once are three narrower blocks side by side, and the lane count holds steady across an
unbroken run of overlaps rather than changing block by block.

**The calendar pane draws the same grid the page does.** It used to keep an older column list instead,
on the reasoning that seven positioned columns need roughly a screen's width — true of a narrow pane,
and no longer the right conclusion, because the pane's width is yours: drag the gap beside it as wide
as you like, or put it at full width from its **⋯** menu. A pane that quietly
drew a *different* calendar was the worse answer, since widening it to see the timeline gave you the
list anyway.

**A narrow week pans rather than squeezing.** Seven columns used to divide whatever width there was,
so a phone or a narrow pane gave each of them about fifty pixels and a block showed its colour and
little else. A column has a floor now: below the width where seven of them fit, the grid slides
sideways under a hour gutter that stays put, a day at a time, and four days are legible where none
were. **Day** is still one click away in the toolbar and still a single full-width column — a choice
now rather than the only way to read a narrow week.

**A block writes its time on one line and its title under it**, with the calendar's colour as a bar
down the left, so a narrow column shows a whole title where it used to show four characters of one.
Where a title still cannot finish — the all-day band above the grid is one line tall by definition —
resting the pointer on it widens it to whatever it had to say, over its neighbours, and puts it back
when you leave.

Month and Agenda have no time axis in either shape. A month cell is a couple of square centimetres
and has no room to say where in the day anything is; an agenda's whole value is that it skips the
empty time, which is exactly the axis a grid would draw.

**The red current-time line moves with the clock**, once a minute, and when the date changes the
view draws itself again — the line, the tint on today and the circle on today's date in the month
all move to the new day — so a calendar left open beside the mail stays true.

**The grid is drawn on your clock.** The hours down the side, where the red current-time line sits,
and the time a new event is proposed at when you double-click empty space all follow the timezone in
**Settings → General → Language & region**. That is the same zone every other timestamp in the app is read against,
and the header clock, so the two always agree. Every event shows at the moment it actually happens
for you: a 15:00 meeting in a Tokyo calendar, read in Berlin, is on the 07:00 line. Change your
timezone and the calendar moves with it. Until plMail 0.4.0 the grid followed your default
calendar's own zone instead, which was a copy of yours from the day that calendar was made, so after
a change of timezone the calendar and the clock disagreed
([#343](https://github.com/karatektus/pl_mail/issues/343)).

Three things about the grid are worth knowing:

- **The all-day band is always there**, even on a week with nothing in it, so the grid does not jump
  by a row as you page through. It is deliberately not a drop target: dragging a timed event into it
  would mean "make this all-day", which is a change of kind rather than of time, and kinds are
  changed in the editor.
- **It opens scrolled to the working day** rather than to midnight, which costs one scroll to reach
  the night instead of one scroll to reach everything.
- **Double-clicking empty space creates an event there**, starting at the quarter hour under the
  pointer. A *single* click deliberately does not, and that is the whole reason it is a double: a
  single click on the background has to be told apart from the end of a drag on every release, and
  getting that wrong opens a dialog every time you finish moving a meeting. Each day heading keeps
  its own **+** button, which is the same thing for a keyboard — a double-click is not a gesture a
  keyboard has.

A seven-day week is tight below about 640 pixels — each column ends up around fifty pixels and a
block says its colour and little else. The paths a phone actually takes into the calendar avoid it:
the pane, which is what opens from the mail, keeps the agenda, and Day view is one tap away in the
toolbar and is a single full-width column.

## Creating and editing an event

**New event** in the toolbar, the **+** on a day heading, or clicking an existing event, all open the
same editor. It is a modal over whatever page you were on — the calendar page, or a mail view with
the calendar pane beside it — and saving puts you back there rather than dragging you to the
calendar. On a phone it is the whole screen, as the compose window is.

A **+** on a day opens the editor on that day at the next full hour. A day that has already gone keeps
its date: a meeting written down after it happened lands on the day it happened, not on today.

The fields are **Title**, **Starts**, **Ends**, **All day**, **Calendars**, **Repeat**, **Location**,
**Description** and **Reminders**, with **Apply to** appearing when the event repeats. An event
saved with an empty title is called *Untitled* rather than refused. An end before the start is
refused: *Those times do not work — the end has to come after the start.*

### An event's own colour

An event is drawn in its calendar's colour unless it has one of its own. The dot at the start of the
**Title** field is that colour: click it for **Calendar colour**, the colours you use most under
**Often used**, and twenty more under **All colours**. The search at the top finds a colour by name,
and a typed `#ff8800` offers the nearest named colour instead, because that is all the calendar
format can store. **Often used** is counted from your own events, phone-coloured ones included.

The colour is the event's, so phones and other calendar apps that show event colours (DAVx5 on
Android, Nextcloud) see the same one over CalDAV, and a colour set there shows up here. A colour
plMail cannot draw, such as a hex value from some other app, is kept as it is and the calendar's
colour is drawn instead. In an editor opened on one occurrence of a repeating event the colour
still applies to the whole series.

**Delete** sits beside **Save** in the same form. On an event plMail read out of a message there is
also **Not an event**, which is a different thing from deleting — see
[Invitations and events from mail](calendar-invitations.md). **Download .ics** takes the event out as
a calendar file.

### Repeating events

**Repeat** offers *Does not repeat*, *Every day*, *Every week*, *Every month* and *Every year*. More
elaborate rules — every second Tuesday, weekdays only — are not written in plMail, but they are
carried faithfully when they arrive from somewhere that can write them: an invitation, an imported
`.ics`, or a connected calendar. Saving such an event from the editor with the dropdown left alone
does not flatten it.

A repeating event is stored once, as a rule, and the individual occurrences are drawn from it. They
are written out into a bounded window around today — a year back and two years forward — with a hard
ceiling of 1000 occurrences per event, so a rule that says "every second, forever" is finite rather
than fatal. The expansion happens in the event's own time zone, so a 09:00 Berlin standup is at
09:00 Berlin in November as well as in July.

### This occurrence, or all of them

When you open an editor from an occurrence of a repeating event, the editor is opened *on that
occurrence*: the times shown are the ones that occurrence actually has, including any move it has
already had. **Apply to** then offers two answers.

**This event** changes only the occurrence you opened. Nothing happens to the series or to any other
instance — the change is filed against the series as a patch, keyed by where the rule originally put
that instance, so editing the same occurrence twice updates the patch rather than stacking a second
one beside it.

**All events** changes the series. This is the one that surprises people, so it is worth stating what
it does to the times: because the editor was showing *that occurrence's* times, the fields are read
as the change you made to that occurrence, and the same shift and the same new duration are applied
to the series. Renaming a weekly meeting from its fifth occurrence therefore renames the series and
leaves it starting where it always started; pushing that fifth occurrence half an hour later and
choosing **All events** moves every occurrence half an hour later. The alternative — reading the
fields as the series' new absolute times — would drag the whole series onto the day you happened to
be looking at.

Two limits follow from how a per-occurrence edit is stored:

- **Reminders belong to the whole event.** The editor says so where you would otherwise expect the
  scope radio to apply: a save scoped to *This event* writes the times and the title for that
  occurrence and leaves the reminders exactly as they were on the series.
- **One occurrence cannot be added to a calendar it is not on.** Ticking a new calendar under
  *This event* is refused whole, with *One occurrence cannot be added to a calendar on its own.
  Choose "All events" to put this meeting on another calendar.* There is no row for a single
  occurrence to create, so honouring it would mean inventing a series out of that one occurrence's
  times.

Deleting works the same way. **All events** removes the series; **This event** takes one occurrence
off it, leaving the series and every other instance untouched.

## Joining an online meeting

An event with a video call shows an **Online meeting** card in its details, with a **Join** button
for the service it uses (Teams, Zoom, Google Meet, Webex, GoTo Meeting, Jitsi or Nextcloud Talk).
The same button sits at the end of the event's row in *Happening soon*, for the minutes before a
call.

Invitations from Teams, Google Calendar, Zoom, Webex and GoTo Meeting append a block of text to the
description: the link, a meeting ID and passcode, dial-in numbers and help links. plMail takes that
block out of the description and shows what is in it on the card instead: the **Meeting ID** and
**Passcode** with a copy button each, up to four phone numbers (tapping one on a phone dials straight
into the call, conference ID included), and the service's help links. What the organiser wrote above
the block stays the description. The block itself is still there, word for word, under **Full
invitation text**, so a line plMail did not understand is never lost. It is recognised by its shape
and the service's name rather than its wording, so an invitation in any language works.

Nothing about the event is changed by this: the description is stored and synced exactly as it
arrived, and only drawn differently. Events synced from Google Calendar carry their Meet link and
phone numbers in their own fields, which plMail reads too; one synced before this version picks them
up the next time Google reports a change to it.

## Dragging and resizing

On the time grid, an event block can be dragged to another time or another day, and resized by its
bottom edge. Changes snap to fifteen minutes. Nothing is written while you drag — the preview is
drawn in the browser and thrown away, and the change is submitted as an ordinary form when you let
go, so the grid you end up looking at is the one the server drew. A request that fails cannot leave
a block sitting somewhere the database disagrees with.

The keyboard does the same work: focus a block, then hold **Alt** and use the arrow keys to move it,
**Alt+Shift** to change how long it lasts, **Enter** to save and **Escape** to put it back. Every
change is announced, so a screen reader hears where the block went.

A repeating event asks the same this-one-or-all question a drag would otherwise answer silently, in a
dialog, before anything is submitted. An event on a calendar that does not accept changes cannot be
dragged at all, and says so.

## One event on several calendars

The **Calendars** control in the editor is a checkbox per calendar an event can go to, ticked wherever
this meeting already is. The list is not only the ones the meeting is on, so it says two different
things at once:

- **Tick a calendar it is not on**, and a copy is written there when you save.
- **Untick one it is on**, and that copy is left alone — not deleted. The editor spells this out:
  *"untick one to leave that copy as it is — it will then differ from the others and show up as its
  own entry."*

That second one is the trap, and the reason is worth understanding. Every copy of a meeting carries
the same UID, because a UID identifies the meeting rather than the row: that is what lets an update
from the organiser, a re-imported `.ics` and a provider's own copy all find every copy of the
meeting. The calendar merges copies into a single entry only *while they agree* about the five
things you can see on it — start, end, title, all-day, and whether it has been called off. Leave one
copy behind at the old time and it no longer agrees, so it splits out and is drawn as its own entry
on its own day. That is deliberate: a merged entry that quietly picked a winner would hide a real
disagreement behind a tidier screen.

A merged entry shows the colours of every calendar it covers and says *On Work, Personal* in its
tooltip. Clicking it opens one editor, with those calendars already ticked.

A calendar that does not accept changes — a mirror of a published feed, or a shared calendar you can
only read — is listed when the meeting is on it, and otherwise after ticking **Show hidden
calendars**. It is marked *This calendar does not accept changes* and cannot be ticked. Unticking
everything is refused: *Nothing was chosen, so nothing was changed. Tick at least one calendar.*

**Delete reads the same ticks.** The copies on ticked calendars go and the rest stay exactly where
they are, read-only ones included. A ticked calendar the meeting was never on has nothing to delete
and is simply skipped.

Dragging a merged event has no checkboxes to offer, so it means what the editor means by default:
every writable copy moves.

## Managing calendars

**Settings → Calendars** is where calendars are created, renamed, recoloured, given a time zone,
hidden from the views, and nominated as the one new events land on. A calendar's time zone is the
one a new event on it is written in; it does not change where events are shown, which is always on
your own clock. It starts as **Follow plMail**, which means your own timezone whatever it is at the
moment, and the list says *Follows plMail* for such a calendar. Pick a zone instead for a calendar
that belongs somewhere else, such as one for an office in another country: a slot you double-click
then opens at the same moment written in that zone. A calendar you subscribe to from Google or a
CalDAV server keeps the zone the remote account holds for it.

plMail creates two kinds of calendar for you: one default calendar per user, and one per mail
account, which is where events found in that account's mail are filed. Neither can be deleted —
deleting one only means it is created again, and the events would go in the meantime. Calendars you
made yourself, and mirrors of remote ones, can be deleted; deleting takes every event on the
calendar with it.

Hiding a calendar hides it everywhere: the views and the *Happening soon* list read visible calendars
only, and the **editor** leaves it out of its list too. **Show hidden calendars** below that list
brings the hidden ones in, marked with a struck-through eye, together with the read-only ones, which
cannot be ticked. It only changes the list you are looking at: the calendar stays hidden, and the
next event you open starts with the short list again. A calendar the meeting is already on is always
listed, hidden or not, so the editor never leaves out where a meeting is. A save that lands somewhere
you cannot see says so and names the calendar.

### Only synced calendars

If every event should be on your server or with your provider, turn on **Only save to synced
calendars** at the foot of **Settings → Calendars**. New events then go only to calendars that sync:
plMail's own calendars are gone from the editor and from the calendar choices for imports and booking
pages, and saves from elsewhere (events found in mail, the apps, a CalDAV client) are refused there
too. It is off unless you turn it on.

- You need a synced calendar that accepts changes first. Without one, the section says what to connect.
- If your default calendar does not sync, you are asked which synced one takes its place. plMail does
  not pick one for you.
- A booking page that puts appointments on a local calendar has to be moved to a synced one first.
- Events already on local calendars stay there. You can still open, change, delete and export them,
  and the section says how many there are.

If the synced default is disconnected later, nothing falls back to a local calendar. The section and
the editor ask you to choose or connect another, and until then events found in mail are not added.
A calendar of a shared mailbox follows the setting of the mailbox's owner.

## Calendars of shared mailboxes

A shared mailbox's calendars are shared with it: the calendar plMail made for the mailbox, and any
other calendar its owner keeps on that account. They follow your access to the mailbox (see
[Shared mailboxes](mail.md#shared-mailboxes)):

| Access | What you can do |
|---|---|
| Mail: **Read** | See its events in every view, read-only: a lock on each, no dragging, no **Edit**. |
| Mail: **Organize** | Also add events to it, edit, move and delete them. |

They are listed apart from your own, under **From shared mailboxes** in **Settings → Calendars**,
each with the mailbox's name and a lock where you may only look. Showing or hiding one there is
yours alone: it changes nothing for the owner or anyone else. Renaming, recolouring and deleting
them, share links and booking pages stay with the owner.

**Happening soon** leaves them out until you choose otherwise, so a busy team calendar does not
bury your own appointments. To let one in, press the calendar-check button beside it in
**Settings → Calendars**; press it again to take it out. Like showing and hiding, that is your
choice alone, and a hidden calendar stays out of Happening soon either way. Its entries there carry
the mailbox's name, and a lock where you may only look.

An event you put on a shared mailbox's calendar belongs to the mailbox like every other event on it,
so it syncs where the mailbox syncs and stays when your access ends. It goes on that calendar alone:
the editor refuses to put it on one of your own calendars as well, because the two copies could not
be kept in step. A meeting that is on both the mailbox's calendar and your own shows as two entries.

Over CalDAV your phone sees them too, in your own calendar home beside your calendars. With
**Read** they are read-only there, and a change from the phone is refused.

Turning team features off takes them away with the mailbox. Their events are untouched.

## Things that bite

**Unticking a calendar in the editor does not remove the event from it.** It means "leave that copy
alone". The copy stays where it is, stops agreeing with the ones you did change, and appears as a
separate entry from then on. To take a meeting off a calendar, tick that calendar and press
**Delete** — the delete acts on exactly the ticked ones.

**An event saved to a hidden calendar appears in no view at all.** The editor offers hidden calendars
once **Show hidden calendars** is ticked; the day, week, month and agenda views never do. So the save
succeeds, the row exists, and the meeting is nowhere to be found until the calendar is made visible
again in **Settings → Calendars**. plMail confirms every save and names the calendar when it is one
you cannot see, but that confirmation is the only thing that will tell you.

**A copy of an event that came from mail is still an event from mail.** Putting a meeting on a
second calendar does not cut either copy off from the booking it was read out of: a later message
moving the meeting moves both. See
[Invitations and events from mail](calendar-invitations.md) for when a change you make yourself
*does* stop that.

**"All events" applies your change as a shift, not as an absolute time.** Opening the fifth
occurrence of a weekly meeting, changing the start to Thursday 14:00 and choosing **All events**
moves the entire series by that difference. If you only meant that one week, choose **This event**.

**A copy created on a second calendar starts as the plain series.** It gets no participants — pushing
an attendee list to a provider is how the provider decides to re-send the invitation to everyone on
it — and none of the per-occurrence moves the original had already accumulated. Those instances stay
where they are on the original and are drawn as their own entries until you move them on both
copies.

**The editor never opens inside the pane.** It is rendered at the top of the page instead, because
both the pane and the mail pane carry a backdrop filter, which makes them clip anything positioned
inside them. This is invisible when it works and completely broken when it does not.

**Reminders are not covered by the scope radio.** Setting one while *This event* is selected sets it
on the whole series, and there is no way to give one occurrence a reminder of its own.

**An occurrence beyond the materialised window does not exist yet.** Occurrences are written out a
year back and two years forward from when the event was last saved. A repeating event that has not
been touched in a long time can therefore run out of drawn occurrences at the far end; saving it
again rewrites them from today.

---

**Related:** [Invitations and events from mail](calendar-invitations.md) ·
[Reminders](calendar-alerts.md) · [Connected calendars](calendar-sync.md) ·
[Sharing and booking](calendar-sharing.md)

**How it works:** [The calendar model](../internals/calendar-model.md) —
the JSCalendar object behind an event, how occurrences are materialised, and how overrides are stored.
