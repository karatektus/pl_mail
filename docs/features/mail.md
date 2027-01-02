# Mail

Everything that happens between a message arriving and you being done with it: reading it,
finding it later, putting it away, and writing back.

![The plMail inbox](../screenshots/inbox.png)

## The sidebar, and what the lists mean

The left-hand rail is organised around labels rather than folders, because one label spans every
account you have connected. Clicking **Inbox** shows the inbox of all of them at once; clicking a
label you made shows everything carrying it, wherever it arrived.

| Entry | What it lists |
|---|---|
| **Inbox** | Everything still in the inbox, across every account, newest conversation first — or one row per inbox once you split your accounts between several (see [Several inboxes](#several-inboxes)) |
| **Unread** | Every unread conversation in one list, whatever it is filed under — off until you switch it on |
| **Starred** | Conversations with at least one starred message |
| **Snoozed** | Conversations waiting for their wake time |
| **Sent**, **Drafts**, **Trash** | The corresponding system label, across accounts |
| **Archive** | Conversations you archived |
| **All Mail** | Every conversation outside Spam and the bin, archived mail, sent mail and drafts included — off until you switch it on |
| **Accounts** | One row per account; clicking it opens that account's inbox |

Every system entry — **Inbox**, **Unread**, **Sent**, **Drafts**, **Snoozed**, **Archive**, **All
Mail**, **Trash**, and **Spam** where an account has a junk folder — has an eye in **Settings →
Labels**: switch one off and its row leaves the sidebar, switch it back on and it returns, both
straight away. **Unread** and **All Mail** are the ones that start off.

**Snoozed**, **Archive**, **Spam** and **Trash** wait behind a **More** row, and **Settings → General →
Layout & controls** chooses which rows those are: tick a folder there and it moves behind More, clear it and it
comes back to the sidebar proper. The **Inbox** always stays on top, and so does **All Mail**, which
is not offered. The other rows keep the sidebar's own order whichever side of More they are on, and
with nothing ticked there is no More at all. This decides where a row sits, never whether it exists —
the eye in Settings → Labels still switches one off altogether, and **Unread** and **Spam** still
wait for their label to be on and **Snoozed** for something to be snoozed, wherever you put them.
More comes back open when you are on a page inside it. The choice is remembered against your
account, is kept in a configuration backup, and shows only in the full sidebar: the narrow icon rail
has no More, so a folder tucked behind it is not in the rail.

**The sidebar's width** is yours to set: drag the edge between the sidebar and the mail, or focus
that edge with Tab and use the arrow keys; a double-click puts it back to the standard width. It goes
from 180 to 480 pixels and never squeezes the mail below a phone's width. The width is remembered
against your account and kept in a configuration backup, so it is the same on the mail, the calendar,
Settings and the admin panel, and on your other devices. For a long label that you only want to read
now and then, there is no need to widen it: when a name is cut off, the sidebar leans out over the
mail while the pointer or the keyboard focus is on it, just far enough for the longest name, and the
mail beside it does not move. It does nothing while nothing is cut off, and **Show long names on
hover** in Settings → General → Layout & controls → Sidebar switches it off. The narrow icon rail has
neither. Only the row you are on is highlighted; a parent label stays plain while one of its
children is open.

Each account in the sidebar has a dot in its [colour](accounts.md#the-account-list). With many
accounts told apart by [nickname](accounts.md#nickname) the dots stop helping, and **Account dots**
in the same place switches them off. That is the sidebar only: the triangle on message rows is
**Account corner** under [Message list](#what-a-list-row-shows), a switch of its own.

**Unread** gathers unread mail from everywhere — archived and labelled conversations included, with
no category tabs — and leaves out only what you have put away: the bin, spam and anything snoozed.
Dropping a conversation on it marks the conversation unread and leaves it where it is, which is
the quickest way to keep something for later without moving it. **Starred** takes a drop the same
way: the conversation is starred where it lies, and one that already was stays starred.

Clicking an account opens **its inbox** — the same question the top-level Inbox asks, about one
mailbox instead of all of them. Its Sent, Drafts, Spam and Trash are folder rows underneath it, one
click further; the account row is not an archive of everything the account has ever held.

**All Mail** is everything you have, in one list: what arrived, what you sent, your drafts, and
above all what you archived, which otherwise has no list to be browsed in. Only Spam and the bin
are left out. It is Gmail's All Mail, and like Gmail's it holds your own mail too. Switched on, it
is a row beside **Drafts** for all your accounts together, and a row at the top of each account's
folders for that account alone; the account row itself still opens the account's inbox. One eye in
**Settings → Labels** shows or hides both. Archiving or snoozing a conversation from All Mail
leaves it in the list, where it still belongs; moving it to Spam or the bin takes it out. A
conversation carrying several labels is listed once, and the unread filter counts the same list.
Nothing can be dropped on it — there is nothing to move into a list that already holds everything.

Under **Accounts**, expanding an account shows the labels that actually exist on it. That list is
narrower than the sidebar's own label list on purpose: the sidebar means "across every account",
and the per-account list answers "what does this mailbox actually have". Which account you left
expanded is remembered on the server rather than in the browser, so the sidebar renders already
expanded instead of blinking open after the page has drawn.

The **Labels** and **Accounts** headings fold away. Collapsing one is remembered against your account
rather than the browser, so it follows you to your phone, and it is rendered already folded rather
than opening and snapping shut a moment after the page draws. What folds is the whole section — a
wall of labels is what pushes the accounts off the bottom of a short window — though a nested label
tree still collapses on its own for anyone who nests them.

An unread badge is a link. Clicking one opens that same view with everything already read filtered
out — the inbox, **Starred**, **Archive**, **Spam**, **Snoozed**, or a label, under one account or
across all of them — so the number on the pill is the number of rows you land on. That is the point
of it being a count of conversations rather than of unread messages: a conversation holding three
unread replies is one row, and a badge you click has to say how many rows it will give you.

The same filter is in the toolbar of each of those lists, as **Show unread**, for a list whose badge
is hidden or reads zero on the tab you are on. Sent, Trash, Drafts and Spam have it too, though
there is rarely anything unread in them; **Unread** and a search do not.

While a list is narrowed it says **Unread only**, with **Show all** beside it, because a filtered
list and a genuinely quiet one look identical otherwise. Everything else about the view survives the
filter — the account it was narrowed to, the sort order, the tab — so **Show all** puts you back
where you were rather than somewhere adjacent.

**Trash** and **Drafts** are not links, and neither is the **Labels** roll-up. The first two carry a
total rather than an unread count, so there is no unread question being asked there; the roll-up
stands in for several lists at once and has no single one to open. **Unread**'s badge is part of
the row's own link: every row in that list is unread already, so the number opens the same list the
row does.

A collapsed **Labels** heading carries the unread hidden underneath it, as a count of conversations.
It is deliberately not the sum of the per-label numbers: a conversation filed under two labels would
be counted twice, and the heading would promise more than expanding it could show. **Accounts** gets
no such number, because there is no honest one to give — those counts are per account, and only the
account you have expanded is loaded.

A label with labels nested under it folds the same way, and the same rule applies: collapsed, its
number counts the conversations in it and in every label under it, each once. Open, each label shows
its own number again.

Every list pages at fifty conversations. **Newer** and **Older** in the toolbar move between pages.

### Several inboxes

One **Inbox** over every account is where everybody starts. If you would rather read work and private
mail apart, **Settings → Inbox → Account groups** makes more of them: add a group, give it a name and
an icon, and put accounts in it with **+ Add account**. Every group is an inbox row of its own in the
sidebar, in the order you drag them into, with its own unread badge, its own "new" dot and its own
tabs — the strip of a group only counts the mail of its accounts, and **Select all** in it reaches no
further. The first group is the one the plain **Inbox** address opens, and a new account goes there
unless you tick other groups when you add it. Groups are also what a [workspace](workspaces.md)
shows.

An account can be in several groups. Take it out of its last one and it goes to **Other**, the rest:
the accounts in none of your own groups. You cannot put an account in Other or rename it; putting an
account in one of your groups takes it out of Other. Other shows in the sidebar only while it holds
a switched-on account; you can change its icon and move it, but not delete it. Deleting a group of
your own moves the accounts that are in no other group to Other — no mail is deleted either way, a
group is only a way of listing it. Leave a name empty and the group is called **Inbox** in your
language.

**Unread**, **Starred**, **Snoozed** and the rest of the system rows span every account, unless a
workspace limits them to its groups, and the browser tab counts the inbox you have open. Each
account keeps its own inbox under **Accounts**. A configuration backup carries the groups and which
accounts are in each. Phone apps can read them over JMAP (`UnifiedInbox/get`); they are arranged
only here.

**Where plMail opens** is the Inbox, unless you choose another place under **Settings → Inbox →
Account groups → Open on**: one of your inboxes, **All Mail**, **Starred** or a label. That is where you
land after signing in, when you click the logo, and in the phone apps when they start. If the inbox
or label you chose is deleted or renamed, plMail opens on the Inbox until you choose again, and a
configuration backup carries the choice.

## Shared mailboxes

A mailbox your administrator, or its owner (see [Sharing your own mailbox](accounts.md#sharing-your-own-mailbox)),
shared with you is listed under **Shared mailboxes** in the sidebar,
under your own accounts. It is an inbox of its own: pressing it opens that mailbox's inbox, and its
chevron opens its folders, as on your own accounts. Its row shows how many conversations in its inbox
hold unread mail. Search finds its mail along with yours. It is not part of your unified **Inbox**
unless you put it there (see below), and never part of **Starred**, **Unread** or your folders. The
section is only there while something is shared with you.

What you may do in it depends on the access you were given (see [Mailboxes](admin.md#mailboxes)):

| Access | What you can do |
|---|---|
| Mail: **Read** | Read its lists, folders, conversations and attachments. Nothing you do changes it: opening a conversation does not mark it read. |
| Mail: **Organize** | Also archive, delete, restore, snooze, pin and star its mail, mark it read or unread, label it and move it to its folders, and undo any of that; and make, rename, recolour or delete its labels. |
| Sending: **Draft only** | Also reply to its mail and write from it, as drafts in its **Drafts**; somebody who may send sends them. |
| Sending: **On behalf** or **Send as** | Also send from it (see [Sending from a shared mailbox](#sending-from-a-shared-mailbox)), and mark its mail read or unread, even with Mail set to Read. |

A conversation in a shared mailbox says so above it — **Shared · read only** or **Shared** — and
shows only the actions you may take. Read state, stars, pins and snoozes belong to the mailbox, so
everyone who shares it sees the same.

**Report spam** stays with the mailbox's owner, except in an organisation mailbox. Its own tabs
show in your inbox once you put it in one: see [Tabs of shared mailboxes](#tabs-of-shared-mailboxes).

An **organisation mailbox** belongs to nobody (see [Organisation mailboxes](admin.md#organisation-mailboxes)).
It says *Organisation mailbox* where another names its owner. If you have **Manage** on one, the
person button beside it under **Settings → Accounts → Shared with you** opens its access list, and
you can give and take away access as an administrator can.

In an organisation mailbox, **Report spam** is there for everybody with **Organize**: it moves the
conversation to the mailbox's Spam, which every member sees. The filter that catches the sender's
next mail is offered only with **Manage**, and it is the mailbox's own filter, not yours. With
**Manage**, a broken sign-in or a sync that keeps failing is a card on your
[health page](health.md) too, with **Sign in again** where the mailbox was
connected by signing in to Google or Microsoft.

An organisation mailbox has **inbox tabs of its own**: everybody who opens it sees the same strip,
whatever their own settings say. Those with **Manage** set them with the tabs button beside it under
**Settings → Accounts → Shared with you**: whether it has tabs, how its mail is sorted, which
built-in tabs are on, their order, and the mailbox's own tabs, which its own
[filters](filters.md#a-shared-mailboxs-filters) file into. Those with **Organize** move its
conversations between its tabs; dropping one on a tab of yours files it into the mailbox's tab of
that name, and is refused when the mailbox has none. A person's mailbox that becomes an organisation
mailbox takes its tabs along: the person's tab settings, and their tabs its mail was in.

Its calendars, task lists and address books are shared with it: see
[Calendars of shared mailboxes](calendar.md#calendars-of-shared-mailboxes),
[Task lists of shared mailboxes](tasks.md#task-lists-of-shared-mailboxes) and
[Address books of shared mailboxes](contacts.md#address-books-of-shared-mailboxes).

### Labels in a shared mailbox

A shared mailbox's labels and folders are its own, not any one person's. Everybody it is shared with
sees them under the mailbox in the sidebar, and they stay when somebody's access is taken away.

Every mailbox owns its labels this way, shared or not. With the update that made it so, a label
somebody used on several of their accounts was split: each mailbox got its own by that name, with its
mail. A label that is on no mail yet stays the person's who made it. Their rules went to the
mailboxes too (see below).

With **Organize** you put its labels on its mail and take them off, use **Move to**, and make,
rename, recolour or delete its labels. With **Read** you see them and open their lists. A label of
your own can't go on a shared mailbox's mail, and the same holds for its owner: they use the
mailbox's labels there too. Your own rules and notification switches may still name one of its
labels.

### Rules in a shared mailbox

A shared mailbox's filters are its own as well. They run on its mail for everybody, and nobody's
personal filters do, its owner's included. Every mailbox has its own filters, shared or not. With
the update that made it so, a filter for one mailbox alone moved to it, and a filter for every
account was copied onto each mailbox, pointed at its labels. A mailbox added later gets its copies
when it is added.

Anybody with **Manage** finds the mailbox's filters under **Settings → Filters**, below their own, and
adds, edits, reorders, pauses, applies or deletes them there. A mailbox's filter uses its labels;
filing into an inbox tab and saving to a connection are left to the owner. A filter made while
reporting spam, with **Always move this sender to Spam** or the whole domain, is the mailbox's too. See [Filters](filters.md#a-shared-mailboxs-filters).

### Sending from a shared mailbox

With a sending right, the mailbox is in the composer's **From** list, under **Shared mailboxes**
after your own addresses. Each entry says how it sends:

- **Sends as the mailbox**: recipients see only the mailbox, under its name or the sender name you
  set for it (below).
- **Sends on behalf of the mailbox**: the mailbox is in From and you are in Sender, so most mail
  programs show "*your name* on behalf of *the mailbox*".

- **Drafts only**: you write from the mailbox, but somebody who may send from it sends what you
  wrote. Pressing **Send** keeps your draft in the mailbox's **Drafts** and says so.

Only the mailbox's addresses your access allows are listed. Replying to its mail needs at least
**Draft only** and starts from the mailbox. With only reading, you can still forward its mail, from
your own address.

Drafts belong to the mailbox: they are in its **Drafts** for everybody who shares it, and stay there
when somebody loses access. Anybody with **Draft only** or a sending right can open and change them;
sending, scheduling and undoing a send need a sending right. Somebody who sends a draft another
member wrote sends it under their own name.

The right is checked again when the mail actually goes out. A send still in its undo window, or
scheduled for later, by somebody who has lost the right to send from the mailbox — or from the
address they picked — is not sent, and the draft says **Not sent: you can no longer send from this
mailbox**. The same happens when your administrator switches team features off. When your access to
a mailbox is taken away, your open tabs drop it without a reload; a message you are writing stays
open, and sending it says why it cannot go.

### Who is on it, and who answered

In a shared mailbox the people it is shared with, and its owner, see who is on a conversation and
who answered what. None of it goes into the mail.

- While somebody has a conversation open, the others see **Alex is reading** on its row and a bar
  saying so in the conversation; while they write a reply to it, **Alex is replying**, with *Check
  before you answer too*. It goes when they close it, and on its own within half a minute when
  their browser goes quiet. You never see yourself.
- **Assign** in a conversation's toolbar gives it to one person: the owner or anybody who may send
  from the mailbox. Anybody who may send can change it or set it back to **Nobody**; the others see
  whom it is given to. The list shows the name next to the conversation, and the mailbox's
  [activity](admin.md#activity) records who gave it to whom.
- If that person no longer has access, the name turns into a warning, and the conversation says to
  give it to somebody else so it doesn't get lost. When a person is deleted, their conversations go
  back to nobody.

- A conversation whose newest mail was sent from plMail says **Answered by** and the person's first
  name in the list. In the conversation, under that mail: **Answered by Chris Weber, as the
  mailbox** or **on behalf (Sender: …)**, marked *only members see this*.
- A draft says who **started** it and who **last edited** it, if that was somebody else. In the list
  it shows as **Draft ·** and the first name of whoever started it. Drafts written before plMail
  recorded this read as started by whoever last saved them.

A mailbox that is not shared, and one whose sharing has ended, shows none of this.

### Your own settings for a shared mailbox

**Settings → Accounts → Shared with you** lists every mailbox shared with you. What you choose there
is yours alone: the owner and the other people it is shared with keep what they had.

- **Name and colour** (the pen): what your sidebar, your lists and its dots call it and paint it.
  Leave the name blank, or pick **The owner's colour**, to go back to the owner's.
- **Order**: the arrows move it up or down the **Shared mailboxes** section.
- **Inbox**: **Also in Inbox** (or another of your inboxes) lists its mail in that inbox too, with
  your own accounts, and counts it in that inbox's badge and tabs. Its rows then carry its colour, so
  you can tell them from your own mail.
- **Hide** (the eye): takes it out of your sidebar, your inboxes and your search. It is still there
  in Settings to show it again. A mailbox with a lock cannot be hidden: your administrator keeps it
  visible to you.
- **Sender name and signature** (the pen, when you may send from it): sending as the mailbox, your
  sender name is the name in From; sending on behalf, it is the name in Sender, and blank uses your
  own name. Your signature is the one the composer adds when you write from the mailbox; empty uses
  the mailbox's. A hidden mailbox is not in your From list.
- **Activity** (the clock, when you manage it): who did what in the mailbox — sending, deleting,
  moving, archiving, labels and access — kept for a year. See
  [Activity](admin.md#activity).

## Tabs

The inbox is split into the five Gmail categories — **Primary**, **Social**, **Promotions**,
**Updates** and **Forums**. For a Gmail account plMail trusts Gmail's own `CATEGORY_*` labels.
For everything else it works the category out from headers that were already stored, which is why
re-categorisation never needs a resync.

The tabs are on the top-level Inbox, and you can have them on **an account's own inbox** too (click
the account in the sidebar): **Settings → Inbox → Categories & sorting**, **Tabs on each account**. It is off
until you turn it on, and then an Outlook or any other account has them, [tabs of your
own](#tabs-of-your-own) included; off, an account's page is its whole inbox in one list. The switch
is there only while **Inbox tabs** is on, and a config backup carries it. A tab is there while it holds mail, and on an account's page it counts only that
account's mail — so a tab of yours that holds mail only in another account is not on this one. The
account page's tabs are plainer: an unread count of that account's own, but no
"new" pills, sender hints or unread tint, because those add up every account and would describe the
wrong mailbox there. Dragging a conversation onto a tab is on the top-level Inbox only.

Switching tabs replaces the entry in the browser's history rather than adding one, as Gmail does, so the browser's Back leaves the inbox instead of stepping back through the tabs you looked at. The same goes for the tabs on an account's page.

### An inbox without tabs

If you would rather have one list, switch **Inbox tabs** to **One list** under **Settings →
Categories**. The inbox then shows everything in it, newest first, and the tabs are
gone along with what belongs to them: the "new" pills, dragging a conversation onto a tab, and the
panel that explains why a message was filed where it was.

Nothing is re-filed and nothing is lost. Mail is still given a category as it arrives, so the tabs
are right the moment you switch them back on. That also means the assistant keeps reading new mail
if you have chosen it below, for tabs you are not shown — the card says so when both are true, and
choosing **Rules** stops it.

### Choosing what sorts your mail

Both of those defaults are yours to change, under **Settings → Categories**.

**Sorted by** picks what decides. **Rules** reads headers — a mailing-list header, an unsubscribe
link, a sender you have written to before — and answers the same way every time for the same
message, without asking a model anything. **The assistant** has the model read each message and
decide what it is for: better at mail that does not announce itself, and occasionally confidently
wrong. Anything the assistant has not reached yet falls back to the rules, so a tab fills in as it
works rather than being wrong until it does. The assistant option needs mail sorting switched on for
the installation *and* for you, and says so when it is not.

One thing the assistant never overrules: a sender you correspond with stays in Primary. That rule is
not a guess about the mail, it is a fact about you, and a model above it would file a colleague under
Promotions on one bad afternoon.

It has one limit, and it is there because the rule was too generous without it. Mail that is plainly
a **mailing** — it carries an unsubscribe link, a mailing-list id, or says outright that it is bulk —
is sorted as one even when you have written to the address it came from. Otherwise a single enquiry
to a shop's `info@` about a broken part pins every sale that shop ever sends into Primary, for ever.
A person you correspond with does not send you mail with an unsubscribe link in it; their marketing
platform does, from the same address.

**On Gmail accounts** decides whether any of that is allowed to disagree with Google. The default
keeps Google's categories, because they are already there and two systems sorting one mailbox is
worse than either — but if Google sorts your mail in a way you have never liked, this is the switch
that lets plMail answer for itself.

**Changing either one re-files the mail you already have.** It happens in the background — a large
mailbox takes a few minutes, so give the tabs a moment to settle — and it costs nothing outside
plMail: the category is worked out from data already stored on each message, so nothing is
re-downloaded and no model is asked anything. Conversations you moved to a tab by hand are left
exactly where you put them.

(`app:backfill category` still exists and does the same work for every mailbox at once, which is
what an administrator wants after changing the rules themselves.)

**Sort recent mail again** is a different button, and only appears when the assistant is available.
The assistant answers once per message, when it arrives, and keeps the answer — right, because the
message does not change. What changes is the question: the prompt is editable, the model is a
setting, and what plMail sends the model alongside a message changes between releases. This asks
again about your newest 100, 200 or 500 messages.

It is bounded because it costs a model call each — a few hundred is minutes on a warm host, a whole
mailbox is hours. Recent mail is where a wrong tab gets noticed anyway. Nothing asks again on its
own, and nothing should.

### Arranging the tabs

The **Tabs** card on the same page lists every tab in the order the inbox shows them. Drag one to
move it, or use the arrows beside it from a keyboard or on a phone. **Primary** is always first and
always on: it is where the inbox opens and where mail from a tab you switch off goes.

Any of the other four built-in tabs can be switched **Off**. Forums is the usual candidate — Gmail
itself rarely puts anything there. A tab that is off is not just hidden: nothing sorts into it any
more, not the rules, not Google's labels and not the assistant, and the mail that would have gone
there is in Primary. The **Details** panel says so on such a message ("it would be Forums, which you
switched off"). Switching a tab off or back on re-files the mail you already have, in the
background, the same way changing what sorts your mail does; switching it back on brings its mail
back, because the category is worked out again from what is stored on each message. A conversation
you had dragged into a tab you switch off goes back to being sorted like any other.

### Tabs of your own

The five are what plMail knows how to recognise. If you want a tab for something it cannot — parcels,
receipts, one client's mail — add it at the bottom of the **Tabs** card under **Settings →
Categories**: a name, and nothing else. It goes to the end of the strip until you move it. A tab of your own holds nothing until a [filter](filters.md#filing-into-a-tab)
whose action is **File in category** puts mail into it, and like the others it only shows in the
inbox while it holds mail. A filter files Gmail mail too: Google's categories outrank plMail's own
sorting unless you say otherwise, but a filter is something you wrote, and it outranks both.

Mail stays in your tab when the filter that put it there is changed or deleted, as a label stays on
mail when its filter goes. Dragging the conversation out, or deleting the tab, is how it leaves.

A conversation is in exactly one tab, so mail filed into yours leaves the built-in tab it would
otherwise have been in — a carrier's notice that used to sit in Promotions is in Shipping now, and
Promotions counts, shows and badges only what is left. You can also drag a conversation onto a tab
of your own, or off one onto a built-in tab, exactly as between the five; a conversation you moved
by hand stays where you put it.

The message's **Details** panel names your tab when that is where the conversation is, and says it
was filed there by one of your filters (or, after a drag, that you moved it). Renaming a tab renames
it everywhere at once. **Deleting** one puts its mail back in the tab it would otherwise be in;
nothing is deleted.

The Android app shows your tabs as the browser does — in your order, without the ones you switched
off — and moves mail between them. Other mail apps that connect over JMAP see what they always did:
the five built-in categories, with a conversation in your Shipping tab under the built-in tab it
would otherwise be in. Gmail itself knows nothing of your tabs.

### Tabs of shared mailboxes

A shared mailbox you put in one of your inboxes (see [Shared mailboxes](#shared-mailboxes)) brings
its tabs along: its mail sits in the tab its owner's filters filed it into, and that tab is on your
strip while it holds mail, after your own. A tab you have yourself by the same name is the same tab
there: your **Invoices** holds your invoices and the shared mailbox's.

Your own filters cannot file into a shared mailbox's tab, and you cannot drag your own mail onto it.
The **+** beside its name, **Add to my tabs**, makes a tab of your own by that name in one click and
opens it; from then on it is one tab, and your filters can file into it.


Open a message's **to …** dropdown and the bottom row asks whether it is in the wrong tab. Pick where
it belongs and press **Report**. Nothing moves — this is not a way to file a message by hand, which
is what dragging a conversation onto a tab is for — it records the DECISION so somebody can work out
what needs changing.

What is kept is the evidence: what Gmail, the rules and the assistant each said, which bulk headers
the message carries, who sent it and the subject. Not the body — it is the most sensitive part of a
message and the least useful here, since most marketing mail has no plain-text part at all.

An administrator finds the collected reports in **Admin → AI**, with a button that copies them as
text. That text is the point: it is what you hand to whoever is going to change a rule, the prompt or
the model.

**Watch it in the topbar.** The run appears in the background-work indicator beside the search box,
with a count as it goes and a note if it fails — the same place a "mark all read" over five thousand
messages reports from. You can close the settings page; it carries on.

> **Upgrading from before 0.2:** the assistant's verdict used to be consulted as a silent
> tie-break — used only where the rules found nothing, with no way to see it, prefer it, or switch
> it off. That is now what choosing **The assistant** means, and **Rules** means what it says. If
> you had mail sorting switched on and liked what it did, pick the assistant.

Each tab reads the way Gmail's do: an icon — filled in on the tab you are on — and, while a
category holds mail you have never been shown, a **"3 new"** pill in that category's colour with
a second line naming who that new mail is from, newest arrival first. "New" and "unread" are
different questions, so a tab carries two numbers: the pill says what arrived that you have never
been shown, and a plain **unread count** beside the tab's name says how many conversations in that
category hold unread mail. The count is the sidebar's Inbox badge split by tab, so the tabs add up
to it; it shows on every tab including the one you are on, and is hidden at zero. Like the
sidebar's badges, it is a link: clicking it opens that tab with only its unread conversations, while
a click anywhere else on the tab opens the whole tab. It can be
switched off under **Settings → Inbox → Categories**. (Earlier
versions kept this number off the tabs, on the argument that the badge and the bold rows already
say unread. They cannot say *where*: with the Inbox badge reading 1 and Primary open and empty,
nothing on the strip pointed at the tab holding the mail.) The strip is live — pills, counts and
sender names update in place when mail arrives, without waiting for a reload, and a hint is
retired the moment you look at its tab.

A tab holding unread mail also wears its category's colour on the icon. Not the tab you are on —
its mail is already in the list underneath it, and the tint is there to point at what you
*cannot* see. The colour says *there is something here*; the count beside the name says how much.

It matters most under **Unread only**, where the strip is otherwise mute — every row on screen
is unread, so boldness no longer separates anything, and the sidebar's Inbox badge is a single
total that cannot name the tab its mail is sitting in. Without the colour a full tab looks
exactly like an empty one and the only way to find the mail is to click each tab in turn. It is
drawn on the ordinary inbox too, so the strip means the same thing wherever you meet it.

A conversation you have moved to the bin stops counting towards it, the same way it stops
appearing in the list, so a coloured tab always opens on mail.

Open a message's **Details** panel to see why it is where it is. The first row is the tab the
conversation is actually in; below it, what each of Gmail, the rules and the assistant said, with the
one that decided marked — the three disagree more often than you would think, and seeing which one
won is the difference between changing a setting and changing nothing.

Two things the panel will tell you that are easy to mistake for bugs. A conversation takes **one**
category, from the newest message you received in it, so an answer can carry the whole thread out of
the tab an earlier message belongs in; the panel says so when that has happened. Your own replies
do not count. And a category you set by dragging the
conversation onto a tab holds against everything else, which the panel also says.

If it is simply wrong, **Report** at the bottom of the panel says where it should have gone. That
goes to your administrator under [Reported mail](admin.md#reported-mail), with the three verdicts and
the evidence behind them — which is what a rule or a prompt gets changed on the strength of. It sends
the sender, the subject and the decision; it does not send the message.

## What a list row shows

**Settings → Inbox → Message list** decides what each row in the mail list carries. Every default is
what the list did before the option existed, so nothing moves until you change something. At the top
of the page is a preview: four made-up conversations, drawn by the same template as your list, that
change as you pick. **Phone**, **Narrow** and **Wide** set how wide the preview list is, because how a
row is laid out depends on how wide the list is.

| Control | What it does |
|---|---|
| **One-line rows** | When a row puts the sender, the subject and the preview on one line. **As soon as they fit** from a list of medium width, the way Gmail's list reads, with slightly tighter rows; **Only on wide lists** from a very wide one; **Never**. Narrower than that a row stacks: three lines on a phone, the sender and subject over the preview in between |
| **Density** | How much room a row takes: **Follow** the density set under Appearance, or **Comfortable**, **Cosy**, **Compact** or **Dense** for the list alone. See [Density](appearance.md#density-and-giving-a-pane-its-own) |
| **Preview** | What a row shows of the message: **None**, **After the subject** on the subject's own line, **One line** or **Two lines** under it. A one-line row shows the preview after the subject; with **Two lines** it wraps once, and the row is taller |
| **Attachments** | **Hidden**, a **Paperclip**, or **Chips**: up to three files named under the preview, then "+N". A chip opens the viewer for a PDF, picture, video, document, spreadsheet, presentation, text file or archive and downloads anything else |
| **Labels** | **Before the subject** as chips, as **Dots** in the label's colour (its name shows on hover), on their **Own line**, or **Hidden** |
| **Sender** | **Everyone** who wrote in the conversation, or the **Latest** sender alone. In Sent and Drafts a row names the recipients either way. A conversation holding a draft you have not sent ends the names in a red **Draft**, and its preview is the draft's, as in Gmail |
| **Date** | **Smart** — the time today, the day this year, the full date before that — or **Date and time** on every row |
| **Message count** | The number after a conversation's subject |
| **Replied arrow** | An arrow in front of the subject when the newest mail in the conversation has been answered. Off by default |
| **Star** | Whether a conversation you have not starred shows its outline **On hover** or **Always** |
| **Sender discs** | The coloured circle carrying the sender's initial — see the trap below, this one does not disappear |
| **Account corner** | The coloured triangle in a row's lower-left saying which account the message arrived on. On by default; it is only ever drawn in a list that mixes accounts anyway |
| **Unread rows** | **Subtle**, **Standard** or **Strong** — how loudly the list says a row is unread |

**Unread rows** changes the tint behind the row and the accent bar beside it, and nothing else. The
bold sender and subject stay at every setting on purpose: bold is the signal that survives a
colour-blind reader, a translucent pane over a photograph, and a printout. Subtle removes the tint
entirely, Strong deepens it and adds a bar down the row's leading edge.

Two preview lines is the ceiling because a row has room for two. The archive, delete, spam,
snooze and read buttons on a row appear when the pointer is over it; there is no setting to show
them on every row, because on any list short of very wide they crowd out the subject.

The unread count beside each inbox tab's name is set on **Settings → Inbox → Categories**, beside
the tabs it counts.

These settings are your account's, not the browser's, and they used to be on the Appearance page.
They say what a row tells you rather than how the app looks, so an exported theme does not carry
them; a config backup does. The Android and iOS apps have their own list, and read only the account
corner, sender discs, unread emphasis and number of preview lines from here.

**Sender discs cannot be switched off, only emptied.** That disc *is* the row's checkbox: the real
input sits behind it and every bulk action in the toolbar reads it. Switching it off paints over the
identity — the colour and the letter go — and leaves a small square checkbox like the one in the
toolbar. The area that takes the click stays as large as the disc, and the row keeps its height.

**The account corner only ever appears in a list that mixes accounts.** On a single-account install
it has never been drawn, and switching it on will not make it appear.

## The "New" marker

A conversation is **new** until its row has been *shown* to you. Not opened — shown. Scroll past
something in the inbox and never click it and the badge goes, because you have stopped being
surprised by it; the conversation is still unread, because you still have not read it. The two are
different questions and plMail keeps both answers.

It shows as a filled **New** pill beside the sender on the row, as a **"3 new"** count pill on the
inbox category tabs — the Gmail hint — and as a quiet dot, no number, on the sidebar's labels and
roles and on Starred. Pill and dot both mean "something arrived here", which is what an unread
count does not say.

Nothing stays new for longer than **24 hours** after its last message, whether or not you ever saw
the row. A marker you can only clear by looking at every row is a debt rather than a marker, so it
expires on its own.

Search results retire the badge too: a row whose sender and subject you have just read in a result
list has been shown, whichever list it was.

## The radar

plMail reads certain facts out of mail as it arrives: parcel tracking numbers from shipping
confirmations, flights from airline bookings and check-in mail, event tickets, issue and
pull-request activity from GitHub notifications, one-time login codes, invoices with an amount and
a due date, and subscriptions about to renew or trials about to run out. Each find becomes a small
card. Dated ones queue
up in the calendar's **Happening Soon** panel, under **On your radar**; a conversation that yielded
something also shows its cards in a **Found in this conversation** strip above the messages. A login
code's card has a **Copy** button wherever it is shown; above the messages, a click anywhere on the
card does the same.

Mail in Spam yields no cards, and neither does mail you move there later: its cards leave the panel
and the Happening soon pane, and a spam conversation shows none above its messages, because a
fake delivery notice is exactly what spam imitates. **Not spam** (or moving it to the inbox) brings
them back. The bin is different: deleting a shipping confirmation does not stop the parcel, so its
cards stay.

A shop that never names a carrier still yields a parcel. Amazon states an order number and a link
into its own tracker and no tracking number anywhere, so that is what the card carries — and a
delivery day promised in words rather than digits ("arriving today", "Arriving Monday") is resolved
against the mail's own arrival, never against the clock, so re-reading an old mail lands on the day
it always did. "Today" is the day it was on your calendar when the mail came in, in the timezone
from **Settings → General → Language & region** (or the install's default if you never picked one), so a mail that arrives
early in the morning in Sydney or in the evening in Los Angeles is not put a day off. The Amazon
shops read are amazon.de, amazon.com, amazon.fr, amazon.co.uk, amazon.ca, amazon.com.au, amazon.in
and amazon.sg, and a card's button opens the shop that sent the mail. A date written with slashes,
such as "23/10/2026", is read day first from the shops of countries that write it that way, and only
with the year; from amazon.com and amazon.ca it is not read at all, because the month may come first.

The French carriers are read too — Colissimo, Chronopost, Mondial Relay, Colis Privé, DPD France,
GLS France (the eight-character code under "Numéro de colis") and Cainiao, with Amazon.fr treated
like the other Amazon shops. A parcel waiting at a relay point or a locker is its own stage, **Ready
for pickup**, neither on its way nor delivered, and once its recipient has collected it ("Votre
colis a été retiré", "récupéré par son destinataire") it is **Delivered**. The Pickup relay network
(network1.pickup.fr, network2.pickup.fr) is read too, but it hands over the parcels of several
carriers, so its address names none of them: a card takes its carrier from the sender's name when
that starts with Chronopost or Colissimo, and is headed **Pickup** with no carrier and no tracking
link otherwise. Not read yet: the "returned to sender" and "delivery attempt failed" stages. The
satisfaction survey a carrier sends after delivery is ignored, so it cannot turn a **Delivered**
card back into something else. A parcel is only **Delivered** when the mail says it happened: "will
be delivered", "scheduled to be delivered" or "when it's delivered" are about a delivery still to
come. And a number labelled as something else, such as "Order number", "Reference" or
"Bestellnummer", is not taken for a tracking number even when it has the same shape.

### The Happening soon pane

Dated insights also appear in the **Happening soon** pane: up to three of them, soonest first, each
with what it is, when it is, and the one button worth having (**Track package**, the thing on
GitHub, or **Copy** for a login code). It is the same set the radar panel holds, said where you already are: the panel answers
"what is coming up?" for someone who went looking, the pane tells you a parcel is out for delivery
when you did not.

It is a pane like the others in a [workspace](workspaces.md): split it, move it, put it beside the
list or under the calendar, or close it from its `⋯` menu. A workspace with no mail list can show it
too. It shows the workspace's accounts: in a workspace of some [account
groups](workspaces.md#accounts-sidebar-and-what-is-new) only their insights, and every account's in
one that shows every account. New accounts, and workspaces saved before it was a pane, have it above
the mail list, where it used to be drawn as a strip.

**It takes no room while it has nothing to say.** On the ordinary day with nothing coming up the
pane folds away and the panes beside it fill its space; it comes back on its own when something
turns up, at the size you gave it. Edit mode always shows it, so it can be moved or closed there.
On a phone it is a tab, with a badge counting its cards, and only while it has some.

The pane updates itself. A sync that finds something new refreshes it in place, with no reload and
no page you have to be on.

**The ✕ in its header means "not now", not "never".** It hides the cards until an insight the pane
has never shown you is extracted: a parcel that ships tomorrow brings the pane back, while the one
you just waved away stays gone. Dismissing a single card through its `⋮` menu is the permanent
one, and when the last card goes the pane folds. To be rid of it altogether, close the pane, or use
the switch under **Settings → Insights**, which keeps the pane empty everywhere; the facts are still
read either way, and still reach the radar panel and the conversation strip.

**Show again** under **Settings → Insights** takes the ✕ back, so the cards it hid return without
waiting for a new one; it is there while something is hidden that way. To keep the pane on screen
but small, minimise it instead (`⌥ M`, or **Minimise** in its `⋯` menu): it folds to one line, such as
*3 coming up · next: Parcel — Today · 14:00*, and a click opens it again. See [Workspaces →
Minimised, hidden and on demand](workspaces.md#minimised-hidden-and-on-demand).

Extraction is deterministic and local. It runs on your own server against sender domains, headers
and regular shapes — tracking numbers, flight codes, `#123` — with no cloud service and no model:
nothing guesses, and a mail that matches no known shape simply yields nothing. That is a deliberate
trade — the radar would rather miss a parcel than invent one.

Every source has its own switch under **Settings → Insights**. Switching one off stops new cards
from that source; what it already found stays until dismissed. The set of sources is extendable by
design — an extractor added to a build lists itself on that settings page and starts running,
without anything else changing.

New extractors do not re-read old mail on their own. `app:backfill insights` hands mail already in
the database to every enabled extractor. It reads the last 24 hours unless told otherwise:
`--since=7d`, `--since=2026-09-01` or `--since=all` go further back.

One-time codes are the one source with an expiry rather than an occurrence. A code's card carries
the moment the mail says the code stops working — "valid for 10 minutes", "gültig bis 09:30" — so
it drops off the radar when it goes dead instead of sitting there looking usable. When the mail
states no lifetime, the card carries no time at all: guessing ten minutes would either retire a
code that still works or, worse, keep a dead one looking fresh. The radar still offers such a code,
but only for fifteen minutes after its mail arrived; the card above the mail itself keeps it.

### Reporting a mail the radar missed

Because nothing guesses, a mail in a shape nobody has written a parser for yields nothing at all,
and it looks exactly like a mail with nothing in it. **Report a missed insight**, in a message's
`⋮` menu, is how you say which of the two it was. A short dialog asks what plMail should have
spotted — "this is an invoice, due on the 3rd" — and files the report.

**Reporting passes the mail on.** The report carries a copy of the mail: sender, subject, arrival
time and the first stretch of its text, along with your note. That copy lands in an area your
administrator can read and download, and the dialog says so before you send it, because a parser
can only be written from the shape of a real mail. Report the mail whose shape you want recognised,
and not one whose contents you would not hand over.

Reporting the same mail again does not file a second report — it corrects the first, with your
note as it stands ready to edit. What the administrator does with the pile is under
[Admin → Reported mail](admin.md#reported-mail).

## Threads

Replies collapse into one conversation, ordered oldest to newest with the latest message
expanded. Each message has its own menu: **Forward as attachment**, **Star**, **Archive**,
**Mark as unread**, **Delete this message**, **Print**, and **Show original**.

To read a conversation from its latest message down, pick **Newest first** under **Settings →
Reading & writing → Reading → Conversation order**. The newest message is then at the top, still
expanded, and **Reply**, **Reply all** and **Forward** sit above it rather than at the foot of the
page, so a reply you send joins the conversation at the top. A long conversation folds the same
messages either way, and the ones in the fold are listed newest first too. This is a setting of the
web app; the phone apps keep their own order.

Deleting one message of a conversation leaves the conversation where it is: it stays in the inbox
and under its labels until every message of it is in the bin, and it is listed in Trash as well.
Each list shows its own part of it. Opened from Trash, it shows only the deleted messages; opened
from anywhere else, only the others. The row's sender, preview, date and message count are those of
the same part, and so are its buttons: in the inbox it is live mail with **Delete**, in Trash it is
deleted mail with **Move to inbox** and **Delete forever**. A conversation entirely in the bin is
shown whole wherever it is opened.

### Single emails instead of conversations

If you would rather see every email on its own, turn conversation view off: **Conversation view**
at the bottom of any list's sort menu, `t`, or **Settings → Inbox → Message list → Conversation
view**. The switch takes effect at once, on the list you are looking at, and you can switch back
and forth whenever you like. Switched from the list, a note says which way it went, so a stray `t`
does not go unnoticed.

With it off, every list has one row per email, dated by that email:

- **Each email is listed where it is filed.** Your own replies are in Sent, not in the Inbox
  beside the mail they answer, and one email of a conversation thrown in the bin leaves the list
  while the rest of the conversation stays.
- **Opening a row shows that email**, with the same toolbar and reply buttons as a conversation.
  **Show the whole conversation** above it opens the rest of it.
- **Everything you do to a row is done to that email:** archive, delete, star, read and unread,
  labels, Move to, pin and snooze, from the row, the toolbar, a swipe, the keyboard, a selection
  or by dragging it onto a folder, a label, Starred or Unread. Spam is under Move to.
- **The unread badges count emails**, so the number beside a folder is how many bold rows it
  opens on.
- **Category tabs stay a conversation's.** An email is in its conversation's tab, and moving mail
  to another tab moves the conversation.

Nothing is lost by switching: a pin or a snooze made in one view shows in the other (see
[Pinning](#pinning) and [Snooze](#snooze)).

**Show original** shows the message as it arrived, and prints the SPF, DKIM and DMARC verdicts
alongside it where the provider recorded an `Authentication-Results` header. Both it and **Print**
open in their own tab. plMail keeps every message's original as it syncs it; Gmail and Microsoft
messages are fetched from the provider the first time something needs them. When that fetch fails,
**Show original** shows a reconstruction from the stored headers and body instead, and says so.

**Forward as attachment** opens a new message with the mail attached as an `.eml` file, named after
its subject, instead of quoted: the recipient gets the message with all its headers and parts, as
it arrived — what a support desk or an abuse report asks for. It is in each message's menu, and in
the list's **More** menu for the ticked rows, one file each. A conversation row attaches its newest
message; with conversation view off, each email attaches itself. If a message's original cannot be
fetched, the window says which one and leaves it out rather than attaching a reconstruction. There
is no size limit on the attached message itself; a message too large for your mail server fails
when it is sent.

HTML bodies are rendered inline rather than in an iframe. Before that happens the body is put
through a sanitiser once, at ingest: `cid:` references are rewritten to plMail's own attachment
route, `<style>` blocks are flattened onto the elements they applied to, and scripts, iframes and
classes are dropped. A form is taken apart rather than dropped: what is in it stays, its text
fields and menus go, and the mail looks the way its sender meant it to in a mail program without
forms. Links are forced to open away from the app.

A web address the sender only wrote out is a link too, in HTML and plain-text mail, when it starts
with `https://`, `http://` or `www.`. A name on its own, like `example.org`, stays text.

### Summarising a long conversation

Where the assistant is switched on — by an administrator, and by you in **Settings → Assistant** —
a conversation of two or more messages, your drafts not counted, carries a **Summarise this conversation** button at the
right-hand end of its subject line. Nothing is summarised until you press it, and until you do
there is no summary to look at: the card appears above the messages when you ask for one, and not
before. A summary is the most expensive thing plMail
asks of a model: expect around a minute the first time after a quiet spell, and around half that
afterwards, with the text arriving a few words at a time so you can see it working. **Stop** ends
it and keeps nothing.

The summary is written from the messages themselves and nothing else — not from your notes in
**Settings → Assistant**, which are for how *you* want to be written for and have no business
shaping a description of somebody else's mail. A German conversation gets a German summary. Your
drafts are left out: a reply you have not sent is not part of what was said, and the summary does
not go out of date while you write one.

#### When the conversation is too long to send whole

There is a limit on how much of a conversation goes to the model at once, and it is not plMail's
choice: a model can only hold so much text at a time, and anything past that is dropped without a
word — so a summary of a conversation that overran would quietly describe whichever end happened to
survive. Rather than let that happen silently, plMail trims first and says that it did.

Two kinds of trimming, and the card names either:

- A long conversation is summarised from its **opening and its most recent messages**, and the middle
  is left out with a note saying how many messages it was.
- A single enormous message — a chain that has been forwarded and quoted a dozen times is one
  message, not a dozen — is **cut short**.

When either happens, the card says *"This conversation was too long to send in full, so the summary
was written from part of it"*, with **Summarise the whole conversation instead** underneath.

That second button does what it says: it sends everything and asks the model host to make room for
it. Expect it to take noticeably longer — minutes rather than seconds on a long thread — and expect
it to ask more of the machine running the model. Nothing is remembered, so it applies to the one
summary you asked for and no others. If the conversation is so long that even this cannot hold it,
you still get a summary, the note stays, and the button withdraws rather than inviting the same wait
twice.

**It runs in the background, and you do not have to wait for it.** The card says it is queued and
then you are free: close the conversation, go to another one, close the tab entirely. The summary is
written by a worker and stored when it is finished, and it will be on the card the next time you
open the thread — or it will appear there by itself if you are still looking at it.

That is not a convenience, it is the only way it works reliably. An ordinary summary is quick enough
to watch arrive, so it streams. A full one is silent for minutes while the model reads, and a
browser connection held open across that silence has a proxy, a network and a sleeping laptop in it
— any of which can end it without telling anyone. Handing the work to a worker removes the
dependency rather than trying to outlast it.

**If the connection drops while it is being written, it is finished anyway.** Reload the
conversation and the summary is there. That covers a laptop closing, a network dropping and a
reverse proxy giving up on a slow response — none of which plMail can see, and all of which used to
throw the work away at whatever point they happened. Opening another conversation or closing the tab
counts as leaving, not as saying no, so that summary is finished and waiting too. Only **Stop** ends
the run and keeps nothing.

Once written, it is kept and shown the next time the conversation is opened, at no cost. If a reply
arrives afterwards, the summary is shown greyed with a note that the conversation has changed and a
button to write a new one — reading, starring or labelling the conversation does not do that, only
the messages themselves changing.

It is a model's account of the mail, not the mail. The line under it says so, and the messages are
directly below.

### Translating a message

Where the administrator has switched translation on, a message's **⋮** menu carries **Translate**.
It translates that one message into your language: the language plMail is in, or the one you chose
under **Settings → Assistant → Translate into**, which lists many more languages than plMail has an
interface in. Nothing is translated until you ask.

The translation takes the place of the message, on a sheet with a dashed violet edge and an **AI
translation** tag on its corner, so it never passes for what the sender wrote. Pointing at the
sheet names the model that wrote it. Above it, under the sender, a switch reads **Original ·
German** and **English · AI**: the half that is pressed is the one you are reading, and one click
on the other half switches, as often as you like. The language of the message is the one the model
names while translating; when it names none, the switch says only **Original**. The translation arrives a few words at a time; how long it takes
depends on the machine running the model, and on one without a graphics card a long message takes
minutes. You do not have to wait for it: leave the message and it is finished anyway, and the
message opens translated the next time.

Once written, a translation is kept, and the message opens as its translation, at no cost. If the
message itself changes afterwards, the sheet says so and **Translate again** appears beside the
switch.

A message that is already in your language is not translated: the model stops as soon as it has
named the language, a line under the sender says there is nothing to translate, and the message
stays as it is.
That is remembered too, so asking again costs nothing.

What is sent is the message's own text, as plain text:

- **Without the earlier messages it quotes.** They are mail you already have, each translatable on
  its own, and sending them again would make every reply in a long conversation slower to translate.
  The sheet says when something was left out. A forward that adds nothing of its own is sent whole.
- **Up to about 6,000 characters.** A longer message is translated from its beginning, and the sheet
  says so.

The translation is plain text: the layout, pictures and links of the original stay in the original.
Replying or forwarding always quotes the original, never the translation.

It is a model's translation, and small models make mistakes that read well — a day of the week, a
number, a name. Where it matters, check the original or ask the sender.

## Labels

Labels are yours to create, from **Create label** in the sidebar or **Settings → Labels**. A label
has a name, one of nine colours — gray, red, orange, amber, green, teal, blue, violet or pink —
and optionally a parent, which is how nesting works. A label can be hidden from the sidebar
without being deleted.

Creating a label never creates a folder. Gmail gets the label the first time it is applied to a
message, and renames and deletions are mirrored to Gmail and Microsoft; see
[Labels at the provider](accounts.md#labels-at-the-provider). On a plain IMAP account putting a
label on a message tags the message and moves nothing: the label stays in plMail, or, with
[Labels as keywords](accounts.md#labels-as-keywords) switched on, becomes an IMAP keyword other mail
apps see. On a Microsoft account a label is an Outlook category; see
[Labels as Outlook categories](accounts.md#labels-as-outlook-categories).

An IMAP account's folders show in the sidebar under the account — the inbox, Sent, and every folder
the server has — and so do an Outlook account's mail folders. Those are places rather than tags: a
message is in one of them, and **Move to** one of them, or dragging a conversation onto it, moves the
mail there on the server. **Label as** offers only the labels that are tags on the account, so
putting a label on mail never moves it. The LABELS section holds those tags; switch on **Folders in
Labels** in **Settings → Labels** to list folders there too, where they wear a folder instead of a
dot. Folders are made, renamed and deleted in the account's own folder list, never by making or
renaming a label; see [Folders](accounts.md#folders).

### Labels from several mailboxes

Every mailbox has its own labels, so two accounts with an "Invoices" label have two labels. The
LABELS section still lists them once: one row for each name, across your own accounts and the
shared mailboxes you put in your inbox. Opening the row shows the mail of all of them, and its number
counts all of them. Names that differ only in capitals are the same row.

- **Settings → Labels → Labels in the sidebar** chooses how labels are listed: **Together**, one row
  for each name; **Apart**, each mailbox's labels in LABELS with the mailbox's name beside them; or
  **By account**, under each account (see below).
- The pencil beside a row opens the row as you see it: a colour of your own for it, and **Hide from my
  list**. Both are only for you; the mailboxes' labels keep their own colours and stay shown for
  everybody else. A row you hid is listed in **Labels in the sidebar**, with **Show** to bring it
  back. The same dialog lists the mailboxes the label is in, with **Edit** for each one you may
  change, which changes that mailbox's label for everybody who reads it.
- **Label as**, and dragging mail onto a row, put each mailbox's own label on its mail. A mailbox
  without that label gets one, with the same name and colour, as long as you may organize it; a label
  of yours that is on no mail yet works the same way and stays in your list. **Move to** a row moves
  each mailbox's mail to its own label or folder of that name. Where a Gmail mailbox has none, the
  label is made. Where a plain IMAP or Outlook mailbox has none, plMail asks first, because that means
  a new folder on the mail server that other mail apps see too: **Create folders and move**, or **Move
  only where it exists**, which leaves that mailbox's mail where it is. Moving a whole list at once
  does not ask and leaves it where it is. To tag IMAP mail without moving it, use **Label as**.
- For a mailbox shared with you, **Show its labels with yours**, beside the inbox it is in under
  **Settings → Accounts → Shared with you**, decides whether its labels join your rows. Switched
  off, its mail stays in your inbox and its labels stay under the mailbox.

### Labels by account

Choose **By account** under **Settings → Labels → Labels in the sidebar** to list labels under their
account instead. Each account in the sidebar then
shows all of its labels, beside its folders, nested as on the account itself; a label wears its
colour dot, and a folder none. The LABELS section keeps only labels that are on no account yet, and is left out while there are
none.

- Opening a label under an account shows that account's mail with the label, and its unread count
  is that account's.
- A label that is on other accounts too has a link mark; hovering over it names them. Renaming or
  deleting it from **Settings → Labels** affects every one of them.
- The pencil beside a label renames it **for that account only**. That account's label and its
  mail move to a label under the new name, and the label is renamed on the mail server; the other
  accounts keep the old name. Labels nested under it on that account go with it. A filter that only
  runs on that account and puts the label on mail now puts the new label on, and if you get
  notifications for the label, you get them for the new one too. A colour changed there, without a
  new name, is the label's on every account.
- Renaming a label to the name another label already has joins that label, as long as it is not on
  that account yet. Renamed back to its old name, a label you renamed for one account is one label
  again; this works from **Settings → Labels** too.
- **New label…** at the end of an account's list makes a label on that account only. Gmail and
  Outlook get it straight away, rather than when it is first put on mail.

Dragging a conversation onto a label under an account labels it, as in LABELS; onto a folder, moves
it. Either way it only takes conversations from that account.

Several accounts can be open in the sidebar at once, and each stays open until you close it. The
button beside **Add account** in the ACCOUNTS heading opens them all, or closes them all once every
one is open.

In an open conversation each message shows its labels. A folder it is in wears a folder and has no
×, because taking mail out of a folder is a move; a label has an × that takes it off that message.

Deleting a label removes it from **every** account, and takes any nested labels with it. Messages
are not deleted; they keep their other labels. You can delete one from the sidebar's own label dialog
as well as from **Settings → Labels**, and the dialog says plainly that the label goes from every
account and how many nested labels are going with it — rather than asking you to agree to something
whose reach it has not mentioned.

When the label is a folder on your mail server — any folder on a plain IMAP account, or a mail
folder on Outlook — the folder is deleted there as well, so the next sync does not bring the label
back. A folder cannot be deleted with mail still in it, so if there is any, the dialog asks where it
goes first: **Inbox**, **Archive**, **Trash**, or one of your other folders. The mail is moved, the
folder is deleted once the server says it is empty, and only then does the label go. This runs in
the background and shows in the activity indicator, which says which folder it is waiting for. If
the server still holds mail plMail never imported, nothing is deleted: the folder and the label stay,
and the indicator says which folder it was. If the server refuses to delete the folder, the job stops
at once with the server's reason, and the label stays. A folder whose mail plMail is still importing
cannot be deleted until the import has finished; the dialog says so. A Gmail label or an Outlook category is a tag rather than a place, so deleting one asks nothing
and moves nothing.

To turn a label into a folder on one account, open the label and use **Change per account** under
**Where this label is kept**, then **Make it a folder**. This works on plain IMAP and Outlook accounts.
On IMAP the dialog asks where the folder goes, **Top level** or inside any folder of the account, and
starts on the place you chose last time there; a label nested under one that is already a folder
there goes inside that folder, and the dialog says so.
Mail with that label on that account moves into the new folder, except mail in Trash, Spam, Sent and
Drafts, and the dialog says how many messages will move first. On Outlook the category of that name
is removed.

**Make it a label** does the reverse on a folder with no folders inside it. Choose where its mail goes;
plMail moves the mail, deletes the folder on the server and puts the label back on that mail as a tag.
If the server keeps mail in the folder, the job fails and says so: the folder stays, and the mail already
moved stays where it went, without the label.

### Move to

The folder button — beside **Delete** in the toolbar above a selection, and beside the label
button in an open conversation — moves mail to one place in a single step. What counts as a place
depends on the account:

| Account | **Move to** offers | Moving there |
|---|---|---|
| Plain IMAP, Microsoft | its folders, with **Inbox**, **Spam** and **Trash** | Moves the mail into the folder on the server |
| Gmail | **Inbox**, **Spam** and **Trash**; with **Move to offers labels** on, its labels too | Puts the label on and takes the mail out of the inbox, as Gmail does |
| JMAP | every label | Moves the mail into that mailbox |

**Move to offers labels** is a switch on a Gmail account's row in **Settings → Accounts**, off until
you turn it on. While it is off, the picker ends with a line that says whose labels are not listed
and leads to that page. In a list whose selection spans several accounts, the picker offers what is a place
on any of them, and each conversation is moved the way its own account does it: into the folder
where the label is one, and labelled and out of the inbox where it is a tag. A move never makes a
folder.

Which copy moves depends on where you are:

| Where you are | What "Move to *Receipts*" does |
|---|---|
| **Inbox** | Moves the conversation out of the inbox into *Receipts* |
| A folder | Moves the copy in that folder into *Receipts*; copies elsewhere stay where they are |
| **Trash** or **Spam** | Moves the conversation into *Receipts*, out of the bin and out of spam, without putting it back in the inbox |
| Anywhere else — search, **Starred** | Moves the conversation's copy in the inbox, or its main copy, into *Receipts* |

When the picker lists folders, a filter box stands above them. Type part of a name: capitals and
accents make no difference, and a parent folder's name brings the folders inside it along. **Enter**
moves to the first one left, the down arrow goes into the list, and **Escape** closes the picker.

Your own replies in **Sent** stay in Sent. Picking an entry applies it at once; there is nothing to
confirm. **Inbox** brings a conversation back; **Spam** and **Trash** do what their own buttons do.
The list you are already in, a folder the conversation is already in, and **Trash** or **Spam** for
mail that is already there, are left off the picker.

Dragging a conversation onto a folder under an account does the same as **Move to** that folder.
Dragging it onto a label in the LABELS section puts the label on and leaves the mail where it is,
like **Label as**.

Moving, labelling and archiving each show an **Undo** for a few seconds. It puts back exactly the
labels each conversation had before, which for a mixed selection is not the same as reversing the
action: an already-archived conversation that was ticked along with the rest stays archived. Undo
is not offered when the action ran over a whole view in the background. The ring around the message's
icon shows how long it stays; point at the message and it waits until you move away.

Archiving, deleting, moving, restoring and snoozing take the conversation out of the list as soon as
you choose them, without waiting for the server. If the server then refuses or cannot be reached,
the conversation comes back where it was, still ticked if it was, and a message says what went
wrong. An action over a whole view is the exception: those rows stay until the background job has
moved them.

## Search

The search box is at the top of every page and answers at `/mail/search`. Free text runs as a real
full-text query against Postgres — stemmed and ranked, not a substring scan — and combines with
any operators you type. Hostnames and addresses are indexed by their parts, so `wirhub` finds a mail
whose body only ever says `help.wirhub.de`.

| Operator | Takes | Matches |
|---|---|---|
| `from:` | a name or address | sender address or display name |
| `to:` | an address | the To list |
| `cc:` | an address | the Cc list |
| `subject:` | words | the subject line |
| `label:` | a label name | a label you made |
| `has:attachment` | — | also accepts `has:attachments` |
| `is:unread`, `is:read`, `is:starred` | — | read state and stars |
| `in:` | a mailbox name | see below |
| `after:` | a date | received on or after |
| `before:` | a date | received before |

`in:` accepts `inbox`, `sent`, `drafts` (or `draft`), `trash` (or `deleted`, or `bin`), `junk` (or
`spam`), `archive` (or `archived`) and `snoozed`. Quoted values are kept together, so
`from:"Ada Lovelace"` works.

Search leaves out Spam and the bin unless you ask for them with `in:spam` or `in:trash`, the same
as the lists do. The suggestions as you type leave both out. Clicking into the search box while
you are in Spam or the bin writes `in:spam` or `in:trash` in for you, so a search from there
searches that folder. Delete it to search everywhere else instead.

Suggestions appear as you type, and so do **actual results** — the ten most recent matching
conversations, under the operator suggestions, from about the third character. They are a preview
rather than the answer: they run only the passes that are fast enough to spend on every keystroke,
so a match that exists only as a fragment in the middle of a word in a long body will not be among
them. Pressing Enter runs the complete search, which is where those live.

The preview steps aside entirely once your query carries an operator. It cannot honour `is:unread`
or `label:`, and ten unfiltered rows under a filtered query look exactly like ten honoured ones,
which would be worse than showing nothing.

Operators are completed from the list above; `from:`, `to:` and
`cc:` complete against your own harvested contacts, because remembering how a sender spells their
name is usually the reason you opened the search box. Enter takes the highlighted suggestion when
the list is open and submits otherwise, Tab takes it, arrow keys move through it, and the first
Escape dismisses the list while a second clears the box. The last eight searches are kept in the
browser and offered when the box is focused and empty.

An operator plMail cannot honour — `is:important`, `in:nowhere`, a date that is not a date —
becomes plain text rather than being dropped. That is deliberate: a dropped filter is a filter you
asked for and did not get, and the result would be a page of everything that reads as though the
search had been ignored. As free text it finds little or nothing, which is at least the truth.

A query that is nothing but a half-typed operator — `from:` with no value — returns an empty page
rather than the whole mailbox.

**A result row shows you why it is there.** Every occurrence of your words is marked in the subject
and in the preview, and the preview is a window of the message around the match rather than its
opening line — which is usually somewhere else entirely, and is what the row used to show. The
marking follows the same stemming the search does, so a search for `running` marks `run`.

A row that matched on something the preview cannot show — the sender's name, a word only in the
subject, or a meaning match with none of your words in it — keeps the ordinary preview. So does
every row when your query is only operators: `is:unread` has no word to mark.

Results are **Most recent** first. The switch beside the pagination changes that to **Most
relevant**, which is full-text rank — the best match leads, whenever it arrived. Whichever you pick
is remembered for your next search, and paging keeps it. Switching orders starts again at the first
page, because page four of one order is page four of nothing in the other.

### Searching by meaning

If an administrator has switched **Search by meaning** on, one more pass runs beside the words: your
query is turned into a vector and compared against the mail that has been indexed. It only ever
**adds** results — the ordinary search is unchanged, and nothing it finds displaces anything the
words found.

Rows it brought in on its own carry a small **meaning** badge. That badge is the answer to "why is
this in my results when it does not contain what I typed" — a row the words found is never badged,
even when the meaning pass would have found it too.

Under the box, one quiet line says what that pass actually did, and it is worth reading before
judging the results:

| What it says | What it means |
|---|---|
| *Searching meaning across 4,120 of 48,900 messages — 8% complete* | The index is still being built. Anything it has not reached cannot be found by meaning yet, so the answer will get better on its own. |
| *The search model changed…* | Every vector stored before the change belongs to a different model and cannot be compared with the new one. Nothing is searched by meaning until the mailbox has been indexed again. |
| *The model took too long…* / *the model host did not answer…* / *does not have the search model…* / *no model host is set up…* | The pass never got a vector, and the sentence names which of those it was. All four are about the **model host**; the search itself was never asked to run. |
| *Searching by meaning took too long here…* | The vector arrived, and the **database** gave up scoring it inside its five-second budget. Nothing is wrong with the model host — this one is about the mailbox being larger or the machine busier than the budget allows. |
| *Searching by meaning could not be completed…* | The scoring query failed outright rather than running out of time, so it will fail on every search until somebody looks. The reason is in the server log, at error level, with its SQLSTATE. |
| *…so this search used words only* (any of the above) | Whatever the reason, your results are the ordinary search, complete and correct. Only the extra pass is missing. |
| *found nothing the words had not already* | It ran, over a finished index, and had nothing to add. |

The difference between the first and the last is the one that matters: "not yet" and "there was
nothing" produce the same list and mean opposite things. Nothing is said at all while the feature is
switched off, because then the ordinary search is not missing anything.

Building that index is one pass over the mailbox and an administrator starts it — see
[Administration](admin.md).

Search only covers mail that has been synced. plMail syncs everything an account holds and there is
no setting that bounds it, so a large mailbox is searchable in full a few sync runs after it is
added rather than immediately; see [Accounts and aliases](accounts.md).

## Acting on mail

Row buttons and the toolbar do the same things, the toolbar over everything selected. Above a
selection it shows **Archive**, **Delete** and **Move to**; star, mark as read or unread, snooze,
label and spam are behind **More** beside them. **Select
all** has a menu beside it offering **All**, **None**, **Read**, **Unread** and **Starred**.

A selection belongs to the list, not to the page: what you tick stays ticked when you go to the
next page, and the number beside the actions counts all of it. On a list longer than a page the
menu also offers **All … in this view**, which selects every conversation in it. In search results
that is every conversation the search's words found; one listed only because it is similar in
meaning is left out. One account's own inbox does not offer it. It stays selected on the other
pages, and **Label as**, **Move to**, **Archive**, **Delete**, mark as read or unread and snooze
then run over all of it in the background. Star and **Pin** work on ticked conversations only and
are greyed out meanwhile. **None** clears every page, and going to a different list starts with
nothing selected.

To select a run of conversations, click one avatar, then hold Shift and click another: both, and
every conversation between them on the page, are selected. The run always starts at the avatar you
last clicked without Shift, so another shift-click makes it longer or shorter, and conversations
it no longer covers go back to how they were. Shift-clicking the avatar the run ended on again
unticks the whole run, and once more ticks it again. It works in either direction and leaves what you selected on other
pages as it is. Shift on the rest of the row opens the mail as before.

Star, **Archive**, **Delete**, **Label as**, **Mark as read** / **Mark as unread** and **Snooze**
all apply to a whole conversation or to a single message, and all of them travel outward to the
provider as well as changing what you see here. Archiving is modelled as removing the Inbox label
and nothing else — where the message lands afterwards is the provider's business.

**Refresh** in the toolbar queues a sync for every active account you own and spins until those
jobs have drained.

On a phone the same sync is a pull: drag the list down from its top, past the indicator's
*Release to sync*, and let go. The sync button at the top of the screen spins while it runs, and
the indicator spins with it. Without touch, the sync button is the equivalent: it is a named button
for a keyboard or a screen reader, and the sync toast says when the run starts and when it ends.

On a phone a row swipes too. Drag it to the right and it does what the right direction is set to; by
default that marks it read, or unread if it already is. Drag it to the left and, by default, it is
archived. What each direction does is set under **Settings → General → Layout & controls**, below. Past a third of
the row's width the action waits behind the row, and pressing it does the thing. Past two thirds, or a
quick flick past the first third, it happens as you let go. Touching anything else closes an open row,
and that touch does nothing more. Read / unread and archive are offered only on ordinary mail: never on
a draft, and never in the archive, the bin or spam. Delete is offered where the row's own delete button
is: never in the archive, the bin or spam, but on a draft too. Star is offered on every row, drafts included. Without touch, the row's checkbox (its avatar) and
the toolbar do the same work, **Archive** and **More** on a selection included.

Each direction has its own setting under **Settings → General → Layout & controls**, a select for right and one
for left. The choices are read / unread, archive, star, delete, and nothing. Both directions may be set
to the same choice. Delete moves the conversation to the bin, never deletes it for good, and its
panel is red whichever side it is on. A star is a toggle on the row, so a second swipe takes it off
again, as it does for read / unread; archive and delete offer their **Undo**.

On a phone, pressing and holding a row also opens its actions. Hold a row still for about half a second
and an action sheet rises from the bottom of the screen with every action the row offers: select it,
mark it read or unread, archive it, star it, move it (a conversation, not a single message), label it,
snooze it, mark it as spam, delete it,
and, in the bin or in spam, move it back to the inbox and, if you have switched on **Settings → Mail →
Disposal → Delete-now buttons**, delete it for good. The entries are the ones the row's own buttons
offer, in the same places, and each does what that button does. **Move to**, **Label as** and **Snooze**
open their pickers over the sheet, as they do on the toolbar. The sheet closes on a tap on the dimmed
page, on Escape, or after an action, and the page behind it does not respond while it is open. A
background refresh leaves it alone, and a refresh that takes the row out of the list closes it. Where
the browser can vibrate (Android Chrome), opening the sheet gives a short buzz; iOS has no vibration for
web pages, so there is none there. Reduced motion makes the sheet appear without its slide. Without
touch, the row's own buttons and the toolbar do the same work.

### Keyboard shortcuts

The single keys Gmail uses work here too. Press **?** anywhere for the full list, or the
keyboard button above a mail list; the ones worth knowing first:

| Key | Does |
|---|---|
| `j` / `k` | Move down and up a list. With a conversation open, open the next or previous one. |
| `↓` / `↑` | Move down and up a list too, but only while the list has the keyboard: a row is highlighted by a click or by `Tab`, or nothing else is open. In an open conversation they scroll it, as they would anywhere. |
| `o` or `Enter` | Open the highlighted conversation. `u` goes back to the list. |
| `x` | Select the highlighted conversation. `*` then `a` selects the page, `*` then `n` clears. |
| `e` · `#` · `!` | Archive · delete · mark as spam. |
| `s` · `Shift`+`i` · `Shift`+`u` | Star · mark as read · mark as unread. |
| `p` | Pin or unpin. |
| `t` | Switch between conversations and single emails. |
| `l` · `v` · `b` | Label as · move to · snooze. |
| `r` · `a` · `f` | Reply · reply to all · forward, in an open conversation. |
| `c` · `/` | Write a new message · search. |
| `g` then `i` `s` `t` `d` `a` | Go to the Inbox, Starred, Sent, Drafts, Archive. |
| `z` | Undo the last action, while its notice is still showing. |

**What a key acts on:** whatever is selected; if nothing is, the conversation that is open; if none
is, the highlighted row. So `e` with three conversations ticked archives those three, wherever the
highlight happens to be.

A key does exactly what the button it stands for does, including the Undo that follows, and does
nothing where that button is not offered — there is no Archive in the bin, so `e` is silent there.
Keys are left alone while you are typing into anything, while a dialog or a menu is open, and
whenever Ctrl, Alt or ⌘ is held.

They are on for everyone. **Settings → General → Layout & controls** switches them off for you.

**Choosing your own keys.** Under the same card, **Choose the keys** lists every action with its
key. Click a field and press the key you want, or two keys one after the other for a sequence like
`g` then `i`. Backspace leaves an action without a key. A key that another action already has is
refused with a sentence naming that action, and so is a single key that would also start a
sequence, such as `g` on its own. **Use default** puts one action back, **All keys back to their
defaults** puts them all back. The **?** list always shows your own keys. Only `↓`/`↑`, `Enter` and
`Escape` cannot be changed. Your keys follow you to every browser, and a config backup carries them.

The keys held with Alt or ⌘ are on the same list: the panes' and workspaces' keys, **Search the
settings** (⌘K) and **Send the message** (⌘ Enter in the composer). Hold the modifier and press the
key in the field. The field shows it as your keyboard labels it — ⌥1 or ⌘ Enter on a Mac, Alt 1 or
Ctrl Enter on Windows and Linux — and one key chosen with ⌘ works with Ctrl on the other, so it
works on both. A key held with Alt is the key's place on the keyboard,
not the character ⌥ types with it on a Mac. Keys your browser or system keeps for itself, such as
⌘W, ⌘T, ⌘R and Tab, are refused. These keys work whether single-key shortcuts are on or off.

Two actions have no key until you give them one: **Archive and open the next one** and **Archive
and open the previous one**. They archive the open conversation and open the one below or above
it, whatever **Settings → Reading & writing → Reading → Auto-advance** says for the buttons. Give
one of them `n`, say, and `e` stays a plain archive that shows the list. With no conversation open
they archive like `e`.

### Mark as spam

The spam button sits beside **Delete**: among a row's buttons, in the toolbar of an open
conversation, and under **More** above a selection. On one conversation it opens a short menu:

| Choice | What it does |
|---|---|
| **Move to Spam** | Moves this conversation to the account's spam folder, and nothing else |
| **Always move this sender to Spam** | The same, and creates a filter for the sender's address |
| **Always move this whole domain to Spam** | The same, and creates a filter for everything after the `@` |

The first two act at once. The domain filter asks once more before it does anything, because it
catches addresses that have never written to you. Where the domain belongs to a mail provider —
gmail.com, gmx.de, outlook.com and the like — that choice is not on the menu until you press
**More options**, and then still asks: a filter on such a domain sends a good part of anybody's
address book to spam.

The sender is whoever else wrote most recently in the conversation; your own replies are skipped.
A conversation that holds only your own mail offers the move and no filter.

The filter is an ordinary one. It appears under **Settings → Filters**, named after what it
matches, and can be edited, switched off or deleted there like any other — see
[Filters](filters.md). It applies to mail that arrives from now on, in every account; pressing the
button again on the same sender does not create a second one. **Undo** in the toast puts the
conversation back and takes away a filter the same click created.

Above a selection the button moves everything selected to Spam and offers no filter: a selection
has no one sender. The button is not shown for mail that is already in Spam or in the bin.

An open conversation in Spam has a **Not spam** button in its toolbar instead. It moves the
conversation back to the inbox, the same as **Move to → Inbox**.

Moving mail to spam tells plMail nothing about the next message. plMail has no spam filter of its
own that learns; whether your provider treats the move as a signal is up to the provider. A filter
is how you make it stick here.

### Deleting spam for good

Mail in Spam, and in the bin, can be deleted for good — the only deletion in plMail that is not a
move. There is no Undo, so the buttons that do it are **off until you turn them on**: **Settings →
Mail → Disposal**, **Delete-now buttons**. It is a choice you make for your own account, and a
config backup carries it.

With it on, each row in Spam and the bin has a **Delete forever** button (the flame) beside **Move
to inbox**, and it asks first. Nothing else can be deleted for good: a conversation in the inbox or
the archive has to be thrown away once before this is offered, because there is no Undo to catch a
slip. On a conversation only part of which is in the bin, it deletes that part, and the rest of the
conversation stays where it is.

In **Spam** and in the bin, the toolbar above a selection has the same **Delete forever** in place of
**Delete**. In Spam that makes a page of spam one click and one question rather than a trip to the
bin and a second deletion there; in the bin a Delete could only trash mail that was already
trashed, so it would take the rows off the list and leave the mail where it was. The question says
how many conversations it is about. It is removed from the mail server too,
not only from plMail, and it cannot be brought back — **Move to inbox** is the way out beforehand.

With it off, Spam keeps its ordinary **Delete**, which moves the mail to the bin, and the bin has no
**Delete** above a selection at all: mail already in the bin cannot be trashed again, and **Move to
inbox** is the way out of it. Switching it off again takes the buttons away at once. The server
refuses a request to delete for good while it is off as well, so it is the choice that decides, not
only what is drawn.

To empty Spam or the bin, tick **All**, take the **Select all N** it offers, and press **Delete
forever**. The question then names the whole count, not the rows on the page. A folder is emptied in
the background, with the same progress indicator as any other action over a whole view, and a
conversation moved back to the inbox before the job reaches it is left alone. Only Spam and the bin
can be emptied this way; a search or a label cannot.

`#` presses **Delete**. With the switch on, that button is not there above a selection in Spam or the
bin, so `#` does nothing in those places; the flame, with its question, is the one way to delete a
selection there. With it off, `#` works in Spam as it does elsewhere, and does nothing in the bin,
which has no **Delete**.

## When opening marks a message read

By default a conversation is marked read the moment it opens. **Settings → Reading & writing →
Reading → Marking as read** has two other choices, for going through unread mail without deciding
about all of it at once:

- **After a few seconds** marks it read only once it has been open for that long — five unless you
  change it, at most 300. Close it or open the next one sooner and it stays unread, still in an
  **Unread only** list and still in the count.
- **Never** leaves read and unread to you: the buttons, `Shift`+`i` and `Shift`+`u`, a swipe.

The buttons and keys work the same whichever you pick. The setting is for this site; the Android
and iOS apps decide for themselves.

Archiving leaves unread mail unread, so mail you file from the list without opening it goes on
counting beside **Archive**. **When archiving → Mark as read**, on the same card, marks it read as it
goes: from the buttons, `e`, a swipe, a drop on Archive, **Select all** and **Send & archive**.
**Undo** makes it unread again. It holds for the Android and iOS apps as well. Filters that archive and snoozing leave it as it was, and no
[read receipt](#read-receipts) is sent, since you did not open the message.

## The message beside the list

Where an opened conversation goes depends on your workspace (see [Workspaces](workspaces.md)). With
a **Message** pane in it, the conversation opens there, beside or below the list, so you can read one
conversation and see the rest of the mailbox at the same time. Without one, the list and the open
message take turns on the same space, and the back arrow returns you to the list — how plMail always
worked, and what a phone or a window narrower than 1024 pixels does whatever the workspace.

With a Message pane, the list stays where it is when you open something. The open row is marked with
a tint and a bar on its leading edge, and the Message pane says *Select a conversation to read it
here* until you open one. The back arrow closes the message and leaves the list as it was.

The open message also stays put while you move around the list. Choosing another folder, switching
a category tab, turning the page, sorting or searching changes what the list shows and leaves the
conversation you were reading where it is, so you can look for the next one without losing this one.
No row is marked while the list shows a folder the message is not in, and the mark comes back when
you return to its folder. The back arrow then closes the message and leaves you on the folder you
switched to. With one pane at a time the message has covered the list, so choosing a folder closes
it and shows the new list, as it always did.

Opening a conversation by its own address — a bookmark, a link — with a Message pane in the
workspace shows the Inbox beside it, with the conversation marked if it is on that page.

**After a conversation leaves the list.** Archive, Delete, Move to, Snooze and Spam on an open
conversation take it out of the list it was opened from. What the pane shows then is up to you, under
**Settings → Reading & writing → Reading → Auto-advance**: **The list**, which is how plMail has
always worked and the default, **Next**, the conversation below it in the list, or **Previous**, the
one above. Below is the direction `j` goes, and in a list sorted newest first it is the older mail.
When there is no conversation in that direction, or the one you were reading is not on the list
beside it (you opened it by its address, or switched to another folder since), the list comes back.
Marking a conversation unread always goes back to the list: it stays in the list, and seeing it
there is usually the point. The keys that press those buttons (`e`, `#`, `!`, `b`, `v`) follow the
same choice. The buttons on a row, and the toolbar above a selection, do not open anything.

**Keys and ticked rows.** Beside the list a selection and an open conversation can be on screen
together. A key still goes to the selection first: `e` with two rows ticked archives those two and
leaves the conversation you are reading open.

## Who a message is from

A sender's name is whatever they typed, so a mail signed **PayPal** can come from anywhere. The
part they cannot choose is their address, so an open message prints it as large and as dark as
the name, and wraps it rather than cutting it off at the end, which is where the domain is.

**Replies go to …** appears under the sender when the message's Reply-To points at a different
organisation than its From address — the address your answer would actually go to. It is a line
of fact, not a warning: newsletters and ticket systems answer from somewhere else all the time, and
a warning on ordinary mail teaches you to ignore the one that matters. When plMail does think a
name is pretending to be somebody else, it says so in a banner above the message, as before.

There is no setting; this is on for everybody.

## Remote images

Pictures that a message loads from the sender's servers are blocked until you ask for them: a
picture fetched when you open a message tells its sender that, and when, you read it. A row above the
message offers **Show images**, for this message only; hold the pointer over it to see how many were
held back. The arrow beside it opens a menu with **Always show images from** the sender, which
remembers that sender for your account. A message whose images you showed keeps showing them when you
open it again, and the button is **Block images** then, which is kept too, also for a sender you
always show. For such a sender the menu has **Stop always showing images**. Scroll down, and the
button moves beside the message's date. All of this is yours alone: in a shared mailbox, the other
members decide for themselves. Mail you sent yourself shows its pictures without asking.

Some senders never use the same address twice: Stripe's receipts come from
`invoice+statements+acct_…@stripe.com`, a new one each time. For those the menu also offers
**Always show images from everyone at** the sender's domain. It is not offered for gmail.com,
outlook.com and the other providers where anybody can have an address, because everyone at those
domains is everyone.

**Settings → Reading & writing → Reading** lists every sender you trusted, under **Senders whose
images always show**, each with its own remove button and **Remove all** above them. The field
above the list adds entries by hand, several at once if you separate them with commas or spaces.
The list is folded behind its count until you open it, and stays the way you left it. An entry can
be:

- an address, `news@example.com`;
- a whole domain, `*@example.com` (or just `example.com`), which is exactly that domain and not
  its subdomains;
- a pattern, `invoice+*@stripe.com`, where each `*` before the `@` stands for anything. It trusts
  Stripe's receipts without trusting everything else Stripe sends. The part after the `@` is
  never a pattern.

When several entries trust a sender, **Stop always showing images** removes all of them, so the
pictures really stop; when one of them is the sender's whole domain, it says so.

Shown pictures always come through plMail, and only over an encrypted connection: a picture the
mail links as `http://` is fetched as `https://`. The rare host that cannot answer that way leaves
an empty box.

**Settings → Reading & writing → Reading**, **Always show remote images**, turns the question off for every
sender. It is off until you turn it on. Senders can then tell that you opened their mail, but not
your address: the pictures are fetched by plMail and passed on to you, never by your browser. The
senders you trusted one by one are kept either way, so switching it off again brings back exactly
the list you had. A config backup carries the choice.

Mail in **Spam** stays blocked whatever you choose, trusted senders included: a message filed as
spam is your provider doubting it comes from who it says, and **Show images** is still there to
load one message's pictures by hand.

## Sender pictures

The circle beside each sender shows a picture where plMail has one, and the sender's initial where
it does not. In the order plMail looks:

1. **Somebody on this server** shows the picture they gave that account, if they gave it one (see
   [Picture](accounts.md#picture)), and otherwise the profile picture they chose for themselves.
2. **One of your contacts** shows the photo on their card, whether you added it here or it came from
   your CardDAV, Google or Outlook address book.
3. **A company's logo** (BIMI), the one its domain publishes for its mail. Only on a message your
   mail server said really came from that domain, so a forged sender never wears it, and only for a
   domain whose DMARC policy tells servers to refuse forgeries. plMail does not check the trademark
   certificate Gmail and Apple Mail ask for, so some logos show here that they would not show.
4. **Gravatar or Libravatar**, the picture a person chose on one of those services. A domain that runs
   its own Libravatar server is asked first.
5. **The sender's website icon**, the largest icon their site declares. Never for addresses at mail
   providers such as Gmail, whose icon would say nothing about the person.

The first two are already on the server and are always shown. The other three are looked up on the
internet, and only if the administrator allows it under **Admin → Sender pictures**. Then
**Settings → Reading & writing → Reading → Sender pictures** has a switch for each. Company logos and
website icons start on, since they come from the sender's own domain, which already knows it sent
you mail. Gravatar starts off: it would send a hash of every address you hear from to a company
that is neither you nor the sender.

Nothing is fetched while you read. The lookups run in the background, once per sender for everybody
on the server, and a picture they find replaces the initial on screen as it arrives. What they find
is re-checked about once a month, and senders who have not written for half a year are forgotten.
Your browser never contacts any of these services; the pictures come from plMail.

Your own picture can go the other way. When the administrator serves Libravatar, **Settings →
Profile** has a **Share my picture through Libravatar** switch, off until you turn it on. Turned on,
mail programs and websites that use Libravatar show the picture you chose here beside your
addresses. Anybody who knows one of your addresses can then fetch it.

Mail in **Spam** or **Trash** never starts a lookup. Asking a spammer's domain for its logo would
tell them the address is read, the same thing a remote image would.

## Snooze

Snoozing is archiving with a timer. The conversation leaves the Inbox now — at the provider too,
not only in plMail's view of it — gains the Snoozed label, and comes back when its time is up. The
clock button is on every row and in the toolbar of an open conversation; above a selection it is
under **More**.

The menu offers **Later today**, **Tomorrow**, **This weekend**, **Next week**, **Pick a date and
time**, and **Unsnooze** on something already snoozed. Later today is 18:00 and is offered only
while that is still ahead; the other three land at 08:00 on the next day, the coming Saturday and
the coming Monday. All four are computed in your browser, because the server never sees a timezone
for the session and would otherwise resolve "tomorrow morning" to wherever the container thinks it
is.

`app:mail:wake-snoozed` runs every minute and is what brings conversations back. A woken
conversation is marked **unread** — that is the point of the feature, since a thread returning in
the state you left it in is one you have already learned to scroll past. The read state it had is
genuinely lost.

With [conversation view off](#single-emails-instead-of-conversations), snoozing snoozes that one
email: it leaves the Inbox with its own wake time, and the rest of its conversation stays. Snoozing
in the conversation list snoozes every email of it. **Unsnooze** takes off everything that put the
email away, so an email that is snoozed because its whole conversation is brings the whole
conversation back.

An open snoozed conversation says so under its subject: **Snoozed until** and the day and time it
comes back, with **Change**, which opens the snooze menu, and **Unsnooze**. The clock button in its
toolbar is shown pressed. An email snoozed on its own shows its own wake time.

The **Snoozed** row in the sidebar appears with the first snooze and goes when the last one wakes,
in every open tab and without a reload — whether the snooze was made here, in another tab or on
the phone, and whether it is a whole conversation or one email.

The Snoozed list is ordered by the conversation's last message, like every other list, rather than
by wake time.

## Pinning

A pinned conversation stays at the top of every folder or label list it is in, above a thin line,
whatever the list is sorted by. Pin one with the thumbtack beside the star on its row, the same
button in the toolbar of an open conversation, `p`, a swipe (if you choose Pin for one in
**Settings → General → Layout & controls**), or **Pin** under **More** above a selection. The same
click takes the pin off.

Pinning moves the row up at once and leaves the rest of the list where it was, so you can carry on
from the row you were at.

With [conversation view off](#single-emails-instead-of-conversations), a pin is the email's: only
that email goes to the top. Each view shows the other's pins. A conversation with a pinned email
in it is pinned in the conversation list, and a pinned conversation puts its newest received email
(not your reply) at the top of the email list. Taking a pin off takes off everything that pinned
that row: unpinning a conversation unpins its emails, and unpinning an email that is at the top
because of its conversation unpins the conversation.

**Settings → Inbox → Message list → Pinned conversations** has three choices:

- **Remind me at**, 20 unless you change it, counted across all your accounts. Past it, pinning
  asks whether you want to pin another one, with a link to this setting. It never refuses. 0 turns
  the reminder off.
- **Pins last**: forever, or a number of days. A pin that runs out leaves the top on its own.
  Changing this affects new pins only.
- **Keep the pin when a conversation is moved**, on unless you switch it off. Archiving counts as
  moving. Moving to the bin or to spam always takes the pin off, and Undo puts it back.

A pin belongs to plMail and is never written to the mail server: IMAP, Gmail and Outlook have
nothing it could be stored as. Moves another mail program makes never take a pin off.
`app:mail:unpin-ended` clears pins that have run out every 15 minutes, which is how the apps hear
of it; the web lists stop showing them at the top the moment they end.

## Attachments

Attachments show as chips under the message, with a preview for images. Clicking one downloads it;
only images are ever served inline, so email-supplied HTML can never run on plMail's own origin.

**A file is an attachment unless the message shows it in place.** A picture the message's HTML
embeds by its `cid:` stays in the text; every other part is listed as a chip, whatever the sender's
mail program marked it as. Apple Mail marks the files it attaches as "inline", and before #753 those
were shown nowhere.

**A PDF opens in a reader** instead of downloading — pages, zoom, and the download button still
there in the toolbar. The document is drawn by plMail's own code in your browser rather than handed
to the browser's PDF plugin, which is what keeps the rule above intact: the file is still served as
an attachment, and nothing in it gets to run on plMail's origin. Nothing is sent anywhere to make
this work; the reading happens on your machine.

**Fill window** in the reader's toolbar makes it take up the whole browser window — not the
screen, so your tabs and the browser's own bar stay where they are. The dialog's title row goes
away and the reader's toolbar, which names the file anyway, becomes the only header, with its own
close button. Press it again to go back. The reader remembers the choice on that device. On a phone
the reader already fills the screen and the button is not shown.

**A PDF with a password asks for it.** Payslips and bank statements often arrive locked; the reader
shows a password field where the pages would be, and **Open** draws them. A wrong password says so
and asks again; **Cancel** leaves the document closed, with the download button still there. The
password is used in your browser to open the file and goes nowhere else — it is not sent to the
server. The reader keeps it while it is open, so the document can be signed or unlocked without
typing it again, and forgets it when you close the reader: opening the same PDF again asks again.
A PDF that only forbids printing or copying opens without asking.

**Download unlocked** (the open padlock in the toolbar) saves the same file with its protection
taken off: no password to open it, and nothing it forbids. It is offered for every protected PDF,
including one that opened without a password but forbids printing or copying — plMail ignores
those restrictions, so you can always print what you were sent. The copy is made in your browser.

### Signing a PDF

**Sign** in the reader's toolbar opens a pad. Draw your signature with a mouse, a trackpad or a
finger — the grip on the pad's top edge drags it taller when a trackpad stroke keeps running off it
— and press **Place on page**: the signature then follows the pointer over the pages, and a
click puts it down there, centred on the click. Esc puts it back without placing it, and Enter puts
it in the middle of the page you are reading. Once placed it can still be dragged, the corner handle
resizes it, and the × removes it. Then either **Reply with signed copy**, which opens a reply with
the signed file already attached, or **Download signed copy**.

**Text** in the same toolbar places a line of typed text the same way — a date beside the signature,
a place, a name in capitals. **Today's date** fills in the date in the format of the language plMail
is shown in. Text lands at about the size of a form's own print. Each placement adds to the page
rather than replacing what is there, so a signature and a date can sit side by side, and the signed
copy carries all of them. Like the signature, the text is drawn into the page as a picture: it reads
and prints like text, but cannot be selected or searched in the signed copy.

Two things are worth being plain about.

**This is a visual signature.** It is a picture of your name drawn onto the page, exactly as if you
had printed the document, signed it and scanned it back in — and it is worth precisely as much as
that is. It is not a digital signature in the cryptographic sense: there is no certificate, nothing
is registered anywhere, and it does not prove the document was unaltered afterwards. If you have
been asked for a *qualified* electronic signature, this is not it.

**The document never leaves your browser to be signed.** The stamping happens on your machine, and
plMail's server only sees the result if you choose to reply with it. Nothing is uploaded to a
signing service, because there is no signing service.

**Save it once instead of drawing it every time.** Settings → Profile has a pad beside your picture;
draw your signature there and the reader gains a **Use saved signature** button that places it
without asking you to draw again. It is stored as an image belonging to you, served only to you, and
you can remove it from the same place. It changes nothing about what the signature *means* — it is
the same picture of a name either way.

**A PDF with a password can be signed once it is open.** The reader already has the password you
typed and uses it. **Keep the password on the signed copy**, beside the two buttons, is ticked to
begin with: the copy you reply with or download then opens with the same password, which the sender
knows because they chose it. Untick it to send a plain PDF instead. Either way nothing inside the
signed copy is restricted. A PDF that only forbids printing or copying is signed like any other, and
the signed copy is a plain PDF: those restrictions are ignored. Signing before the password has been
given is not possible — the reader asks you to open the PDF first.

**Save to** on an attachment pushes it out to a connected service — see
[Files and integrations](integrations.md). This works for Gmail and Microsoft messages whose
attachment has never touched plMail's disk; it is materialised on first access.

### Documents, spreadsheets, presentations and archives

**Word, Excel, OpenDocument, RTF, CSV and text files open in a viewer** too: `.docx`, `.xlsx`,
`.odt`, `.ods`, `.rtf`, `.csv` and `.tsv`, and plain text of any kind — `.txt`, a log, Markdown,
JSON, a calendar or contact file as its source. A document is drawn as a page, with its headings,
bold and italic, colours, lists, tables, links and pictures; a spreadsheet as a grid with column
letters and row numbers, its values shown the way the spreadsheet showed them — dates as dates,
amounts with their currency, percentages — and a tab for each sheet at the foot. A formula shows
its result, as it does in the spreadsheet itself. **Fill window** works as it does for a PDF, which
helps with a wide sheet.

The file is read by plMail on your server, not in your browser, and nothing is sent anywhere else.
What reaches your browser is a page plMail wrote, with every word of the file in it as plain text,
so nothing in a document — no macro, no script, no link that is not a web or mail address — can do
anything. Fonts and type sizes are not carried over: the page is set in plMail's own type, so it
reads the same whatever fonts the sender had. Headers, footers, footnotes, comments, charts and
spreadsheet pictures are left out.

**What the viewer cannot show it says so**, and the download button is still there. That is the case
for the old Word and Excel formats (`.doc`, `.xls`), which stay downloads, for a file that turns out
not to be what its name says, and for one over 32 MB. A long document shows its first 5,000
paragraphs, and a sheet its first 1,000 rows and 100 columns, with a line above saying it is the
beginning; download the file for the rest.

**Presentations** (`.pptx`, `.odp`) open as the text of their slides, one card per slide: the title,
the bullet points, text boxes, tables and pictures, and the speaker notes under each. It is what the
slides say, not how they look — no layouts, backgrounds or animation. Hidden slides are left out and
the others keep their numbers. Charts and SmartArt are not shown.

**An archive shows what is inside it** — `.zip`, `.rar`, `.tar`, `.tar.gz` and `.tgz`: its folders
and files as a tree, with each file's size and date, and how many files there are and how much they
hold unpacked. Nothing is unpacked to do this — the list is read from the archive's table of contents
or file headers — so even an archive with a password lists, with a padlock on the files it protects.
Only a RAR archive made with "encrypt file names" shows nothing but that it is password-protected.
A `.tar.gz` has no table of contents and has to be decompressed to be listed; a very large one is
listed up to a point and says "at least" in front of its totals. The extra `__MACOSX` folder and
`.DS_Store` files that a Mac adds are left out. Files cannot be opened one by one from the list;
download the archive for that. `.7z`, `.tar.bz2` and `.tar.xz` archives and the old PowerPoint format
(`.ppt`) stay downloads.

A file name too long for its chip is cut short; hold the pointer over it to read the whole name.
A chip uses the width the row has before it cuts anything.

## Composing

**Compose** opens a window docked at the bottom right. Replying from inside a thread opens the
editor at the foot of the conversation instead, on a wide screen; below that it falls back to the
dock. Either way the window offers rich text, contact autocomplete on the address fields, and a
**From** selector listing every active account and every sending alias on it. A reply opens on the
address the mail was sent to; see [Accounts and aliases](accounts.md#sending-aliases).

**Drag the window's top-left corner** to make the docked window bigger or smaller; double-click the
corner for the standard size again. The size is kept **on this device**, in the browser, so the laptop and the large screen beside it can each have
their own. On a phone the window always fills the screen.

Autocomplete only ever offers **your own** harvested contacts. On an install with more than one
person, nobody's correspondents are visible to anybody else, and an address belonging to another
account cannot be put on your draft by any route.

**Double-click a recipient** to correct it: the address goes back into the field, Enter puts the
fixed one where the old one was. Leaving the field without pressing Enter puts it back as it is.

**Copy recipients** by selecting their chips (a click, Shift+click, or Ctrl+A in an empty field)
and pressing Ctrl+C: they go to the clipboard as `Name <address>; address`, which other mail clients
read. Ctrl+X does the same and removes them, so a list moves from To to Bcc with a cut and a paste.

**Drag a recipient** from one of To, Cc and Bcc onto another to move it there; a contact keeps its
name. With a mouse or a pen: on a touch screen, cut and paste the address instead.

A list of addresses pasted into **To**, **Cc** or **Bcc** becomes one recipient per address,
whether it is separated by semicolons, commas, new lines or spaces, and with or without names
(`jo@jo.fr; Ann <ann@example.org>`, `jo@jo.fr jo2@jo.fr`). A space inside a name does not split
it. An address already on the field is not added twice, and a
piece that is not an address stays in the box, reported, for you to correct.

**Mail to Bcc only** — To and Cc left empty, everybody in Bcc — goes out with
`To: undisclosed-recipients:;`, the way other mail programs send it: the recipients see that the
list was hidden rather than an empty To, and spam filters that count a missing To against a mail
have nothing to count. There is no need to put your own address in To for that.

**Attach files** takes files from your machine, up to **150 MB per file**; how large the whole
message may be is the sending account's to say (see below). **Attach from a
service** opens the file picker for any connected service plMail can download from.

Files dragged from your computer onto the compose window are attached the same way. A picture
dropped on the text goes into the text; dropped anywhere else on the window, it is attached.

Drafts save themselves two seconds after you stop typing, and a draft is created once there are at
least five characters of body **or** a subject — a subject typed on its own is worth keeping.
Closing the window, popping it out, or attaching a file all force a save first. Below that
threshold, leaving the page interrupts rather than losing what you typed. The trash button in the
compose window genuinely deletes the draft rather than closing the window on top of it.

A draft you have open here and delete somewhere else, in another browser or on your phone, closes
here too, with a note saying so. If the window holds text that had not been saved yet, it stays and
the text is saved as a new draft; files attached to the old one are gone with it.

**Send** asks first, in the window, when the message has no subject, no text, a template blank
still open, or **mentions an attachment that is not there**: "attached", "ci-joint", "pièce
jointe", "Anbei", "附件" and their kin in the subject or in what you wrote, with no file attached.
The quoted original is not read, so a reply to a mail that had an attachment does not ask. All the
reasons come as one question, and **Send anyway** sends.

On a phone the toolbar wraps rather than scrolling out of reach, and the send pill moves up into the
window's header, where the old button used to be.

### How large a message can be

How much one message can carry is up to the account it is sent from, not a number of plMail's.
plMail asks each account once a week, in the background, and keeps the answer:

| Account | Where the limit comes from |
|---|---|
| Your own mail server (IMAP or POP3 with SMTP) | the `SIZE` its SMTP server announces, read before signing in |
| Gmail | the `SIZE` Gmail's SMTP server announces, about 35 MB |
| Outlook, over **Send over SMTP** | the `SIZE` Outlook's SMTP server announces |
| Outlook, over Microsoft Graph (the default) | **4 MB**, Microsoft's limit for a message sent this way |
| JMAP | the largest upload the server takes (`maxSizeUpload`) |

The limit counts the message as it goes out. Attachments travel encoded, which makes a file about a
third larger, so 25 MB of files is a message of about 34 MB.

**Once a message gets close, the window says so**: below the text, "About 30 of 35 MB". Over the
limit, the line says by how much, and **Send** refuses with the same words instead of sending
something the server would turn away. For Outlook over Graph it also points at **Send over SMTP**,
under **Settings → Accounts**, which takes far larger mail.

A server that announces no number, or cannot be reached, holds you to none: the message is sent,
and if the server refuses it after all, the conversation says **Not sent: too large for this
account**. A server can also hold one person to less than it announces for everyone; that, too,
shows only when it refuses.

A single file can be up to **150 MB** — Exchange Online's largest — so no file an account could
send is refused before it is uploaded.

### Reply and Reply all

**Reply** answers the sender, or the **Reply-To** address when the mail names one. **Reply all**
answers the same person and puts everyone else the mail went to, in **To** and **Cc**, into
**Cc**. Your own addresses are left out: your aliases, and the address the mail reached you at.

**Reply all is offered only where it adds someone.** On a mail that went to you alone, or to you
twice under two of your own addresses, it would build the same reply as **Reply**, so it is not
shown. Where it is offered, a reply written inside the conversation opens with its address fields
unfolded, so you can see who is copied in before you send.

Which of the two comes first is yours to choose, under **Settings → Reading & writing → Compose →
Default reply**: **Reply**, the default, or **Reply all**. It changes the order, at the foot of the
conversation and in a message's **⋮** menu; the other answer is always beside it. The keys stay
what they say: `r` replies, `a` replies to all.

### Pasting text

A paste keeps what you copied and drops the page it came from. Bold, italic, underline,
strikethrough, superscript and subscript, text colour, highlighting, font and size come along,
whether the source app marks them with tags, inline styles or a stylesheet of its own (Google Docs,
Word, Pages and TextEdit do it each a different way). The source page's layout does not: margins,
line spacing, widths, its stylesheet and class names, and plain black text or a white background,
which would stay black on a dark screen. Lines that sat directly under each other in the source stay
that way, and an empty line stays one empty line.

Some apps also put a picture of what you copied on the clipboard. When there is text, the text is
pasted; the picture is used only when it is all there is, such as a screenshot, and then goes into
the body like any other image.

**Paste as plain text** in the formatting bar pastes only the words, one line per line, in the
formatting where the cursor is. On a keyboard, Ctrl+Shift+V (⌘⇧V on a Mac) does the same.

### Quoting something yourself

**Quote** in the formatting bar sets the chosen lines off with a bar at their left: somebody's words,
or a text you are passing on. With nothing selected it takes the line the cursor is in. Press it
again inside the quote to take the bar off, and press Enter on an empty last line to go on writing
below it. On a keyboard it is Ctrl+Shift+9 (⌘⇧9 on a Mac). In the plain-text copy of the mail those
lines start with `>`.

### Emoji

The smiley opens the full Unicode set, with categories, search, skin tones and the ones you have
used recently. Picking one inserts it where the caret was.

It **only** ever inserts on a pick. Typing `:)` or `:smile:` leaves `:)` and `:smile:` in the
message, byte for byte — plMail does not rewrite what you type into pictures.

Search is in the language the window is in, because the emoji data is shipped per locale rather than
fetched. Both the data and the colour emoji font are served by plMail itself; nothing is loaded from
a CDN at runtime, so the picker works on an install with no outbound internet access at all.

### Images in the message

The image button, a paste, and a drag-and-drop onto the editor all do the same thing: the picture
goes **into the body**, where you placed it, rather than beside the message as an attachment. Same
150 MB ceiling as an attachment, and only images — anything else is refused with a reason on the
status line.

Inline images travel as `cid:` parts of the message, which is what every mail client can resolve, so
the recipient sees the picture rather than a broken link back into plMail. They are not attachments
and are not counted as any: a message whose only picture is one you placed in the body carries no
paperclip.

### Sending images smaller

Photos from a phone are several megabytes each, and a few of them make a message most people did not
mean to send that big. As soon as the draft holds an image, attached or in the body, an **Image
size** row appears above the attachments: **Original**, **Large** (2048 pixels on the longest
side), **Medium** (1280) and **Small** (800), with the size of the whole message beside it.

Original is where it starts, so nothing gets smaller unless you pick a size. The size you pick
applies to every image in the draft, and to images you add afterwards. Files that are not images are
left alone, and so is an image that is already smaller than the size you picked, or a GIF, an SVG
or a HEIC photo. You can change the size, or go back to Original, until you send: plMail keeps each
picture as you uploaded it, and scales from that every time.

Your browser does the scaling, and that works in an encrypted draft too. It turns a phone photo the
right way up first, and the smaller copy keeps none of the photo's metadata, so its GPS position
does not go out with it. Original sends the file exactly as you uploaded it.

Once something is smaller, the row says how much: the message's size before and after, for example
"14.5 MB → 1.7 MB".

**Adjust** (the sliders button beside the sizes) sets size and quality apart. **Longest side** goes
from 640 to 4096 pixels, or **Keep each photo's own size** compresses the photos without making them
smaller. **Quality** goes from 40 to 100 %, with a line under it saying what that looks like. The
presets use 85 %. While you move the sliders, the panel estimates what the photos will come to; the
exact sizes show once you **Apply to all images**. Numbers that match a preset select that preset;
anything else shows as its own **Custom** choice in the row, with its numbers beside it ("1600 px · 70 %"),
and applies to images you add later in the same way. Quality applies to JPEG and WebP; PNG images
are lossless and only get smaller with their pixel size.

### Resizing, cropping and turning a picture

Click a picture you placed in the body to select it. A frame with four handles appears around it,
and a bar under it:

- Dragging a corner handle sets how wide the picture is shown, and it keeps its shape. That is all
  it does: the picture keeps its pixels.
- **Small**, **Medium** and **Large** set how many pixels this one picture goes out with — 800,
  1280 or 2048 on its longest side, like the same choices in the **Image size** row — and
  **Full size** sends it as you uploaded it. They change the file, not how big the picture is
  shown. A picture without a size of its own goes out at the row's; picking a size in the row
  later applies it to every picture again.
- The two arrows turn the picture a quarter turn left or right.
- **Crop** opens the whole picture in a window of its own. Drag the frame or its corners over the
  part to keep, then press **Crop**. **Whole picture** takes the crop away again.

The recipient sees the picture at the width you chose, and gets only what you kept: a cropped or
turned picture is a new picture, not the old one with part of it hidden. The width is only how big
the picture is shown; how many pixels go out is the picture's own size, else the **Image size**
row's (see [Sending images smaller](#sending-images-smaller)). plMail keeps the picture as you
uploaded it until you send, and makes each change from that, so a crop can be widened again and a
picture made Small can go back to Full size without losing sharpness. Ctrl+Z (⌘Z on a Mac) takes
back a change like any other.

Press Escape, or click anywhere else, to let go of the picture. Pictures in a quoted message and in
your signature are not edited here, nor are GIF, SVG and HEIC pictures.

### Links

The link button opens a small panel with a **URL** field and a **text** field, the text prefilled
from whatever you had selected. A bare `example.com` is understood and stored as `https://` — it is
not a path inside plMail. Only web, mail and telephone addresses can be linked; anything else is
refused there and then rather than being quietly dropped when the draft saves.

Clicking a link already in the editor shows the panel's other face: the address, and **Open**,
**Change** and **Remove**. It dismisses on Escape, on a click outside, and as soon as the caret
moves off the link.

### Email links

A `mailto:` link opens plMail's own compose window, with whatever the link carries: the recipients
in **To**, **Cc** and **Bcc**, the **subject**, and the **body** above your signature. Nothing is
saved until you type, as with any new message, so a link opened by mistake leaves no draft behind.
A link that tries to set anything else, such as the sender or the conversation it answers, is
opened without it.

- **In a mail you are reading**, clicking a `mailto:` link opens the window in the dock instead of
  your computer's mail program. Ctrl- or ⌘-click, or the link's own menu, still does what the
  browser does.
- **On other websites**, links go to plMail once this browser is told to send them there:
  **Settings → Reading & writing → Compose → Email links → Use plMail**. The browser asks you to confirm,
  by the address bar; **Allow** there also makes plMail the default, and plMail is not told whether
  you said yes. Each browser and each device is set on its own, and the browser's own settings are
  where it is changed or undone (in Chrome, `chrome://settings/handlers`; in Firefox,
  **Settings → Applications → mailto**). Each link opens plMail in a new tab: a website cannot bring
  a tab that is already open, a pinned one included, to the front.
- **plMail installed as an app** in Chrome or Edge offers itself for email links without that
  button. A link opens in the plMail window that is already open, in its dock, instead of in a new
  window. Links from other programs reach the app only once it is the system's default mail
  program, and a web app cannot ask the system for that; inside the app, **Email links** shows the
  steps for your system in place of the button (on a Mac: Mail → **Settings → General → Default
  email reader** → plMail; on Windows: **Settings → Apps → Default apps** → MAILTO → plMail).
- **The Android and iOS apps** take email links as any mail app does; see
  [Clients](clients.md).

If you are signed out, the link goes through the sign-in and the window opens afterwards.

### Signature

Signatures live in **Settings → Signatures**. Each account has one, and any of its sending addresses
can override it. Three states matter, and they are not the same:

| State | What that address signs with |
|---|---|
| **Inherits** | The account's signature. This is what an address does until you say otherwise. |
| **Its own** | Whatever you wrote for that address, instead of the account's. |
| **Deliberately nothing** | Its own signature, left empty. The address signs with nothing even though the account has one. |

The last two are both "an override"; the difference is whether the override is empty. That is why an
empty box is not read as "inherit" — a personal alias that signs with nothing on a work mailbox that
signs with a block is the whole reason the setting exists.

**A different signature for replies.** Under the account's signature, **Signature for replies** has
the same three states: replies sign like new mail until you choose **Use a different one**, which
opens an editor with a copy of the account's signature to shorten; left empty, replies sign with
nothing. **Sign like new mail** goes back. It takes the place of the account's signature in replies,
so an address with a signature of its own keeps that one for replies too. Changing **From** in a
reply swaps in the reply signature of the new address, and **Insert signature** inserts it.

**Your organisation's signature.** With team features on, an administrator can set a signature
preset for everyone or for a group you are in, filled in with your name, the sending address and
the job title and phone number from **Settings → Profile**. Where you set no signature of your own
you sign with it. If the policy **Edit signature** is off for you, you always sign with it, and the
compose window says **Signature set by your admin**. See
[Admin](admin.md#templates--signatures).

In the compose window the signature is inserted for you, above the quoted text, on a new message and
a reply, with an empty paragraph in front of it so the caret starts in the writing space rather than
inside the sign-off. A **forward** is deliberately unsigned — its content is the mail being passed
on, and the caret starts in the **To** row, since the recipient is the one thing a forward cannot
leave without; **Insert signature** adds the block when you want it. That button replaces the block
in place instead of adding a second one, and so does changing the **From** account: the signature
block is swapped and a paragraph you have already typed survives the change.

**A signature you already have as HTML** — from a generator, a brand guide, another mail client —
goes in through the **HTML** view of the editor. **Rendered** and **HTML** above the field switch
between the two: HTML is the signature as source, to paste or edit; Rendered is the signature as it
will be stored. Switching to Rendered is not the browser drawing what you pasted. The source goes to
the server, through the same clean-up every signature is saved through, and what comes back is what
you see — so the rendered view cannot look better than what recipients get. A line under the editor
names anything that was taken out: typically a `<style>` block and the `class` attributes that
pointed into it, since most mail clients ignore both. Put the styling on the elements themselves
(`style="…"`), which is kept. Saving from either view stores the same thing.

**A picture of your own** — a logo, a photo — goes in with the picture button in the editor's bar,
by dropping it onto the editor, or by pasting it. PNG, JPEG, GIF and WebP work. It starts 240 px
wide (less if it is smaller). Click it for the same tools as in the compose window
([Resizing, cropping and turning a picture](#resizing-cropping-and-turning-a-picture)): drag a corner to make it bigger or smaller, turn it
a quarter either way, or **Crop** it. One thing is different from the compose window: there are no
**Small … Full size** buttons, because in a signature the file follows the width you give the
picture. It is stored at twice that width, for sharp screens, and never larger than it came. A
signature goes out with every mail, so a logo you make small also weighs little. Every edit starts
from the picture as you added it, so a crop can be widened again until you save; after saving, the
saved picture is where the next edit starts. A GIF goes in as it is and cannot be edited.

A picture is kept under 256 KB, at a lower quality and then a smaller size if it has to be, and
all the pictures of one signature together under 768 KB. One that cannot be brought under that is
not added, and a message says so.

**Images in a signature are stored in the signature.** A picture referenced by address
(`<img src="https://…">`) is fetched when you render or save and kept inside the signature
itself. It then travels with every mail as an attached inline image — the recipient sees your logo
without being asked to load remote content, and it keeps working after the web address stops. An
image stays a plain reference instead when it cannot be fetched over https, is not a PNG, JPEG, GIF
or WebP, or is larger than 256 KB (768 KB for one signature in all); the line under the editor
counts those, and they do not show in the editor, which loads no images from elsewhere.

Writing inside a conversation gets a **reduced header**: the **To** field itself, typable, with
From, Cc, Bcc and the subject folded away behind the chevron beside it. Replying rarely means
retargeting — but forwarding always does, and the recipient is the one thing a forward is missing,
so the field is the first thing under the caret rather than a line of text describing it.

A forward carries the original's attachments with it, already attached and removable like any
other. Pictures that are part of the body stay in the quote, in a forward and in a reply alike; a
reply does not carry the attachments.

A forward opens with the original folded behind the **show quoted text** pill. If you would rather
see it spread out from the start, **Settings → Reading & writing → Compose** has the switch — folded stays
the default, and either way the quote counts as the message's content: sending a forward without a
word of your own above it is not questioned as an empty mail.

The folded quote is one block: the cursor stays outside it, and there is always a line above it to
write in, however much you delete. To take the quote out, click the **×** in the **show quoted
text** chip (Ctrl+Z puts it back), or unfold it and delete what is in it.

### Always Bcc

To send a copy of every mail to another mailbox of yours (as a backup, or as proof it left), set
**Always Bcc** under **Settings → Reading & writing → Compose → Compose defaults**. Each account is a
row there with a one-line summary; open it to set its list. Addresses are added as chips, with the
same contact suggestions as the compose window, up to ten per list, and each change is saved at
once.

Below that, **Addresses that differ** lists only the sending addresses that do not follow their
account. **Add an exception for…** picks one. Its Always Bcc can then be **Same as account**, or
**Its own list**, which may be empty so that mail from that address is not copied at all. **Remove
exception** puts the address back to following its account in everything.

The addresses go into the **Bcc** row when the compose window opens, on a new message, a reply, a
reply-all and a forward. You can see them there and remove one for a single message. An address the
message already goes to in To or Cc is not added again, and an address is never copied to itself.
Changing **From** replaces the old address's copies with the new address's. An address you typed into
Bcc yourself stays. A draft you open again keeps the Bcc row it was saved with.

The JMAP identities carry the same list as their `bcc`, so the apps can copy mail to the same places.

### Reply-To

To have replies go somewhere other than the address you send from, click **Reply-To** at the end of
the **From** line. A row opens under From where you add one or more addresses, the same way as in
To. The mail goes out with them as its Reply-To. Nobody is sent anything through that row. While it is
empty it shows the From address in grey, which is where replies go then.

For an address that should always do this, such as a shared address whose answers belong in your
own mailbox, set **Reply-To** under **Settings → Reading & writing → Compose → Compose defaults**.
It works like [Always Bcc](#always-bcc): a list per account, and under **Addresses that differ** an
address can use the account's list, its own, or none. The row then opens already filled on a new
message, a reply and a forward. You can change or empty it for a single message, and changing
**From** swaps in the new address's Reply-To. A reply never takes over the Reply-To of the mail you
answer.

The JMAP identities carry the same list as their `replyTo`.

### Send & archive

When you answer a conversation, the chevron beside **Send** also offers **Send & archive**: the reply
goes, and the conversation leaves the Inbox for **Archive**. A forward offers it too when you opened
it from a conversation, and archives the conversation it forwards. A new message has nothing to
archive and does not offer it.

The conversation is archived **once the mail has actually gone**, not when you press the button. For
as long as **Undo send** holds it, it is still in the Inbox, so an undo leaves it where it was, and a
send that fails archives nothing. A new mail that arrives in the conversation in the meantime stays in
the Inbox. In a mailbox shared with you, it is offered when you may organize its mail.

If you archive after most replies, make it the button itself under **Settings → Reading & writing →
Compose → Send button on replies**. The pill then reads **Send & archive**, and plain **Send**
moves into the chevron's menu, so both are always one press away. On the keyboard,
Ctrl+Enter (⌘+Enter on a Mac) does what the pill does, and Ctrl+Shift+Enter (⌘+Shift+Enter) does the
other one; each button has its key printed on it, the one you chose if you changed it. A
**scheduled** send never archives.

### Scheduled send

The chevron beside **Send** opens **Send later**: *Tomorrow morning* (08:00), *Tomorrow afternoon*
(13:00), *Monday morning*, and **Pick date & time** for anything else. Tomorrow-is-Monday drops the
third, because a menu offering one instant under two names is a menu you have to check.

Every time is read on **your** clock — the timezone and the 12-or-24-hour format from
**Settings → General → Language & region**, not the browser's — and the menu says which zone it means. A laptop still on
another continent's time does not move your morning.

The floor is **one minute**: below that, "schedule" is "send" with a worse undo, and the picker
refuses it in the window without a round trip. The ceiling is **30 days**, the same limit JMAP
clients are told about, so the web window and a phone cannot disagree about what was allowed.

A scheduled message is a draft that is being held. It says so on its row in **Drafts** and on the
draft's row inside a thread — *Scheduled …* — and **Cancel scheduled send** is on that row's menu.
The toast has faded long before anybody goes looking, which is the point of putting it there. A
cancel is visible on every other device too, not just the one that made it.

### More options

**More options** — the **⋮** beside the toolbar — carries the three things that change what the message *is* rather
than how it looks:

- **Priority** — *No priority*, *Low*, *Normal* or *High*. "No priority" is distinct from "Normal":
  an untouched message says nothing about its urgency and carries no priority headers at all.
- **Request read receipt** — see below.
- **Plain text mode** — drops the formatting and sends a plain-text message. It warns first, and
  only when there is formatting to lose. It is reversible while the window is open; once the draft
  has been saved as plain text the formatting is gone for good.

**Encrypt** sits in the same menu, disabled, and says why: there is no encryption yet. It is named
rather than hidden because a lock icon that does nothing is the one lie a mail client must not tell.

### Arranging the buttons

The buttons after **Send** can stand in any order. **More options → Arrange buttons** shows all of
them, on as many lines as it takes, with a dashed outline: drag one to where you want it, or give
one the focus and move it with the arrow keys. **Done** keeps the order, **Reset** goes back to the
order they came in, and Escape leaves everything as it was. While you are arranging, pressing a
button moves it rather than doing what it does. The order is yours, in every compose window and on
every device you sign in from, and buttons that do not fit still fold into **⋮** from the right
end of your order.

## Read receipts

A read receipt is a message that goes back to the sender saying their mail was displayed. plMail
does both directions, and the receiving direction is the one worth reading carefully — it is a
privacy setting, not a convenience.

### Asking for one

**Request read receipt** in the compose window's more-options menu. The request names the address
you are sending **from**, alias included, rather than the account: a receipt has to come back to the
address that asked, or nothing on the way in can match it to the message.

When one comes back, the message in **Sent** gains **Read at …**. The receipt itself is marked read
and taken off the Inbox rather than being deleted, so it is there if you want it and not in your way
if you do not.

### Being asked for one

**Settings → Reading & writing → Compose → Compose defaults**, per account, and for any address under **Addresses that differ**. Three modes:

| Mode | What your mailbox does |
|---|---|
| **Never send** | Nothing is sent, and the sender is told nothing. **This is the default.** |
| **Ask each time** | The message shows *… asked to be told when you read this message*, with **Send receipt** and **No thanks**. |
| **Always send** | A receipt goes automatically when you mark the message read. |

Never is the default and stays the default until you change it, deliberately. A receipt confirms
that a specific address is live, is monitored, and was reading at a specific minute — which is
exactly what somebody fishing for that gets by setting one header. Someone who never opens this
setting emits nothing.

Two things narrow it further, both in the same direction:

- **A receipt is only ever sent when you mark a message read yourself.** A sync discovering that the
  message was already read in another client sends nothing: a receipt claims a person displayed the
  message, and a sync pass learning about last Tuesday cannot make that claim.
- **A request pointing somewhere other than the sender is downgraded to "ask", however the address
  is set.** If the return address disagrees with who the mail came from, plMail will not answer it
  automatically — it asks you, and says what the mismatch was. Not silence, because the legitimate
  version of that shape is a bulk sender collecting at its bounce address.

## Reactions

Gmail lets people answer a message with a single emoji. To everybody else that answer is an
ordinary mail — a large emoji and a line such as *Elena reacted via Gmail* — but it also carries the
emoji in a form that says which message it answers. plMail reads that form.

**Reactions you receive** are drawn under the message they answer, as small chips: the emoji, how
many people chose it, and their names when you point at it. The reaction's own mail is not shown as
a message of its own. A reaction whose message is not in the conversation — you deleted it, or it
was never in this mailbox — stays a mail, because hiding it would lose it. This is always on.

**Sending reactions** is a setting, **Settings → Reading & writing → Reading → Reactions → Send
reactions**, and it is **off by default**. Off, there is no way to send one: no button on the web
and none in the apps. On, each message you may react to gets a smiley button under it with six
common emoji and **More emoji** for the full picker; clicking a chip someone else chose sends the
same emoji.

A reaction is a real mail. It goes to everybody the message went to, from the address the message
came in for, and is held for your [undo send](#undo-send) time first, with an **Undo** in the
toast, like a written mail; with undo send **Off** it goes at once. Gmail shows it as a reaction; every
other program shows the fallback mail. plMail keeps Gmail's own limits, so the button is not offered:

- on mail from a mailing list,
- on mail with more than 20 people in To and Cc,
- on mail you only got in Bcc or through a forward,
- once you have sent 20 reactions to the same message,
- on encrypted mail, on drafts, and on reactions themselves,
- in a shared mailbox you may not send from.

Reactions from Outlook are not read yet, and a reaction cannot be taken back.

## When mail does not arrive

A message that is refused comes back as a **delivery status notification** — a machine-generated
mail from `MAILER-DAEMON` whose body is an SMTP transcript. On its own that is easy to miss and hard
to read, and the message it is about goes on sitting in **Sent** looking like it worked.

plMail attaches the report to the message it concerns. The failed message gains a red
**Not delivered** panel naming the recipient that failed, the reporting server's own words, and the
time and status code:

> **Not delivered to versand@nordwind-logistik.exmaple.**
> smtp; 550 5.4.4 [Host not found] the domain nordwind-logistik.exmaple does not exist
> 26 Aug, 14:12 · 5.4.4

Three things it deliberately does not do:

- **The bounce is not filed away.** Unlike a read receipt, it stays unread in the Inbox. Its body is
  frequently the only readable statement of what went wrong, and a failure you may have to act on is
  not something to tidy up on your behalf.
- **Nothing is retried and no address is disabled.** plMail records what one server said about one
  attempt. Whether the address was a typo, a mailbox that is full, or a server having a bad morning
  is not something it can tell from the report — so it shows you the report and leaves the decision
  where it belongs.
- **A delay notice is not a bounce.** Mail servers send one of these after a few hours and keep
  trying for days. A message still in flight is not marked as failed, because the panel would then
  be wrong at exactly the moment it mattered and nothing would clear it when the mail went through.

A bounce for a message this mailbox never sent — which arrives constantly, as forged mail bounces
back at the address it was forged from — is ignored. The report has to name a message you actually
sent before anything is attached to anything.

## Undo send

Pressing send holds the message for a moment before it leaves, so a wrong recipient, a forgotten
attachment or a typo can still be caught. How long is yours to choose, under **Settings → Reading &
writing → Compose → Undo send**: **Off**, **5 s**, **10 s** (the default), **20 s** or **30 s**. The
**Undo** is offered for two seconds less than that, so that a last-moment click does not race the
mail out of the door; with **Off** the mail goes at once and there is nothing to undo. Longer holds
are what [scheduled send](#scheduled-send) is for. The same time holds a [reaction](#reactions), and
the phone apps read it too.

What the composer does meanwhile is yours to choose as well, under **Settings → Reading & writing →
Compose → When you press Send**:

- **Close it**, the default. The composer closes as soon as the server has the message, and a
  **Sending…** toast with an **Undo** button counts the cancel down, as a ring around its icon that
  empties. It keeps running while you point at it, because the mail does too. While the server is still
  taking the message the Send button only says **Sending…**: it is busy, not a second way back, so
  a double click cannot call off the mail you just sent.
- **Keep it open.** The composer stays exactly where it is, and the Send button becomes the way
  back: it reads **Sending…** with *click to cancel* under it, and a second click on that same
  button calls the send off. That works the same in the floating composer and in a reply written
  inside a conversation.

While a kept-open send is out the message itself is out of reach: the window is showing a copy of
mail that has left, so the fields are frozen rather than editable. When the window expires the
composer closes on its own. Either way the message then takes its place in the conversation — unless
it was a **forward**, which starts a conversation of its own and is therefore found in **Sent**
rather than under the mail it was forwarded from — and a draft sent from the **Drafts** list leaves
that list.

Until the hold is over the message still has its row in **Drafts**, which says **Sending…**. Opening
it there shows a note instead of the editor. A window already open on that draft in another tab closes
once the mail has gone; if you had typed something since, that text is kept as a new draft, without
the attached files. A conversation with more than one draft says how many on its row.

Cancelling says nothing. The draft coming back with everything in it — recipients, subject, body,
attachments — is the confirmation, and it is the same in both composers.

Undo does not race the mail out of the door in the sense that matters: the cancellation and the send
job settle it between them in one step, so the database decides who won and only one of them
proceeds. Win, and the message goes back to being the draft it was, with the editor reopened where it
was.

Lose — press Undo in the last moments, after the job has already claimed the message — and you are
told so plainly: *Too late — that message had already been sent.* You are not handed an editable copy
of mail that has gone out. Because the window offered ends two seconds before the hold does, losing
is rare rather than routine.

## When a send fails

A send that fails for a passing reason is tried again on its own, for up to **two minutes**: a rate
limit (Gmail and Outlook say how long to wait, and that wait is kept), the provider failing on its
side, a mail server that is busy or greylisting, or a connection that never opened. Nothing is said
while it is being retried. If it goes through, the **Message sent** toast says so as usual.

A send that cannot work is not retried: a recipient the server does not know, a message that is too
large, a password the server no longer accepts. That is said at once.

**When the answer to a send is lost** — the connection dropped or timed out after the provider had
been handed the mail — the mail may have gone out. It is never sent again without checking. For Gmail
and Outlook accounts plMail looks for the message in Sent a few seconds later: found, it is recorded
as sent; not found, it is sent again. For other accounts (SMTP) there is nothing to look in, so it is
reported straight away as possibly sent: check **Sent** before sending it again.

When a send finally fails, a toast says why, and the draft is marked: a **red warning triangle** on
its row in **Drafts**, with the reason when you point at it, and the same triangle on **Drafts** in
the sidebar for as long as any draft has one. That is what is left to find when nobody saw the toast
— a scheduled send fails with nobody watching. The mark goes when the draft is sent, or sent again,
or deleted. Editing it does not lift the mark, because the mail has still not gone.

## Where to read further

- [Mail ingest](../internals/mail-ingest.md) — the pipeline from provider to database, threading and
  categorisation.
- [Accounts and aliases](accounts.md) — connecting mailboxes, instant delivery, sending addresses.
- [Account health](health.md) — when mail stops arriving, and the repair that keeps the mailbox.
- [Filters](filters.md) — sorting mail as it arrives, and applying a rule to mail you already have.
- [JMAP](../internals/jmap.md) — the same operations as a client sees them.

## Things that bite

**A reaction is a mail to everybody on the message.** It reads like a click, but people whose
program does not know reactions get a mail with a large emoji in it. That is why sending them is
off until you switch it on.

**An Always Bcc address can stop a mail from being encrypted.** The composer encrypts automatically
only when every recipient has a key, and S/MIME only when there is no Bcc at all. A backup address
in Bcc is a recipient like any other. Give it a key, or remove it from Bcc for the mails you
encrypt.

**"Use plMail" for email links needs HTTPS and a browser that allows it.** Browsers only let a web
app take `mailto:` links over HTTPS (or on `localhost`), so an install reached over plain HTTP shows
the button switched off and says why. Safari, and every browser on iOS, cannot hand email links to a
web app at all; the plMail app for iOS can. A browser asked and answered "no" is not something
plMail can see.

**Links still go nowhere after "Use plMail".** Chrome asks only once. If plMail is already on its
list but not the default, pressing the button again shows no prompt, and a link from another program
brings Chrome to the front and stops there. Open `chrome://settings/handlers` and choose
**Set as default** in plMail's ⋮ menu. A link from another program also goes to the Chrome profile
used last, which has to be the one plMail is set up in.

**The cancel disappears two seconds before the message does.** The send job is held for ten seconds,
but the composer stops offering *click to cancel* after eight and closes itself. Nothing is wrong
when a message goes out after the window has gone — the offer really did expire.

**Closing the composer during those seconds does not stop the send.** The Send button is the cancel;
the close button is still just a close. Shut the window, or the tab, and the mail goes.

**An Undo can lose, and losing is told to you.** Click the cancel at the very edge of the window and
the answer may be *Too late — that message had already been sent*. That is the honest outcome rather
than a failure: the alternative would be handing back an editable draft of mail that is already on
its way, which reads as a cancellation that worked.

**A thin result from a search by meaning is usually an index that is not finished.** The line under
the search box says how far it has got, and until it says nothing at all, "meaning found nothing" is
"meaning has not got there yet". It is not the feature's verdict on your mail.

**Deleting a label from the sidebar is the same delete as the one in settings.** It is not a "remove
from this view" — the dialog is a shortcut to the same operation, across every account, nested labels
included.

**Pull to refresh is for a finger at the top of the list, and only there.** A mouse, a trackpad and
any window at the tablet breakpoint or wider never pull. A pull starts only while the list is
scrolled to its very top, and not while the sidebar, an open row or the action sheet is up: from further
down, the same drag just scrolls. Reduced motion removes the indicator's slide and nothing else, so the release point is the
same.

**A swipe is a finger's gesture on a phone, and its directions are physical.** A mouse never swipes,
at any width, and nothing swipes at the tablet breakpoint or wider. Right means towards the right
edge of the screen whatever the language, because no right-to-left locale ships. A reader who adds
one has to decide how the two sides mirror.

**A refresh leaves a row you are swiping, or have open, where it is.** Such a row keeps its state while
a sync or an update redraws the list, and the change to that row arrives when you close it. A row that
is only pressed, or that a long press has opened into the action sheet, is redrawn as usual. A refresh
that removes the row takes it off the list, and closes the sheet with it.

**A swipe can move mail to the bin, but never delete it for good.** A full drag has no tap in front of
it, so a swipe set to delete goes only as far as the bin, and the toast after it offers **Undo**, as
the row's own delete button and the action sheet's do. Deleting for good stays with the bin's own
buttons, where a tap comes first. Delete is never a direction's default: it is a choice under
**Settings → General → Layout & controls**, and nobody gets it without picking it.

**A long press opens the sheet, and a phone's rows are not dragged.** Below the tablet breakpoint a
thread row is not a native drag: HTML5 drag never worked from a finger, and turning it off keeps iOS
from lifting a row during the half-second hold. A mouse still drags a row as before. The sheet offers
delete on a row in the inbox, where the row's own delete button does, and it offers Undo, as that
button does.

**A signature image has to be small to travel with the mail.** A picture in a *signature* is stored
inside it and sent as an inline part, up to 256 KB each and 768 KB per signature; see
[Signature](#signature). Anything larger, an SVG, or an image that could not be fetched stays a
reference to its web address, which recipients may have to allow before it shows.

**"New" is not "unread", and losing the badge is not reading anything.** Scrolling past a row in the
inbox retires its New badge, because the row was put in front of you. The conversation stays unread
until you open it. A thread that is unread and not new is the normal state of everything you have
been meaning to get to.

**A New badge you never saw expires anyway.** Nothing is new for longer than 24 hours after its last
message. Coming back from a fortnight away means an inbox with no New badges at all — that is the
marker working, not a marker that failed to appear.

**Plain-text mode is only reversible until the draft is saved.** The warning says so before the
switch. Once the draft has been stored as plain text there is no formatting left anywhere to come
back to.

**A warning triangle on a draft means its send failed, not that the draft is broken.** Open it and
send it again; the mark goes as soon as the new attempt starts. *May have been sent* is the one to
take care with: look in Sent first, or the recipient may get it twice.

**A scheduled send cannot be closer than a minute away.** Typing the next whole minute is exactly
the time a person picks to try the feature, and it is refused — with a reason, in the window,
without a round trip. Anything from a minute to thirty days out is accepted.

**Waking a snoozed conversation marks it unread, and the old read state is gone.** This is chosen,
not accidental, but it does mean snoozing a thread you had read leaves you with an unread thread
afterwards.

**A snooze time in the past is accepted.** It means the next sweep, a minute later, brings
the conversation straight back. That is a harmless way to say "bring this back now", not an error.

**Deleting a label deletes it everywhere.** The sidebar's label list is cross-account, so the
delete is too — including nested labels underneath it. A JMAP client's `Mailbox/set` destroy is the
per-account operation; the web UI has no equivalent.

**Search only covers mail that has arrived.** plMail syncs everything an account holds, but a
large mailbox takes several runs to come across in full, and mail that is not in yet is not
searchable however certain you are that it exists. Give it time rather than a setting.

**An oversized attachment can fail with no per-file reason.** PHP discards the whole request body
when it exceeds `post_max_size`, so nothing arrives to report an error about. plMail answers
"Upload too large" for the whole upload rather than staying silent, but it cannot tell you which
file caused it.

**Marking a message read in another client does not come back.** Flag changes travel outward only;
incoming IMAP flag sync over the IDLE stream is not implemented.

**Reporting a mail hands over a copy of it.** *Report a missed insight* is not a vote or a
thumbs-down: it stores the sender, the subject and the beginning of the message text where an
administrator can read and download it. That is what makes a new extractor writable, and it is why
the dialog says so before you send. On an installation you do not run yourself, report the mail
whose shape you want recognised — not one whose contents you would rather keep.

**A one-time code with no stated lifetime gets no expiry.** The card shows the code and no time. On
the radar it is offered for fifteen minutes after its mail arrived and then goes, so a code from
last week is not left there readable; the card above the mail itself keeps it. plMail will not
invent ten minutes, so the card cannot tell you whether the code still works — the mail it came
from is the only thing that can.
