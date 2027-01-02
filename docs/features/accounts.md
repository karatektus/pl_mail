# Accounts and aliases

A plMail account is one mailbox you have somewhere else — an IMAP, POP3 or JMAP server, Gmail, or
Outlook — that plMail signs into and syncs. You can connect as many as you like; they sync
independently and read as one inbox.

Everything on this page lives under **Settings → Mail accounts**, except where it says otherwise.

![Settings](../screenshots/settings.png)

## Adding an IMAP mailbox

**Settings → Mail accounts → Add account**, on the **IMAP / SMTP** tab. Enter the address and
password. The **Provider** dropdown carries the settings for a long list of common providers and is
matched against the domain you typed, so for most mailboxes the host, port and encryption fill
themselves in; several entries also carry a note about something the provider requires, such as
IMAP needing to be switched on in their web interface first. If yours is not listed, take the IMAP
and SMTP details from your provider's documentation.

A blank form starts on port 993 with SSL for incoming and port 587 with STARTTLS for outgoing,
which is what nearly every provider wants.

**Labels** asks where the labels you give this account's mail are kept: **Only in plMail**, the
default, or **On the server too**, as IMAP keywords, so other mail apps show them too. See
[Labels as keywords](#labels-as-keywords); the switch is in the account's folders for later.

**Test connection** probes IMAP and SMTP separately and reports each. Saving does not depend on it,
but an account that stores cleanly and cannot log in is the failure worth catching now rather than
at the first sync, so the probe runs again on save and its outcome is remembered on the account.

The first sync starts immediately, and the account's existing mail is then brought in newest
first: the most recent of the Inbox within a minute or so, the rest of the Inbox after it, then
Sent, Drafts and your own folders, the archive, and Spam and the bin last. Mail that arrives
while this runs is not held up by it. A chip beside the search box says **Importing** for as long
as an account is, and opens a list with how much of each is in and which folder it is on; if nothing
has moved for a while it says **Waiting to continue**, and an account that cannot be reached is
listed under **Account health**.

After that, plMail holds an IMAP IDLE connection to each
mailbox and syncs the moment something changes, with a scheduled sweep every fifteen minutes
behind it.

See [IMAP and SMTP](../providers/imap-smtp.md) for the settings servers disagree about.

### An account that only sends, or only receives

The **Incoming** and **Outgoing** headings each carry a switch, **Receive mail** and **Send mail**,
both on. Switch one off and its fields fold away; its server is then not needed. At least one stays
on.

- **Receive mail** off is for an account that only sends, such as an SMTP relay like SMTP2go, which
  has no mailbox to read. plMail never tries to sync it, offers it in **From**, and keeps what you
  send through it under Sent in plMail, since there is no server folder to put a copy in.
- **Send mail** off is for an account that only receives. It syncs as usual and is not offered in
  **From**.

The same two switches are on **Edit account**, so either half can be switched on later with its
server filled in; see [Mail, calendar and contacts](#mail-calendar-and-contacts).

## Adding a POP3 mailbox

Some providers serve POP3 and SMTP and no IMAP at all. For those, choose **POP3** under **Incoming
protocol** on the same form; the incoming port starts at 995, which is POP3 over SSL. Picking a
provider from the **Provider** list fills in its POP3 server where plMail knows one; a provider
without one, such as iCloud, switches the form back to IMAP, and POP3 stays greyed out until you
clear the provider or pick another.

POP3 has one mailbox and nothing else: no folders, no flags, and no way to tell the server
anything but "delete this". So in plMail a POP3 account is a single inbox. Reading, starring,
labelling and moving mail all happen here and stay here, and the next sync does not undo them.
Mail you send is labelled Sent in plMail; the server has nowhere to keep a copy. There is no IDLE
either, so new mail arrives with the sweep every fifteen minutes, or straight away with the sync
button.

Each message is recognised by its UIDL, the server's own name for it, so mail is never fetched
twice. The first sync of a large mailbox brings in a few hundred messages per sync, newest first.

**After fetching** decides what happens to the server's copy. **Leave it on the server** is the
default. Choose **Delete it from the server** and a message is deleted there once it is stored
in plMail, and only then. A message plMail could not fetch or store stays on the server whatever
this says. Deleting frees space at your provider, but plMail's copy is then the only one.

You can switch an existing account between IMAP and POP3 on its edit form. Its mail stays: the
next sync recognises what plMail already holds and does not store it again — by its Message-ID, or
for the rare message without one, by its sender, subject and date. Folders other than the inbox
keep their mail when an account becomes POP3, and stop syncing.

## Adding a JMAP account

A server that speaks JMAP — Stalwart, Fastmail, Cyrus — is added on the same form: choose **JMAP**
under **Incoming protocol** and give the server's host name and an app password, or an API token
with **The password is an API token** ticked. One login brings the account's mail, and its
calendars and contacts too where the server has them, and sending goes through the server unless it
offers no submission — which is why the form folds the SMTP fields away under JMAP, behind **My
server does not send over JMAP — use SMTP**. Fastmail is in the **Provider** list with its JMAP
server. Changes on the server arrive as they happen. An existing account can be switched between
IMAP and JMAP on its edit form, keeping its mail.

See [JMAP](../providers/jmap.md) for the rest.

## Adding Gmail or Outlook

Both are OAuth, so an administrator has to register an application with the provider before the
button does anything. Once that is done, **Add account** offers **Continue with Google** and
**Continue with Microsoft** on the **OAuth** tab, and the whole flow is the provider's own consent
screen — no password is stored here at all.

Above the two buttons, tick what the account is for: **Receive mail**, **Send mail**, **Calendar**,
**Contacts** and **Tasks**, all of them by default. **Tasks** is Microsoft To Do, so it asks Google
for nothing. Sending asks Google or Microsoft for the same permission as
receiving. The consent screen then asks only for those. A Google account connected for its
calendar alone is never asked for access to its mail, and does not show up in the mail sidebar. You
can switch the others on later; see [Mail, calendar and contacts](#mail-calendar-and-contacts).

**Grant everything the consent screen asks for.** Google's screen lists the permissions as separate
tick boxes and lets you decline any of them — and declining one does not fail the sign-in. The
account connects, plMail says so, and the part you withheld quietly does not work: calendars that
never sync, or mail where marking read and archiving appear to work on screen, are refused by
Google, and are undone by the next sync. A Microsoft tenant can withhold the same permissions by
policy.

plMail now compares what it was given against what it asked for and puts a card on **Account
health** when they differ, with a button to connect again and grant the rest. If you connected an
account before this existed, the card appears the first time the account refreshes its sign-in, or
the first time a change is refused.

Microsoft accounts go through Graph rather than IMAP. That is deliberate: Exchange Online treats
IMAP as legacy authentication and blocks it in any tenant running Security Defaults.

The registration itself — which console, which redirect URI, which scopes — is on
[Google](../providers/google.md) and [Microsoft](../providers/microsoft.md). Where the credentials
go is a choice: an administrator can enter them in **Admin → Integrations** under **Mail sign-in**,
or leave them in the environment as `GOOGLE_OAUTH_*` and `MICROSOFT_OAUTH_*`, which is what an
older installation will already be doing. See [Administration](admin.md).

An OAuth account has no editable form here. There is nothing to edit — no password, no host — so it
is managed by connecting and disconnecting rather than by a settings page.

## The account list

Accounts are listed in your own order and can be dragged to reorder. **The order is cosmetic.** It
decides where a row sits and nothing else.

Which account a new message is composed from is a separate, stored choice: the primary account,
marked **Primary** on its row and set by **Make primary** on any other. This used to be the same
thing — the top row was the primary — which meant tidying the list silently changed the address you
send from, with nothing on screen saying so. Two decisions, two controls.

The coloured dot beside each account is its **identity colour**: the same tone that account's
messages wear in the unified lists, so two accounts can be told apart at a glance in a list that
mixes them. It is handed out when the account is added — the first of eight colours not already in
use — and from then on it changes only when you change it. Reordering the list does not repaint it,
and it is **not** a status light. Whether an account is actually working is answered on
[Account health](health.md), which is the one place that claims to answer it.

You change it with the coloured dot in front of the account's name, which opens the palette of eight.
That control is on **every** account, Gmail and Outlook ones included, which is why it is not a
field in **Edit account**: that form is closed to them. Picking a colour previews it on the button
and the sidebar dot; **Save** keeps it, and **Cancel**, Escape or a click elsewhere puts the old
one back. Every list you open afterwards wears the new colour on that account's messages; a list
already open in another tab repaints when it reloads. Choosing a colour another account already
wears is allowed, so two accounts can be made a pair.

If the eight are hard to tell apart for you, the ninth swatch is a **custom colour**: pick one with
the colour well or type its hex code (`#0072b2`, with or without the `#`). A custom colour is one
value on every theme, where each of the eight has a light and a dark shade, so the menu shows its
contrast against your current theme's background and against plain light and dark ones (the current
row is left out when your theme is one of those two). Below 3:1 a row says the colour is faint
there; you can still save it. Choosing one of the eight again goes back to the palette.

With many accounts the colours stop helping. **Account dots** in Settings → General → Layout &
controls → Sidebar takes the dots out of the sidebar, and **Account corner** under Message list takes
the triangle off message rows; the two are separate switches. The swatches here stay, since they are
how a colour is chosen.

Each row shows the account's colour, its name with its badges (**Primary**, **Managed**,
**Hidden**), and one line saying how its mail is read and where. Three controls sit on the row:

| Control | Effect |
|---|---|
| **Colour dot**, in front of the name | Opens the palette and a custom colour; the colour you save is the account's from then on — on any account |
| **Mail, calendar and contacts** (switch icon) | Switches receiving, sending, calendar and contacts on or off for this account, and removes synced mail while receiving is off; green while any of them is on; see [Mail, calendar and contacts](#mail-calendar-and-contacts) |
| **Hide** / **Show** (eye icon) | Puts a mailbox away without removing it — on managed mailboxes, and on any hidden one; see [Managed and hidden mailboxes](#managed-and-hidden-mailboxes) |

Everything else is in the **⋯** menu at the end of the row, as far as it applies to the account:

| Entry | Effect |
|---|---|
| **Make primary** | Sends new messages from this account by default — on any account but the primary, if it sends |
| **Nickname…** | Opens a dialog for a name shown instead of the address; empty shows the address again; see [Nickname](#nickname) |
| **Check for new mail…** | Shows the current interval; opens a dialog to choose every 1, 5, 15, 30 or 60 minutes — how often the scheduled sync looks |
| **Edit account** | Server settings and password — password accounts only, and on a managed mailbox only where your administrator allows it. The address is shown but can't be changed |
| **Folders** | The account's IMAP folders: switch each on or off, and make, rename or delete your own — IMAP accounts only; see [Folders](#folders) |
| **Reconnect** | Signs in at Google or Microsoft again, to grant a permission you declined — connected accounts only |
| **Instant delivery** | Push on or off, ticked while on — Gmail and Microsoft accounts; see [Instant delivery](#instant-delivery) |
| **Follow Outlook categories** | Off by default; on, a category put on or taken off in Outlook puts the label on or takes it off here — Microsoft accounts only; see [Labels as Outlook categories](#labels-as-outlook-categories) |
| **Move to offers labels** | Off by default; on, **Move to** lists this account's labels as well as the inbox, spam and trash, and moving there puts the label on and takes the mail out of the inbox, as Gmail does — Gmail accounts only; see [Move to](mail.md#move-to) |
| **Remove account** | Deletes the account and every message synced from it — not on managed mailboxes |

The primary flag is never lost. Removing the account that held it hands it to another, and the very
first account you add is primary because there is nothing for it to inherit from.

Removing an account deletes its synced mail from plMail's database and nothing at the provider. It
also tries to tear down any push registration it had, so nothing is left pointing at an account
that no longer exists.

Removing runs in the background, because a large mailbox takes longer to delete than a page request
is allowed to last. As soon as you confirm, every service of the account is switched off, so it
stops syncing and sending, and the primary moves to another account if it has to. The row stays
in the list, greyed out with nothing to press, and shows how many messages are gone so far; the
same progress shows under **Background work** in the top bar. The row disappears when the account is
gone. If the removal fails, the indicator says why, and the account comes back as an ordinary row
with its services off and part of its mail removed; pressing **Remove account** again continues
from there.

Anything else that takes a registration away now hands it back to the provider the same way —
deleting a calendar, unticking one, disconnecting a connection, and an administrator's data reset.
The attempt is best-effort: a provider that refuses, that has already expired the channel, or that
cannot be reached is stepped over rather than blocking the removal, because a reset that will not run
because Google is unreachable is a worse outcome than a channel that lapses on its own within the
week.

On the edit form, leaving the password field blank keeps the stored one.

### Managed and hidden mailboxes

A mailbox your administrator set up for you is marked **Managed** on its row. It was there without
any setup on your side, and it stays: there is no **Remove account** on it, and its server settings
are your administrator's unless they have allowed you to change them, in which case **Edit account**
is there as usual. Nobody sees its stored password. Its nickname, colour, sender name, signature and
services are yours as on any mailbox, and it does not count against how many mailboxes you may add
yourself. See [Mailboxes for a person](admin.md#mailboxes-for-a-person).

What you can do instead of removing it is **hide** it with the eye icon. A hidden mailbox keeps
syncing, but leaves everything you read: the sidebar, the message lists and their counts, search,
the senders offered in Compose, and new-mail notifications, on the web and in the apps. It stays
here, marked **Hidden**, and the same icon shows it again.

The eye is also on any mailbox that is hidden, so one that was hidden while it was managed can
always come back. When your administrator has team features off, a managed mailbox is an ordinary
one and can be edited and removed.

### Sharing your own mailbox

**⋯ → Share** on a mailbox you added yourself shares it with somebody on this plMail, for example
your partner. Pick the person and what they may do, with the same rights an administrator gives:

| Setting | Values |
|---|---|
| **Mail** | **Read** · **Organize** (also flag, move, archive, delete and label) |
| **Sending** | **No sending** · **Draft only** · **On behalf** · **Send as** |
| **Manage** | its filters, labels and activity log; never who it is shared with |

Only you share it, and only with people, not groups. Everybody you share it with gets it under
**Shared mailboxes**, with their own name, colour and inbox for it (see
[Shared mailboxes](mail.md#shared-mailboxes)), and nobody can share it on: **Manage** doesn't open
this list. You change or take away any of them in the same dialog, whenever you like. Removing the
mailbox, or your account, ends every share.

The mailbox's labels and filters are its own, as every mailbox's are, so sharing it moves none of
them (see [Labels in a shared mailbox](mail.md#labels-in-a-shared-mailbox)). If the mailbox has an encryption
key, you hand it to the people you share it with yourself, as you are asked to; your administrator
holds no copy.

This works whether or not your administrator has team features on, and your administrator doesn't
see your shares. They can switch **Share own mailboxes** off for you: then **Share** is gone for
mailboxes you haven't shared yet, and on the ones you have, it still lets you change and remove
the shares that are there. A managed mailbox is shared by your administrator, not from here.

### Nickname

An account can have a **nickname**, such as "Alerts", "Non-profit" or "Personal", which plMail shows
wherever it names the account instead of the address: the sidebar, the account lists in Settings, the
corner of a message row, the filter and label forms, and the Android and iOS apps. Settings still
shows the address under it. Set it with the **Rename** button on the account's row, on any account,
Gmail and Outlook ones included; leave the field empty to show the address again. A nickname is up to
40 characters.

It is separate from the sender name that goes into From:, and from the address itself. **The address
can't be changed once the account exists.** It used to be editable in **Edit account**, but the
account went on being shown, and sending, as the address it was added with, so changing it renamed
nothing. To call an account something else, give it a nickname; to use a different address, add it as
another account or as an [alias](#sending-aliases).

### Picture

An account can have a **picture** of its own, shown in the circle beside every message from its
address and from its aliases, instead of your profile picture. With several accounts, it is how you
tell at a glance which one wrote or received a mail in a conversation more than one of them took part
in. Choose **Picture…** in the account's **⋯** menu and pick a PNG, JPEG, GIF or WebP file of up to
4 MB; it is scaled down and stripped of what the camera wrote into it, such as where a photo was
taken. **Remove picture** goes back to your profile picture. Everybody on this server who gets mail
from the account sees it, as they see your profile picture, and the apps show it too.

### Mail, calendar and contacts

Each account is used for up to four things — receiving mail, sending mail, its calendars and its
contacts — and each is switched on or off on its own, from the switch icon on the account's row.
All four are on for an account you add, except what you switch off on the form or untick when
connecting Gmail or Outlook.

Switching something off stops plMail talking to the server about it, in both directions. It never
removes what is already here:

| Switched off | What stops | What stays |
|---|---|---|
| **Receive mail** | Syncing, push, and every change going back to the server — read, archive, move, delete, folders | The mail already synced. The account stays in the sidebar while it holds any, and its own pages list it; the unified inboxes, badge counts, search across accounts and new-mail notifications leave it out |
| **Send mail** | The account in **From**, and everything going out through it — mail you send, scheduled sends that come due, read receipts | Drafts. A scheduled message that comes due is marked as not sent, with the reason |
| **Calendar** | Syncing the account's calendars | Their events. An edit made meanwhile waits, and goes out when you switch the calendar back on |
| **Contacts** | Syncing the account's address books | Their contacts. An edit waits the same way; a contact deleted outright comes back with the first sync |
| **Tasks** | Syncing the account's Microsoft To Do lists | Their tasks. An edit waits the same way |

**Tasks** is there for a Microsoft account only, since it is Microsoft To Do; see
[Tasks](tasks.md#microsoft-to-do). It is off for an account connected before plMail had it, and
switching it on asks Microsoft for the permission first.

Changes you make to mail while receiving is off stay in plMail. When you switch it back on, the next
sync reads the server again, and where the two disagree the server wins.

An account whose sending is off cannot be the one new mail is sent from. If it was the primary, the
primary moves to the first account that sends.

A password account that was never given a server for one half — no incoming server on a relay, no
SMTP server on a mailbox without one — shows **Set up…** instead of that switch. It opens the
account form, where the half has the same switch; switch it on, fill in the server and save.

On a Gmail or Outlook account, switching on something the account was not connected for needs
the provider's permission first. The switch then says **Allow…** and opens the provider's consent
screen; when you come back, it is on.

**Remove synced mail from plMail** appears under the switches while receiving is off. It deletes this
account's mail from plMail's database — threads, messages, attachments — and nothing on the server,
whether receiving is on or off. It runs in the background. Folders and labels stay. If you switch
receiving back on afterwards, plMail downloads the mailbox again from the start.

## Per-account settings

The controls under each account row each re-render on their own rather than reloading the whole
list.

### Instant delivery

**Instant delivery** switches an account between push and scheduled polling. It appears only for
Gmail and Microsoft — a plain IMAP mailbox has no push manager, and IDLE already gives it the same
effect.

Turning it on registers with the provider there and then. If registration fails the switch goes
back off, so the interface never claims push is working while nothing is being delivered, and the
reason is spelled out:

- **Gmail** — Google refused the watch. Check that `GMAIL_PUBSUB_TOPIC` names a topic that exists
  and that the topic grants `gmail-api-push@system.gserviceaccount.com` the Pub/Sub Publisher role.
  Note the `-push`: `gmail-api@system.gserviceaccount.com` is not an address Google publishes from,
  so a topic granted exactly that will never deliver a single notification.
- **Microsoft** — Microsoft could not reach this server over HTTPS. Check the reverse proxy and
  `APP_PUBLIC_URL`.

Either way the account keeps syncing on a schedule. Push is an optimisation, never the only path.

The badge next to it reads **Push** when registrations are healthy, **Scheduled** when it is off, and
one of two things when it is broken:

- **Push (expired)** — the registration's own expiry passed and nothing renewed it. Renewal runs
  daily on its own, so this usually means the scheduled-task worker has stopped.
- **Push (not delivering)** — the registration is alive and unexpired, and mail has arrived that it
  never announced. For Gmail that points at the Pub/Sub push subscription being missing or pointing
  somewhere else; for Microsoft, at a subscription that has lapsed.

**Re-register push** is the button for both, and [Account health](health.md) explains which of the
two you are looking at and shows the dates it decided from.

Where push is not available on this server at all, the control says so rather than offering a
switch that cannot work.

### Labels at the provider

On Gmail and Microsoft, labels you create, rename or delete are mirrored to the provider, whether
the change came from the web UI or from a JMAP client. There is no switch for it: it used to be one,
off by default, and all it bought was an organisation that existed only in plMail and vanished the
moment you opened Gmail. It only ever affects changes made from then on; labels that already exist
are not pushed retroactively.

A label deleted in Gmail stays in plMail's sidebar, empty: Gmail takes a deleted label off every
mail, and plMail does the same for that account. Delete it here too if you no longer want it. Filing
mail under it from plMail makes the label in Gmail again.

On a plain IMAP account a label never creates, renames or deletes a folder on the server, and it
never moves mail. Folders are made, renamed and deleted in the account's own folder list — see
[Folders](#folders). Where a label goes instead is the next section.

### Labels as keywords

IMAP has tags of its own: keywords, which a server keeps on each message beside `\Seen` and
`\Flagged`, and which other mail apps show — Thunderbird as its tags, for one. **Labels as keywords**,
at the top of an IMAP account's folder list, puts your labels there. It is off by default, and then
a label on IMAP mail stays in plMail, as it always has. Adding an IMAP account asks the same
question.

Switched on, putting a label on a conversation writes it to the server as a keyword on each of its
messages, and taking it off removes it. A keyword set or cleared in another mail app puts the label
on or takes it off here, within seconds when plMail is idling on the folder and at the next sync
otherwise; a keyword plMail has not seen before becomes a new label. Capitals do not count, as they
do not for IMAP: a keyword `paperless` that another tool sets puts your label **Paperless** on, not a
second label beside it. Labels still never move mail, and a label that is a folder on the account
stays a folder.

Switching it on asks each folder whether the server keeps keywords there, and the list says what it
answered: **This server keeps keywords**, **This server keeps no keywords** (labels then stay in
plMail on that account), or not asked yet. Every label's dialog says, per IMAP account, where it is
kept: a folder, a keyword, or only in plMail, and why.

A label's name becomes a keyword as it is when it can — "Work", "Invoices/2025" — so it matches what
other mail apps write. A name with spaces or other characters a keyword cannot hold is written in
the encoding IMAP uses for folder names ("Follow up" is `Follow&ACA-up`), which plMail reads back as
the same name. Keywords that mean something to mail apps — `$Junk`, `$NotJunk`, `$Forwarded`,
`$MDNSent`, `$Phishing`, `$Important`, Thunderbird's `$label1`–`$label5` — are never read as labels.

Only changes made after switching it on are written; labels already on mail are not pushed in bulk.
The other way round, switching it on reads the keywords the account's mail already carries, once,
in the background: mail that had a keyword before the switch went on gets its label too.

### Labels as Outlook categories

On a Microsoft account a label is an Outlook category, unless it came from an Exchange folder, in
which case it is that folder. Putting a label on a conversation puts the category on each of its
messages in Exchange, and taking it off takes it off; creating a label here creates the category in
Outlook's category list, in the label's colour. Labels never move mail,
and a label that is a folder stays a folder.

What comes back from Outlook is the other half, and it depends on **Follow Outlook categories**,
the tags icon on a Microsoft account's row. It is off by default, and then plMail behaves as it
always has: categories are read when a message first arrives, and a category put on or taken off
in Outlook afterwards changes nothing here. Switched on, such a change puts the label on or takes
it off in plMail at the next sync, and a category plMail has not seen before becomes a new label.
Only changes count: plMail remembers which categories Exchange last held for each message, and a
message is changed here only where Exchange's list differs from that. A label you put on in plMail
and Exchange never had is therefore left alone, not taken off.

Turning it on makes plMail list every folder of that account once more, because the record of where
each folder's sync had got to was started without categories and cannot be widened. Nothing is
fetched twice — mail already here is recognised — but on a large mailbox that first pass takes a
while. Turning it off again costs nothing.

The label dialog says, per Microsoft account, where the label is kept: a folder, or an Outlook
category, and whether Outlook's changes to it are followed.

**A category has no identity but its name** — the name is what is written onto each message. So
renaming a label does two things: the category in Outlook's list gets the new name, and every
message plMail holds that carries the old name is pushed again so it carries the new one. That
second half is the same question Outlook's own rename dialog asks; here it is answered yes, because
the alternative is a mailbox where the label exists twice — once as a category and once as loose
text on the mail that used to have it. A label on thousands of messages therefore means thousands of
updates, sent in the background. Microsoft documents a category's name as fixed once made; where
Exchange refuses the rename, plMail makes the category under the new name and deletes the old one,
which ends in the same place.

Deleting a label deletes the category from Outlook's list. Exchange leaves the name on each message
as plain text, which Outlook shows without a colour, until something next changes that message's
labels in plMail.

Labels that ARE backed by a real Exchange folder — the ones that came from one — are renamed as
folders instead, and nothing has to be re-tagged.

### Folders

**Folders** opens the account's folders as the server has them: the same tree,
nested the same way, whatever it looks like. A folder is a place — each message is in exactly one
folder of its account — and this list is where folders are managed. It appears only for IMAP
accounts: a Gmail or Microsoft account syncs through its provider's API and has no folder list here.
A folder the server has stopped listing is not shown.

The same dialog is on the account in the sidebar's ACCOUNTS section. An IMAP account's row has a
⋯ button whose menu offers **New folder…**, which opens the form for that account, and
**Folders…**, which opens the list. Expand the account and its folders end with **+ New folder**;
with a mouse, hovering one of your own folders there shows a pencil that opens its rename. In the LABELS section a label that is a folder on an
IMAP account wears a folder in its colour instead of a dot, and its tooltip names the account, so a
folder and a plain label can be told apart.

#### Syncing

Each folder has a switch, and every folder starts on. Switching one off stops plMail fetching it:
the mail already stored stays where it is, and switching the folder back on resumes from where it
stopped. The inbox has no switch, because a client that has stopped fetching its inbox is not a
client — to stop an account altogether, disable it.

Two kinds of folder start off: **Starred**, and **All Mail** on an account that also has an Archive
folder — Proton Mail Bridge has both. They are the server's view of mail it keeps in your other
folders, and fetching them would show every message twice. The copies of mail kept elsewhere that
plMail stored from them before are removed over the next syncs; mail only they hold stays. On Gmail
over IMAP All Mail stays on, because archived mail lives there and nowhere else. Switching
either back on fetches the copies it had removed again.

Their labels leave the sidebar at the same time, since what they hold once the folder is off is
only that leftover mail and not everything. In their place plMail switches on its own **All Mail**
(see [Mail](mail.md)), which lists every conversation from every folder. Both labels stay in
**Settings → Labels**, where they can be shown again.

Nested folders are indented under their parent. A folder that only groups others and holds no mail
of its own — Gmail's `[Gmail]`, for one — is listed greyed out with its switch off and disabled:
the server will not open it, so there is nothing to fetch.

The list names a folder the way the server does. The inbox and the other system folders read as
they do in the sidebar ("Drafts", "Trash"), so the same folder is not called two things.

#### New folder

**New folder** asks for a name and for where it goes: **Top level**, or inside any folder the
server listed. It starts on the place you chose last time on that account, here or in **Make it a
folder**, so a server whose own folders sit under the inbox is answered once. plMail makes the folder on the server, so it appears in every mail app that reads the
account, subscribes to it, and shows it in the sidebar like the account's other folders. There a
folder sits inside the folder it is in on the server, the Inbox included, and a folder with folders
in it can be collapsed on its own.

You type a name, never a path. Where the top level is and which character separates a folder from
the folders inside it are the server's to say, and plMail asks it: on most servers the top level is
the top, and on servers that keep everything under the inbox (`INBOX.Name`) a top-level folder goes
there too, where your other mail apps expect it. Names in any script work, "Bücher" or "Café". A
folder that is already on the server under that name is not an error: plMail takes it as made.

A name is refused before the server is asked when it cannot be a folder there:

- it contains the server's separator — `/` on most servers, `.` on some. A folder called "v1.2" on a
  `.` server would silently become a folder "2" inside a folder "v1";
- it contains `*` or `%`, which other mail apps cannot list reliably, or a line break;
- it is "INBOX" at the top level, which every server reserves for the inbox.

When it works, the dialog closes, the usual notice at the bottom of the screen says so, and the
folder is in the sidebar at once. A name the server itself refuses — one it does not allow, a folder
that already exists when you rename, a quota — is shown with the server's own words, and nothing
changes.

#### Rename and delete

Your own folders have a pencil (**Rename folder …**) and a bin (**Delete folder …**) beside their
switch.

**Rename** gives the folder a new name where it is. The server renames the folders inside it along
with it, and plMail follows at once: its mail stays where it was, and its label in the sidebar keeps
everything filed under it, under the new name. A label that a folder on another of your accounts
shares is not renamed from here, because it is that folder's name as well; the renamed folder gets a
label of its new name instead. Some servers give a renamed folder a new identity, so plMail syncs the
account straight afterwards.

**Delete** removes a folder from the server, and only an empty one: no mail in it, neither in plMail
nor on the server, and no folders inside it. Anything else is refused with the reason — move the mail
or the folders out first. Deleting a folder never deletes mail. Its label goes with it when nothing
else is left on the label.

The inbox, **Sent**, **Drafts**, **Trash**, **Junk** and **Archive** have neither button. plMail
never renames or deletes them: your other mail apps and plMail's own sending, archiving and spam
handling find them by name, or by the role the server gives them, and a renamed Sent folder is one
nothing files into.

A folder made, renamed or deleted in another mail app shows up here after the next sync. A folder
renamed elsewhere keeps its mail and, unless another account shares it, its label, under the new
name.

## Sending aliases

**Settings → Aliases** lists the addresses each account sends and receives as. **Refresh from
provider** asks the account what it knows about; **Add** takes one you type yourself.

Each address is **Primary**, active, or disabled. The primary is the default sender for that
account and cannot be disabled or removed — make another one primary first, which demotes it.
Disabled addresses stay on the list and stop being offered in the compose window.

The **From** selector in the compose window lists accounts and aliases together, so sending as an
alias is one choice rather than two.

A **reply** opens on the address the mail was sent to. Mail that came in for an alias is answered
from that alias, without you picking it; mail that names none of the account's addresses — a list, a
Bcc the server left no trace of — is answered from the primary one. Answering mail you sent yourself
keeps the address you sent it from. The selector is still there to change it.

**Reply from** under each account changes that: **The default address** opens every reply on the
account's primary address, as Gmail's "Always reply from default address" does. It is for an address
your provider still lists but you no longer send from — a forwarding-only address, say — which you
want kept in the From selector for the odd mail you do send from it on purpose. Answering mail you
sent yourself still keeps the address you sent it from, since you picked that one.

### The name an address sends under

Under each address is a field for the **sender name**: what the recipient sees beside the address.
Left empty, the address sends under the account's name, which is what the field shows greyed out. A
family address on a personal account can be "Mr and Mrs Smith" while the account stays "John
Smith". The From selector shows the same name the mail goes out with.

One address can send under **several names**. Type another one into **Another name…** below the
sender name and press **Add name**: the From selector then lists the address once per name, and the
mail goes out under the one you picked — "A" one day and "Arnaud" the next, without renaming
anything. A draft remembers the name it was written under. The names share the address's signature,
default Bcc and read-receipt setting, because those belong to the address. Change a name in its
field and save it, or take it off with the cross; up to ten per address. Apps see each name as an
identity of its own, so their From picker lists them too.

### Catch-all domains

If your provider delivers **every** address at a domain to this mailbox, add the domain under
**Catch-all domains**. plMail then treats any address at that domain as yours for answering: a
reply to mail sent to `anything@example.com` goes out from `anything@example.com`, with the
account's name and signature, and you are left out of your own reply-all. A meeting invitation sent
to such an address is yours to answer, and the answer goes back from it. No alias has to be added
first, and nothing changes for mail that arrives.

**Not every address at the domain is treated as you.** A catch-all catches what has no mailbox of
its own, and on a family or company domain other people have one: `anna@example.com` is at your
catch-all domain and is somebody else. So an address counts as yours only for a mail it reached you
by — the address your server recorded delivering it to, or, where the server recorded none, the
addresses at that domain in To and Cc. Anna stays in your reply-all, her mail is answered to her
rather than as her, and an invitation naming her is not offered to you. Where a mail names both of
you and carries no delivery record, plMail cannot tell which was yours and treats both as you.

A **new message** can go out from such an address too: at the foot of the From selector, **Another
address for …** takes the part before the `@`, with the domain beside it (a list when the account
has several), and **Use** makes it the sender. It signs with the account's signature and sends under
the account's name, like a reply from such an address, and a draft keeps it when it is opened again.

Two things it does not do. It is one domain exactly — `example.com` does not cover
`mail.example.com`. And it is not offered for Gmail or Outlook accounts, which send only as addresses
the provider itself knows about and rewrite or refuse any other. plMail does not check that the
domain really is a catch-all, or that your provider lets you send from it: that is between you and
the provider, and a wrong entry shows up as a refused or rewritten sender on the first reply.

One caveat plMail states on the page itself: **Outlook sends as the account's primary alias
regardless of what you choose here.** That is Microsoft's behaviour, changed in your Microsoft
account settings, not here.

### Gmail collecting mail for another account (Gmailify)

Gmail can fetch the mail of another mailbox into your Gmail inbox. When that other mailbox is
connected here as well, every message reaches plMail twice: once through Gmail and once through the
other account's own sync. plMail cannot tell this from the mail, so you say it: choose the Gmail
account under **Does Gmail also receive mail to …?**, on the other account, when you add or edit it
or on this page. It is on **No** unless you change it, and it is only there once a Gmail account
is connected.

With a Gmail account chosen, plMail files such mail under the other account and merges the two
copies into one, so a message is listed once. The merged message is still the other account's: its
IMAP folder decides whether it is in the Inbox, the bin or another folder, whatever Gmail did with
its own copy. Labels you give it in Gmail show here, and archiving, starring or labelling it here
is also sent to Gmail.

On **No**, each account lists everything in its own mailbox. Mail that is in both is listed twice.

**An account with the same address as your Gmail account.** An address can be a mailbox, or only the
name you sign in with. For such an account the question is **Does … also receive mail to …?**

- The account shows the same mail you see in Gmail, for example because its server is
  `imap.gmail.com`. It is the Gmail mailbox connected a second time: choose the Gmail account.
- The account has its own mail, or none, as iCloud has when your Apple ID is your Gmail address. It
  is a different mailbox: leave it on **No**. Choosing the Gmail account would file your Gmail mail
  under it.

**Mail that is already listed twice** stays that way when you choose a Gmail account, until you press
**Merge now** on this page. The merge runs in the background and shows with the other background
work. Each message both accounts list stays on the other account and leaves the Gmail account in
plMail; nothing is deleted at Gmail. These stay on both: pinned and snoozed mail, mail you sent, mail
one of the two accounts wrote to the other, and mail that names the Gmail address among its
recipients as well.

**Gmail's mail is under the wrong account.** With the other account on **No**, this page says how
many of its messages came from Gmail alone, and **Move to Gmail** gives them back to the Gmail
account in the background. They keep their pins, snoozes and tabs, and nothing changes at Gmail. Mail
the account fetched itself is not touched.

**Setting it back to No** applies to mail that arrives from then on. The other account's own copies
also stop following Gmail: they lose the labels Gmail put on them, and a change you make to them is
no longer sent to Gmail. The mail itself stays where its IMAP folder has it. This runs in the
background and can take a few minutes. Mail that Gmail filed under the other account, and that the
other account's server never had, stays as it is and keeps following Gmail, which is the only place
that mail exists.

A message Bcc'd to the other address names nobody, so it looks like the Gmail account's own mail and
is kept on both accounts. Mailing lists and newsletters often arrive that way. Stop the collecting in
Gmail (Settings → Accounts → Check mail from other accounts) and those duplicates stop too.

**Upgrading to v0.5.0.** Before, plMail guessed from the addresses, and a switch on the Gmail account
turned that off. Accounts whose mail your Gmail account was already filing are set to that Gmail
account by the update, unless its switch was off. Where several Gmail accounts collect for one
account, or two collect for each other, one link is kept: the one with more mail. New mail of the
others is listed twice, and so is that of a Gmail account that had not collected anything yet. One with the same address as the Gmail account and
no mail on its own server is left on **No**. The update moves no mail: what was filed under the wrong
account before stays there until you press **Move to Gmail**.

**Mail moved by Gmail before v0.3.9.** Earlier versions moved the other account's copy wherever
Gmail moved its own. Mail trashed or archived in Gmail showed in plMail's bin or archive, although
the IMAP server still had it in its Inbox. To put that mail back where its IMAP folder has it, an
administrator runs:

```bash
php bin/console app:backfill gmailify-placement
```

Run it while the workers are quiet. A move you make in plMail updates the labels first and the IMAP
folder a moment later, and a message caught in between would briefly go back to its old folder.
Mail that those earlier versions removed because Gmail had emptied it from its bin is not brought
back by this. The IMAP sync only fetches mail newer than what it already has.

### What each address does by default

Two settings hang off the alias list rather than off the account, because they are properties of the
address people see rather than of the mailbox it lives in.

**Compose defaults**, under **Settings → Reading & writing → Compose**, holds three settings per
account, and lists the addresses that set them differently under **Addresses that differ**. The first is what that address does when a sender asks to be told their mail was read. The
default is **Never send**, and it is worth understanding before changing it — see
[Read receipts](mail.md#read-receipts). The second is **Always Bcc**, the addresses every mail from
that account is copied to — see [Always Bcc](mail.md#always-bcc). The third is **Reply-To**, where
replies to that account's mail go — see [Reply-To](mail.md#reply-to).

**Settings → Signatures** is its own section. The account has a signature, and any of its addresses
can either inherit it, replace it, or deliberately sign with nothing. The three states and what the
compose window does with them are in [Composing](mail.md#signature).

## Where to read further

- [IMAP and SMTP](../providers/imap-smtp.md), [Google](../providers/google.md),
  [Microsoft](../providers/microsoft.md) — the exact provider-side setup.
- [Account health](health.md) — what is broken, and the repairs that keep your mail.
- [Mail ingest](../internals/mail-ingest.md) — what a sync run actually does.
- [Configuration reference](../install/configuration.md) — `APP_PUBLIC_URL`, the OAuth variables
  and the Pub/Sub ones.
- [Troubleshooting](../install/troubleshooting.md) — when mail stops arriving.

## Things that bite

**Reordering the list no longer changes which account you send from.** It used to, and an install
upgraded from an older version keeps whichever account was first at the moment it upgraded. If
Compose starts from the wrong address, the fix is **Make primary** on the right one — dragging it to
the top will not do it.

**A dead sign-in does not have to mean re-adding the account.** Deleting a broken account and adding
it again is the reflex, and it costs you every message synced from it. **Settings → Account health**
offers a reconnect that keeps the mailbox; see [Account health](health.md).

**A large mailbox takes a while to arrive in full.** plMail syncs everything the account holds;
there is no setting that bounds it. The newest mail lands first, and the rest follows over the
following runs, so an account added minutes ago is usable long before it is complete.

**Testing the connection on an existing account needs a password in the field.** A blank password
means "keep the stored one" on the edit form, and the tester can only resolve that once the account
id has reached it — otherwise it says so rather than testing with nothing.

**Removing an account deletes its synced mail from plMail.** Nothing is removed at the provider,
and re-adding the account syncs it again from scratch.

**A Google consent screen lets the user untick calendar access while allowing mail.** The account
connects, mail works, and no calendars appear. Reconnecting with the box left ticked is the fix.

**Push failing is not an error state.** A self-hosted install may have no publicly reachable HTTPS
address at all. Registration failing means "stay on polling", and the fifteen-minute sweep is
unaffected.

**On some servers a folder renamed in another mail app comes back as a new folder.** plMail
recognises a rename by the folder's UIDVALIDITY, which a rename keeps. Stalwart 0.11 answers STATUS
with a different number from the one it gives when the folder is opened, so a folder renamed there
in another app arrives as a new folder, its mail is fetched again, and the old one is removed once
it has been missing for three syncs and a day. A rename made in plMail is not affected.

**The server decides which folders are system folders, and not every server says.** A folder the
server marks as Sent, Trash, Junk, Drafts or Archive, or one with a well-known name such as "Sent
Items" or "Gesendet", is protected from rename and delete. A folder whose name plMail does not know
and that the server does not mark — Stalwart's "Junk Mail" — is treated as your own.

**Renaming or deleting a label does not touch keywords already on the server.** A renamed label's
mail keeps the old keyword, and a deleted label's keyword stays where it is, in plMail and in other
mail apps. Putting the renamed label on again writes the new keyword; the old one can be removed in
another mail app, which takes the old label off here too.

**Other mail apps decide which keywords they show.** Thunderbird shows a keyword as a tag only once
a tag of that name exists there; until then the keyword is on the message and not on screen.

**Mail plMail never synced keeps an Outlook category's old name.** Renaming a label re-tags the
messages plMail holds; anything Exchange has that plMail does not carries the old name as plain
text, which Outlook shows without a colour.

**Follow Outlook categories reads only changes.** Mail that already had a category in Outlook when
it arrived here has that label; a category added in Outlook before the switch was turned on, to
mail already here, is not picked up afterwards. Put it on in plMail, or take it off and on again in
Outlook.

**A message moved in another mail client into a folder that is switched off looks, to plMail, like
one that left the account.** The check that lets mail deleted elsewhere disappear from plMail only
looks in the folders that are switched on, so a message filed elsewhere into a folder plMail is not
fetching disappears here although it still exists on the server. That is the switch doing what it
says, and nothing is lost: switch the folder on and plMail fetches the message again. A move made
inside plMail is different — plMail knows where it put the message and keeps its copy.
