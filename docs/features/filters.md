# Filters

A filter sorts mail for you as it arrives: label it, keep it out of the inbox, star it, bin it, or
push its attachments into a connected service. They live at **Settings → Filters**.

![Filters](../screenshots/filters.png)

## What a filter is made of

Four things: a **name**, the **mailboxes it runs on**, a tree of **conditions**, and a list of
**actions**. The editor opens beside the list in its own frame, so building one does not lose your
place.

Every mailbox has its own labels and runs its own filters, so a filter of yours runs as a copy on
each mailbox ticked under **Runs on**. A new filter is ticked for every mailbox of your own; a
mailbox shared with you that you may **Manage** is listed too, unticked. Each copy files into that
mailbox's own label of the same name, made if it has none. Saving the filter brings every copy in
step, unticking a mailbox takes its copy away, and deleting the filter takes the copies with it.
The list says under each filter where it runs, or **Runs nowhere** when nothing is ticked. Which
mailboxes a filter runs on matters more than it looks — see the trap about conditionless rules
below.

### Starting from a message

**Create a filter from this message**, in a message's **⋮** menu, opens the editor with that
message's sender already in it: **From is exactly** its address, and its name as the filter's name.
There is no action yet; you pick what the filter does, and the live count says how much mail it
already catches before you save. To catch the whole domain instead, change the condition to
**Sender's domain is**.

## Conditions

Conditions are a tree. Every group states whether **All**, **Any** or **None** of the following
must hold, and groups nest as deep as the rule needs. **Add condition** adds a test to the current
group; **Add group** nests another group inside it.

| Condition | What it tests |
|---|---|
| **From contains** | Sender address or display name |
| **From is exactly** | The sender's whole address, and nothing else — not part of an address, and not the display name |
| **Sender's domain is** | Everything after the `@` of the sender's address, whole. Enter it without the `@`. A subdomain is a different domain |
| **From matches** | The sender's whole address against a [pattern](#patterns): `invoice-*@example.com` |
| **Sender's domain matches** | The sender's domain against a pattern: `*.example.com` is every subdomain of it |
| **To contains**, **Cc contains**, **Bcc contains** | The corresponding address list |
| **Subject contains** | The subject line |
| **Subject matches** | The whole subject against a pattern: `Order * shipped` |
| **Body contains** | The message body |
| **Anywhere in the message** | Full-text, stemmed — not a substring scan |
| **Attachment named** | Attachment filenames |
| **Has label** / **Does not have label** | A label you own |
| **Larger than (bytes)** / **Smaller than (bytes)** | Message size |
| **Received after** / **Received before** | A date |
| **Has an attachment** | Yes or no |
| **Is** / **Is not** | One of: read, starred, a draft, replied to |

Three more sit under **Advanced**, at the end of the list, because they test what a mail program
normally hides:

| Condition | What it tests |
|---|---|
| **Mailing list is** | The canonicalised `List-Id` header |
| **Header contains** | A header you name, such as `Delivered-To`: that the message has it at all, with the text left empty, or that it contains the text |
| **Header matches** | A header you name, against a pattern |

**Anywhere in the message** is the one worth singling out. It runs against the same generated
full-text column search uses, so it stems properly — which is why matching is done by Postgres and
not in PHP. There was briefly a second, in-memory matcher so a message could be tested without a
round trip; two implementations of "what this filter means" is a standing invitation to drift, and
the symptom of drift here is mail quietly filed in the wrong place.

### Patterns

The three **matches** conditions and **Header matches** take a pattern: the value as you would type
it, with `*` for any run of characters, none included. `invoice-*@example.com` catches
`invoice-2291@example.com` and `invoice-@example.com`; `*.example.com` catches `mail.example.com`
and `eu.mail.example.com`, but not `example.com` itself. Case does not matter.

A pattern is held against the **whole** value, not a part of it. `Order *` matches a subject that
starts with "Order", and `*shipped*` one that says "shipped" anywhere. `*` is the only character
that means anything: there is no `?` and no regular expression, so a `.` or `+` in a pattern is
that character.

### Headers

**Header contains** and **Header matches** look at any header the message arrived with. Type the
name without the colon; case does not matter. The field suggests the usual ones — `Delivered-To`,
`X-Original-To`, `Return-Path`, `X-Spam-Status` — and takes any other.

`Delivered-To` and `X-Original-To` are the ones that tell aliases apart: mail sent to
`shop@yourdomain` and `bank@yourdomain` arrives in one inbox, and the header says which address
it was sent to, even when the visible **To** line names a list or somebody else. A header that
appears several times, as `Delivered-To` does after a forward, matches when any one of its values
does.

**A filter with no conditions at all is allowed**, and means every message it is scoped to. That is
how "label everything arriving in this account" is written.

## Actions

| Action | Effect |
|---|---|
| **Apply label** | Adds one of your labels, creating its binding on the message's account. Tags only: it never moves mail, also when the label is a folder |
| **Remove label** | Takes one off |
| **Move to folder** | Moves the mail to one of your folders, out of the folder it arrived in. On an account where the label is not a folder — Gmail, say — it puts the label on and skips the inbox, as Gmail's own move does. It never makes a folder. A filter written before this action existed that applied a label which is a folder on every account it covers was turned into this action, because that is what it did |
| **Mark as read** | |
| **Star it** | |
| **Skip inbox** | Removes the Inbox label — archiving, in other words |
| **Move to trash** | |
| **Mark as spam** | |
| **Save attachments to** | Uploads the message's attachments to a connected service |
| **File in category** | Files the mail under an inbox tab: one of your own, or a built-in one such as Updates — see [Filing into a tab](#filing-into-a-tab) |

At least one action is required; a filter with none would do nothing, and the editor says so rather
than saving it.

Skip inbox, move to trash and mark as spam are all "leave the inbox", differing only in where the
message lands afterwards. Each is pushed to the provider as one operation rather than as a
sequence of label changes, because a Gmail label swap and an IMAP folder move carry their own
semantics.

A reply a filter sends to Spam or the bin leaves the conversation it joined where it was. It does
not bring the conversation to the top of the inbox, does not mark it new or unread, and does not
move it to another tab: filters run before an arriving message is allowed to move its conversation.
A conversation that is all spam still sorts and counts in **Spam** as usual.

**Save attachments to** only offers services plMail can upload to, and only ones you have
connected — see [Files and integrations](integrations.md). The upload itself is queued rather than
performed inside the sync loop, so a service that is down slows nothing down, and messages without
attachments are skipped before anything is queued.

## The plain-English restatement

As you build a filter, the editor shows it back to you as a sentence: *If Subject contains invoice
→ Apply label Receipts*. Underneath it, a live count of how much of the mail you already have would
match.

Reading a filter back in words is how you catch an **All** that should have been an **Any** — the
tree looks equally correct either way. The sentence is built on the server, not in the browser, so
there is exactly one implementation of "what this rule says" and it is properly translated.

The sentence names labels and services rather than ids, and says **(deleted label)** or
**(disconnected service)** where one has gone missing underneath the rule.

The count is scoped to the same account the rule is, so the number and the sentence cannot describe
different things. It is capped at 500 — beyond that it reads **Matches 500+ existing messages** —
because the question being answered is "is this filter roughly right", and an exact count over a
large mailbox costs a full scan to tell you something you do not need.

`None of` is spelled out rather than written as a NOT, because NOT over several conditions means
"none of these" and reads to most people as "not all of these".

## Order, and stopping

Filters run in the order they are listed, and can be dragged to reorder. **Stop after this filter**
makes a match final: later filters skip any message this one claimed.

Order is not cosmetic here the way account order is — combined with stop-after it decides which
rule wins.

Each row also has **Enable filter** / **Disable filter**, so a rule can be parked without being
deleted, and **Delete filter**. Deleting a filter leaves the mail it already sorted exactly where
it is.

## A shared mailbox's filters

A shared mailbox has filters of its own (see [Shared mailboxes](mail.md#rules-in-a-shared-mailbox)).
Only they run on its mail; your personal filters don't, even for its owner, and a personal filter
can't be limited to it. If you may **Manage** the mailbox, its filters are listed below yours, with
their own order and their own **New filter**. Their labels are the mailbox's, and the count beside
the editor is over its mail. The copies of your own filters are not listed there: they are your
filter's, shown on its row. A copy somebody edits there on its own stops following the filter it
came from. **File in category** files into an organisation mailbox's own tabs
(see [Shared mailboxes](mail.md#shared-mailboxes)) and its built-in ones; in a person's shared
mailbox only its owner adds it, since the tabs are theirs.

## When filters run

On mail as it arrives, once per batch of newly synced messages, after threading. Everything a
condition looks at has already been written by then.

Two paths deliberately never trigger a filter: the IMAP "Gmailify claim" branch, and Gmail's
enrichment of messages it already has. Both re-point rows that already exist rather than importing
new mail, and a rule firing there would re-file mail you had already sorted by hand.

A broken filter never fails a sync. A rule whose conditions no longer compile is skipped with a
warning, and an action that throws is logged and the message left alone.

### Spam is left alone

Filters skip mail in **Spam**, as it arrives and when you apply a filter to existing mail. Forged
mail ends up there, and a filter that lifted a fake "your parcel is waiting" out of Spam and into
your Shipping tab would do the forger's work. A filter that is about Spam says so: add the condition
**Has label** *Spam*, and that filter sees Spam and nothing else. Trash is not skipped.

## Applying a filter to mail that already arrived

**Apply to existing mail** on a saved filter walks the mail of each mailbox it runs on, through its
copy there, and applies it to everything it matches. It is confirmed first, because it can move and relabel a great deal of mail at once.

The run is queued rather than performed in the request — it has to reach every matching message,
which over a real mailbox is far more than a web request should attempt. Progress is written to
the filter after every batch of 200, so the row reads **Applying… 1,400 so far** and keeps reading
that on a reload, on another device, or after you close the tab. It ends as **Applied to N
messages**, or **Run stopped partway — N messages were done** if something failed.

N counts the messages the filter **matched**, in every folder: your Sent mail too, and Spam only
if the filter names it (see [Spam is left alone](#spam-is-left-alone)).

A filter already running refuses to start again: re-running mid-flight would double-count progress
and race the handler's writes.

## Testing your filters on a message

**Test my filters on this message**, at the bottom of a message's **Details** panel, lists every
filter switched on for that message's account, in the order they run, and says of each whether it
**matches** — and, for those that do, what they would do. Nothing is done: no label, no tab, no
move.

It is the place to look when a filter "applied" and nothing happened. **File in category** says
whether it would file the message, and if not, why. A filter after one with **Stop after this
filter** is shown as not reached, one whose conditions can no longer be read as skipped, and on a
message in Spam every filter that does not name Spam as skipped too, as arriving mail would treat
them.

## Filing into a tab

A filter can put mail into an inbox tab: one of the built-in ones, or one of your own. For
"Amazon goes to Updates", add a filter whose action is **File in category** and pick **Updates**;
the condition is **Sender's domain is amazon.com**. A built-in tab you switched off under
**Settings → Categories** is not offered, and mail a filter files into one that is off lands in
Primary, like the rest of that tab's mail.

Mail a filter put into a built-in tab stays there until you delete the filter or change it to file
somewhere else. Then that mail is sorted again like any other, in the background. Switching the
filter off leaves it where it is.

For a tab of your own, make the tab first, at the bottom of the **Tabs** card under **Settings →
Categories**; then pick it in the same action. Any condition works. For "everything from my parcel carriers" it is
**Sender's domain is**, one row per carrier, inside an **Any** group:

```
All of the following
  Any of the following
    Sender's domain is mondialrelay.fr
    Sender's domain is chronopost.fr
    Sender's domain is dhl.de
  None of the following
    Sender's domain is e-mail.mondialrelay.fr
    Subject contains satisfaction
→ File in category Shipping
```

**Keeping marketing out is the second group.** A carrier's newsletters often come from another
address than its delivery notices, but nothing in the headers tells the two apart — a real
delivery notice can carry an unsubscribe link just as a newsletter does — so you say it in the
filter. Mail the **None of** group excludes is simply not filed by this filter. It is sorted the way
it would have been anyway, so the newsletter stays in Promotions. The live count of matching mail
and the sentence under the editor read the whole thing back before you save it — a wrong **None of**
is easy to see there and hard to see afterwards.

What the action will and will not file:

- **Everything the filter matches.** A filter outranks every other way mail is sorted: the
  built-in rules, the language model and Google's categories. Whether the receiving server
  verified the sender plays no part. It used to, and that left out your own sent mail, which has
  no such verdict, and mail a platform sends on somebody's behalf, such as a job application
  answered through a recruiting system. The verdict still decides whether a calendar invitation
  may be applied without asking.
- **Not mail in Spam**, unless the filter names Spam. See [Spam is left alone](#spam-is-left-alone).
- **On Gmail accounts too.** Google's categories outrank plMail's own sorting unless you say
  otherwise, but a filter is an instruction you wrote, and it outranks both.
- **Nothing but a tab.** The action does not touch labels, does not archive, does not move anything
  to Spam and does not mark anything read. The Android app shows your tabs; other mail apps that
  connect over JMAP keep seeing the five built-in categories, including the one a filter chose.
  The tab is not pushed to the provider: Gmail's web interface still shows its own category.

A conversation is in **one** tab. It is in yours when the newest message you **received** in it was
filed there, so a newer message no filter claims takes it back out, the way a newer Promotions
message takes a conversation out of Updates. Your own replies and drafts never move a conversation:
answering a mail in your Applications tab leaves the conversation there. Only a conversation you
started, with no answer yet, is placed by your own mail. A conversation you drag onto a tab stays
there whatever a filter says.

When two filters would file the same message, the one that runs **last** decides; **Stop after this
filter** on the earlier one is how you keep its choice.

Deleting a tab puts its mail back in the tab it would otherwise be in. The tab goes at once; putting a
large tab's conversations back takes a while and runs in the background, shown under **Background
work** in the top bar. No mail is deleted, and a
filter that filed into it keeps its place and reads **(deleted category)** until you point it
somewhere else.

## Where to read further

- [Mail](mail.md) — labels, search, and the operations these actions perform.
- [Tabs of your own](mail.md#tabs-of-your-own) — making them, dragging into them, and what the
  message panel says about them.
- [Files and integrations](integrations.md) — connecting the services **Save attachments to**
  offers.
- [Mail ingest](../internals/mail-ingest.md) — where in the pipeline filters sit.
- [JMAP](../internals/jmap.md) — the filter vocabulary as a client sees it.

## Things that bite

**A filter with no conditions and no account means every message in every account.** It is a legal
filter and a useful one when scoped, but scoped to All accounts it is a rule that catches
everything you own — and **Apply to existing mail** on it then reaches the entire mailbox. The
restatement says so in as many words; read it before saving.

**The match count is capped at 500 and the run is not.** "Matches 500+" is not an estimate of how
much **Apply to existing mail** will touch. That number can be any size.

**Filters only see mail arriving from now on.** Saving one does nothing to mail already synced
until you press **Apply to existing mail**.

**A malformed action is dropped silently; a malformed condition is refused loudly.** That asymmetry
is deliberate — a dropped condition silently *widens* a rule, which is the dangerous direction,
whereas a dropped action can only ever be a client bug and dropping it is the conservative outcome.

**Deleting a label or disconnecting a service does not delete the rules referring to it.** They
keep running with that action doing nothing, and the restatement marks the gap as **(deleted
label)** or **(disconnected service)**.

**Stop-after only applies within one run.** It decides which later filters skip a message in the
same pass; it is not a permanent mark on the message.

**Ticking "Save attachments to" for a service that can only be read from is impossible by
construction** — the list only offers upload-capable connections. If the one you want is missing,
that is why.

**A tab does not vouch for its mail.** A filter files what its conditions match, and a From line is
something anybody can write. What keeps a forged "your parcel is waiting" out of your Shipping tab
is your mail server putting it in Spam, where filters do not look. One that gets past the server's
spam check and matches the filter is filed like the real thing. Pin the sender with **Sender's
domain is** rather than matching on the subject, which narrows it to forgeries of that domain.

**A filing is remembered, and editing or deleting the filter does not undo it.** Like every other
action, it acts on mail and leaves the result: mail a filter filed stays filed. To re-file, change
the filter and press **Apply to existing mail**; to empty a tab, drag its conversations out or
delete the tab.

**The last filter to file a message wins** — the opposite of what the order of a list of rules
usually suggests. Put a broad filter above the specific ones, or give a specific one **Stop after
this filter**.
