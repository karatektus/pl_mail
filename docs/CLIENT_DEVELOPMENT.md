# Building a client for plMail

Everything an engineer (or an agent) needs to write a *new* plMail client — a native iOS or Android
app, a desktop app, a CLI, another web front end — without reading the whole Symfony codebase first.

It covers three things, in this order:

1. **What plMail is**, and the design philosophy a client is expected to inherit.
2. **How it should look and feel** — the visual system, the layout rules, the motion, the copy.
3. **How it behaves, and the API it behaves through** — JMAP, auth, push, blobs, search.

For installing and running the server see [README.md](../README.md). For developing the *server* see
[CONTRIBUTING.md](../CONTRIBUTING.md). This document assumes the server already runs somewhere.

---

## 0. Read this first: the server is under active development

**plMail is being actively developed, and the server side is fully in scope for your client's needs.**
This document describes what exists *today*. It is a snapshot, not a fixed contract, and several
things it lists as absent are absent only because nothing has needed them yet.

So, when you hit a wall — a missing JMAP method, an endpoint that doesn't expose a field you need, a
concept that lives in the database but not in the API, a limit that's wrong for mobile:

> **Ask. Do not work around it.**
>
> Adding the endpoint, the method, the field or the vendor extension is a completely normal outcome
> and usually the *right* one. A client-side workaround that reconstructs missing server behaviour is
> almost always the wrong answer: it duplicates logic that belongs in one place, it drifts from the
> web UI, and it quietly becomes load-bearing.

Concretely, **stop and ask before** you:

- reimplement server logic client-side because the API doesn't expose it;
- scrape or drive the HTML / Turbo Stream routes because JMAP lacks something;
- poll aggressively to compensate for a missing change-tracking method;
- invent local state (custom keywords, shadow flags, local-only labels) that can't round-trip;
- denormalise or cache something in a way that would break if the server later did it properly.

Things this document flags as **not implemented** — `Email/queryChanges`, anchor paging, JWT
issuance, a cross-account unified query — are all *candidates for
being built*, not permanent constraints. Raise the need with the maintainer and decide together
whether it belongs in the server or the client.

**The calendar was the example of exactly this, and it is now the example of it working.** This
section used to say there was no JMAP calendar API and that a `using` containing a calendar URN was
rejected outright. There is one: `Calendar/get`, `CalendarEvent/get`, `CalendarEvent/query` and
`CalendarEvent/set`, under `urn:ietf:params:jmap:calendars` in the draft's shape, advertised in
`Capability::SUPPORTED` and served from the account that owns each calendar — a mail account,
a connection (`c<id>`) or `local`; read every account that lists the capability. See [JMAP](internals/jmap.md) for the id spaces and the two
things that surprise people — a `CalendarEvent` id is the *series* rather than a dated occurrence,
and `CalendarEvent/query` requires a date window.

If you are building something that wants events, **say so** — the storage is already JSCalendar
precisely so the API can be JSCalendar, and the shape of the methods (`Calendar/get`,
`CalendarEvent/query`, `/changes` against the existing `StateManager`) is settled. Two things to
know before you ask:

- JMAP for Calendars is still an IETF **draft**, and plMail follows it under its own URN,
  `urn:ietf:params:jmap:calendars`. A vendor `urn:plmail:params:jmap:calendars` in plMail's own
  shape went in #879. When the draft changes, the server and the apps change with it.
- Do **not** read `calendar_event.jscalendar` through some side channel, and do not reconstruct
  recurrence client-side. Occurrences are materialised server-side to a bounded horizon for good
  reasons (an unbounded `FREQ=DAILY` has no last instance), and a client that expands rules itself
  will disagree with the web UI at DST boundaries and on overridden instances.

**And the second half of that promise now exists.** "Do not expand recurrence rules yourself" was
an instruction with no way to obey it cheaply: a collapsed `CalendarEvent/query` names a series
without saying which days it lands on, so drawing a month meant one query per day. Send
`expandRecurrences: true` and the same query answers one entry per *occurrence*, in start order,
with `position`/`limit`/`total` counting occurrences — one query for the month. Each occurrence id
is `<eventId>_<recurrenceId>`, e.g. `42_20260304T090000Z`; **treat it as opaque**, hand it straight
to `CalendarEvent/get` (the usual `#ids` pairing works), and read `start` and `recurrenceId` off the
object rather than out of the id. One-off events keep their plain series id, and with the argument
absent or false nothing about the response changed. `CalendarEvent/set` does not accept an
occurrence id and says so; the object's `seriesId` is the id you write through. Full shape,
including what an expanded query refuses and why, in [JMAP](internals/jmap.md).

**An event with a video call carries `plmail.org:onlineMeeting`** (#1038), the data the web's
Online meeting card draws, read on the server so no app parses invitations itself:
`{ provider, joinUrl, meetingId, passcode, conferenceId, dialIns: [{ number, telUri, place }],
links: [{ label, url }], description }`. `provider` is `teams`, `zoom`, `meet`, `webex`, `goto`,
`jitsi`, `nextcloud` or `other`; `telUri` dials straight into the call; `description` is what the
organiser wrote, without the Teams/Meet/Zoom boilerplate, so show it in place of the standard
`description`, which stays the full text. The property is absent, not null, on an event without a
call, and server-set: echoing it back on a write changes nothing.

The corollary: **when you read something surprising here, check it against the code before designing
around it.** `src/Jmap/` is the authority, and it moves.

---

## 1. The product

### What plMail is

plMail is a **self-hosted mail client**. It runs on a machine the user owns — a NAS, a home server, a
small VPS — connects to the mailboxes they already have (IMAP, Gmail, Outlook/Microsoft 365), and
syncs every message into a local PostgreSQL database.

It is emphatically **not a mail server**. It does not receive mail from the outside world, host a
domain, or run MX. It is the *client layer*: one interface, one search box, one set of labels across
however many providers the user has.

### What that implies for your app

Three consequences drive almost every client-side decision:

**The server is the source of truth, and it is fast.** Mail is already in Postgres, indexed, threaded
and full-text searchable. Your app should not build a competing sync engine against Gmail or IMAP —
it talks to plMail, and plMail talks to the providers. A client that reaches around the server breaks
the single-database promise the whole product is built on.

**The server is *the user's* server.** It may be on a home LAN, behind Tailscale, or on a slow ADSL
uplink. It may be briefly unreachable when the NAS reboots. Assume: variable and sometimes high
latency, occasional self-signed or private-CA certificates, no CDN, no global anycast, and a single
PHP worker pool that a badly-behaved client can genuinely exhaust. Cache aggressively, poll rarely,
degrade gracefully, and never busy-loop.

**Multiple accounts are the normal case, not the edge case.** A user with a work Gmail, a personal
IMAP and an Outlook account is the target user. The unified inbox is the default view. Every screen
in your app should be designed multi-account first and single-account second.

### Design philosophy

The server codebase is unusually opinionated, and the opinions are worth inheriting because they are
what make the product feel coherent.

- **Gmail is the vocabulary, not the aesthetic.** Labels rather than folders. Conversations rather
  than messages. A single search box with `from:`/`is:`/`has:` operators. Users arriving from Gmail
  should not have to learn new nouns. But the *look* is plMail's own — softer, calmer, more
  configurable.
- **Everything is themable, and the theme is the user's.** Colour, density, corner radius,
  translucency, background — all user-set, all synced server-side. A client that hardcodes its
  palette is wrong. See [§2](#2-look-and-feel).
- **Labels are the user-facing concept; mailboxes are plumbing.** IMAP folders exist as sync
  infrastructure. The user sees labels, and a message can carry several. Do not surface folders.
- **Nothing is ever hard-deleted.** "Delete" means "move to Trash". The server has no hard-delete
  path at all — deleting a row would discard the local copy of mail the provider still holds. Your
  destructive UI should say Trash, and should be undoable.
- **Comments explain *why*, and so should your UI.** The server code is full of "this looks odd
  because X bit us". Carry that spirit into empty states and error messages: say what happened and
  what the user can do, never just "Error".
- **Local first, provider second.** Actions apply locally and then propagate outward to
  Gmail/IMAP/Graph. Your UI can and should be optimistic.

### Prior art in the repo

Before you invent a screen, look at how the web UI does it. The most instructive files:

| What | Where |
|---|---|
| Design tokens, utilities, theme blocks | [assets/styles/app.css](../assets/styles/app.css) |
| The app shell (viewport, PWA, theme bootstrapping) | [templates/\_layout/app.html.twig](../templates/_layout/app.html.twig) |
| The list row anatomy | [templates/\_partials/\_thread\_row.html.twig](../templates/_partials/_thread_row.html.twig) |
| Mobile list ⇄ reading-pane behaviour | [assets/controllers/mail/mail\_pane\_controller.js](../assets/controllers/mail/mail_pane_controller.js) |
| Drawer / icon-rail sidebar | [assets/controllers/ui/sidebar\_drawer\_controller.js](../assets/controllers/ui/sidebar_drawer_controller.js) |
| Screenshots of the real thing | [docs/screenshots/](screenshots/) |

---

## 2. Look and feel

### The two-axis appearance model

plMail separates **Theme** (the palette) from **Layout** (the treatment). Every theme composes with
every layout. On top of both sit numeric knobs the user can override individually.

**Theme** — [`App\Domain\Enum\Theme\Theme`](../src/Domain/Enum/Theme/Theme.php)

| Theme | Surface | Ink | Accent | Dark? |
|---|---|---|---|---|
| `system` | follows OS | — | `#2563eb` | follows OS |
| `light` | `#ffffff` | `#27272a` | `#2563eb` | no |
| `dark` | `#111827` | `#f4f4f5` | `#3b82f6` | yes |
| `nord` | `#2e3440` | `#eceff4` | `#88c0d0` | yes |
| `dusk` | `#1e1b2e` | `#ede9fe` | `#a78bfa` | yes |
| `solar` | `#fdf6e3` | `#586e75` | `#b58900` | no |

**Layout** — [`App\Domain\Enum\Theme\Layout`](../src/Domain/Enum/Theme/Layout.php)

| Layout | Radius | Pane blur | Pane alpha | Character |
|---|---|---|---|---|
| `flat` (default) | 0.75rem | 0 | 1.0 | Chrome sits straight on the background; one opaque content card. |
| `boxed` | 1.0rem | 24px | 0.7 | Everything is a floating translucent card over the background. |

Selecting a layout *seeds* the knobs below; the user can then override each one.

**Density** — [`App\Domain\Enum\Theme\Density`](../src/Domain/Enum/Theme/Density.php)

| Density | Row padding (block) | Gap |
|---|---|---|
| `comfortable` (default) | 0.5rem | 0.75rem |
| `cosy` | 0.375rem | 0.5rem |
| `compact` | 0.25rem | 0.375rem |
| `dense` | 0.1875rem | 0.25rem |

**User knobs** — see [`Appearance`](../src/Entity/Embeddable/Appearance.php) for the authoritative
list and clamps:

| Field | Type | Range | Meaning |
|---|---|---|---|
| `accent` | hex | `#rrggbb` | Accent colour. Default `#2563eb`. |
| `paneAlpha` | float | 0.15 – 1.0 | Opacity of the structural surfaces: sidebar, top bar, main pane, calendar. |
| `popoverAlpha` | float | 0.5 – 1.0 | Opacity of the surfaces that float over those: compose window, modals, menus, toasts. Its floor is higher on purpose — the two translucencies multiply where they overlap. Default 1.0. |
| `paneBlur` | int | 0 – 60 | Backdrop blur in px. |
| `radius` | float | 0.0 – 2.0 | Corner radius in rem, for *panes only*. |
| `scrimAlpha` | float | 0.0 – 0.7 | Black scrim over a custom background image. |
| `inkColor` / `inkMuted` / `inkFaint` | hex\|null | — | Text colour overrides. |
| `mainTint` / `mainAlpha` | hex\|null / float\|null | — | Tint and opacity of the main content pane specifically. |
| `backgroundKind` | enum | `theme` \| `preset` \| `solid` \| `custom` | Where the app background comes from. |
| `backgroundPreset` / `backgroundSolid` / `backgroundFile` | — | — | The chosen background. |
| `logoStyle` | enum, **read-only** | one of `logoStyles` | The colourway the "pl" mark wears. |
| `logoMotif` | enum, **read-only** | one of `logoMotifs` | The icon the logo is: the pl mark (`pl`) or one of nine motifs. |
| `logoPaint` | enum, **read-only** | `original` or one of `logoStyles` | What that icon is painted in: its own design, or a colourway. Always a colourway for `pl`. |

`Appearance::toArray()` is the export format (versioned, `version: 1`), and `applyArray()` the
import. The web UI lets users export/import this as a file.

The same capability carries one boolean that is not an appearance property: **`inboxTabs`**. A user
can switch the inbox's category tabs off, and then wants one list. `Thread.category` is served
either way, because mail is still filed in the background, so the category cannot tell you this. If
you draw tabs from it, draw none when `inboxTabs` is `false`. Here it is, like the compact
`appearance` beside it, a hint that can be stale in a cached Session. `Appearance/get` serves the
current value as the `inboxTabs` property of the singleton, and `Appearance/set` changes it (a JSON
boolean). It is the web's "Inbox tabs" switch, stored with the category
settings rather than the appearance, and switching it moves no mail between categories.

### Inbox tabs (`urn:plmail:params:jmap:inboxtabs`)

The tabs as the user arranged them: which built-in categories are switched on, the tabs they made
themselves, and the order of all of them. Advertised at the top of the Session and on every
account; every account answers with the same list.

- **`InboxTab/get`** (`accountId` required) lists every tab, switched off or not. An InboxTab is
  `{ id, name, builtIn, isEnabled, sortOrder }`. `id` is the tab key — a built-in category
  (`primary`, `social`, `promotions`, `updates`, `forums`) or `c` and a number for one of the user's
  own. `name` is null for a built-in, which you name in your own language. `isEnabled: false` is a
  built-in the user switched off: leave it out of the strip. `sortOrder` is the strip's order;
  Primary is always 0.
- **`InboxTab/changes`** is the standard /changes, and push `StateChange` carries an `InboxTab`
  state. A reorder reports every tab as updated.
- **`Thread.inboxTab`** is the tab the web shows the conversation in: one of the user's own, the
  built-in category, or `primary` when that category is switched off. Draw from this, not from
  `Thread.category`, when you know the capability.
- **`Email/query` `threadInboxTab: "<key>"`** lists exactly what the web lists in that tab. A
  switched-off tab matches nothing; a malformed key is `invalidArguments`.
- **`Thread/set` `{ "inboxTab": "<key>" }`** moves the conversation into a tab, pinned, as a drag on
  the web does. A tab the user does not have comes back in `notUpdated` with `invalidProperties`.

- **`InboxTab/set`** (`accountId` required, any account) is Settings → Categories. `create` takes a
  `name` and makes a tab of the user's own. `update` sets `name` of one of their own, `isEnabled` of
  a built-in (off moves its mail to Primary and re-sorts the mailbox on a worker, as the web's
  switch does) and `sortOrder` of any tab but Primary, which stays first and on; a moved tab lands
  at that place and the others keep their order around it. `destroy` removes one of the user's own
  and re-sorts its mail; a built-in is `forbidden`. A refusal the web shows as a message (an empty
  or taken name) comes back as `invalidProperties` with that message as the `description`, in the
  user's language: show it as it is.

`Thread.category` and `threadCategory` are unchanged, and `inboxTabs` in
[Preferences](#preferences-urnplmailparamsjmappreferences) says whether to draw tabs at all.

### Unified inboxes (`urn:plmail:params:jmap:unifiedinboxes`)

The user's inboxes as the web's sidebar draws them (#265): one or more named lists, each over a set
of accounts, plus **Other**, which holds the accounts the user took out of their own. Advertised at
the top of the Session, with `icons` (every icon name an inbox can carry), and on every account;
every account answers with the same list.

- **`UnifiedInbox/get`** (`accountId` required) lists every inbox in the sidebar's order. A
  UnifiedInbox is `{ id, name, icon, sortOrder, isOther, accountIds }`. `name` is null for an inbox
  the user did not name: call it "Inbox", or for Other "Other", in your own language. `icon` is a
  name from the capability's `icons` (`inbox`, `briefcase`, `piggy-bank`, …); map it to your own
  set. The names began as Font Awesome's and stay as they are, although the web app now draws
  Material Symbols. `accountIds`
  are the accounts whose Inbox it lists, **a list**, and an account can be in several inboxes
  (account groups, #783) — except Other, which holds only the accounts in none of the others.
- Draw an inbox the way the web does: the Inbox of its accounts as one list, with the tabs counted
  over those accounts only. The web leaves Other out while none of its accounts is switched on.
- **`UnifiedInbox/changes`** is the standard /changes, and push `StateChange` carries a
  `UnifiedInbox` state. An account added or removed changes which inbox lists it without a change
  here: fetch the inboxes again when the Session's accounts change.

- **`UnifiedInbox/set`** (`accountId` required, any account) is Settings → Inboxes. `create` takes
  `name`, `icon` and optionally `accountIds` and `sortOrder`. `update` sets any of those; Other
  keeps no name, and its `accountIds` cannot be set: an account leaves Other by being put in an
  inbox of the user's own, and goes there when taken out of its last one. An account that was in no
  inbox counts as being in the first, and stays there when it is added to another. An icon not in
  `icons` is stored as the inbox tray and reported back in `created` or `updated`. `destroy` sends
  the inbox's accounts to Other; Other and the user's last own inbox are `forbidden`. Refusals carry
  the web's message as the `description`, in the user's language.

### Label groups (`urn:plmail:params:jmap:labelgroups`)

Every mailbox owns its labels (#1347), so two accounts with an "Invoices" label are two labels and
two Mailboxes. The web lists them as one row in LABELS, and this is that row, so an app draws the
same list. Advertised on every account; every account answers with the same rows.

- **`LabelGroup/get`** (`accountId` required) lists the rows depth first, in the web's order. A
  LabelGroup is `{ id, name, path, parentId, sortOrder, color, myColor, isHidden, mailboxes }`.
  `id` is the path with case and Unicode form folded; `mailboxes` is a list of
  `{ accountId, mailboxId }`, the Mailboxes the row is made of. Opening the row lists the mail in
  any of them (`Email/query` with an `operator: "OR"` of `inMailbox` filters). `color` is the user's own colour for the row, else the first Mailbox's
  label's. Leave out rows with `isHidden`.
- The rows are always merged. `labelsApart` and `labelsByAccount` in
  [List view](#list-view-urnplmailparamsjmaplistview) say how the web draws them: apart lists
  each Mailbox of a row on its own, with its account's name; by account lists them under each account.
- **`LabelGroup/changes`**: the rows are derived, so the state is a hash of the list. The same state
  answers no changes; any other is `cannotCalculateChanges`: fetch the rows again. Ask after a
  Mailbox change, which is what moves them.
- **`LabelGroup/set`** (`accountId` required, any account) updates `myColor` (a label colour, or
  `null` for the labels' own) and `isHidden`: the user's own look for the row, as the row's pencil
  on the web sets it. Rows are not created or destroyed; make, rename and delete the Mailboxes.
- **`LabelGroup/apply`** is Label as and Move to a row, as the web does them: `{accountId, groupId,
  emailIds, action}`, `action` being `add`, `remove` or `move`, one call per account. Each email is
  filed under its account's label with the row's path, which the server makes where the account
  owns its labels, so the app never picks the Mailbox. `move` takes off the label of
  `fromMailboxId` (the list it is moved from), or the inbox when that is left out. On a plain IMAP
  or Outlook account with no label of the path, moving means a new folder on the mail server that
  other mail apps see too: without `makeFolder` nothing is done and the answer says
  `folderNeeded: true`. Ask the person, then call again with `makeFolder: true` to make it, or
  `false`, which leaves that account's mail where it is. The answer is `{accountId, groupId, action,
  applied, notApplied, folderNeeded}`; `applied` lists the emails acted on, `notApplied` a SetError
  per email id not found. An account that cannot have the label is `forbidden`, a folder the server
  refused `serverFail` with its words.

### Pins (`urn:plmail:params:jmap:pins`)

A pinned conversation or email is drawn at the top of every mailbox list it is in (#654, #615). A
pin belongs to plMail: no mail server stores it. It is kept where it was made, on a conversation
(from the conversation list) or on one email (from the email list, see
[List view](#list-view-urnplmailparamsjmaplistview)), and each list shows both.

- **Keyword `$pinned`** is on an email that is pinned on its own, or that is the newest received
  email (not filed as Sent or Drafts) of a pinned conversation. So a conversation is pinned when any
  of its emails carries it: in a conversation list, show it pinned if any of its emails does.
- **Setting `$pinned`** with `Email/set` pins that email. **Clearing it** takes off whatever pinned
  that email, the conversation's pin included, as the web's thumbtack does. To unpin a
  conversation from a conversation list, clear it on every email of it that carries it. The emails
  whose keyword changes come back in your next `Email/changes`. `hasKeyword: "$pinned"` filters by
  it.
- **`Email/query` sort property `pinned`** is 1 for an email carrying `$pinned`. Sort
  `[{ "property": "pinned", "isAscending": false }, { "property": "receivedAt", "isAscending": false }]`
  to page a mailbox pinned-first, as the web does; with `collapseThreads` the pinned email
  represents its conversation.
- **The capability**, at the top of the Session only, carries the user's choices:
  `{ reminderAt, durationDays, keepOnMove, pinnedCount }`. `reminderAt` is how many pins the user
  wants before being asked "pin anyway?" (0 is never). `pinnedCount` is how many they have,
  conversations and emails together, as of the Session. Ask the question yourself before you set
  `$pinned`: the server never refuses a pin. `durationDays` (null for forever) is applied by the
  server when the pin is made.
- A pin ends on its own after `durationDays`. The server clears ended pins every 15 minutes, and
  they arrive as `Email/changes` like any other keyword change.
- A mailbox change made with `Email/set` follows `keepOnMove` for that email's own pin, as a move
  on the web does. Moving into Trash or Spam always takes the pin off.

### List view (`urn:plmail:params:jmap:listview`)

Whether the user reads mail as conversations or as single emails (#615), switched on the web from
any list's sort menu or Settings, and whether labels are listed under each account (#690). At the
top of the Session only: `{ "conversationView": true, "labelsByAccount": false, "labelsApart": false }`.

- `true`: list with `Email/query` and `collapseThreads: true`, one row per conversation.
- `false`: list with `collapseThreads: false`, one row per email, and act on that email alone.
  The mailbox filters already match each email by its own mailboxes, so your own replies are in
  Sent and not in the Inbox. Unread counts are counted in emails.

**`labelsByAccount`** (#698). `false`: one list of labels, drawn from
[Label groups](#label-groups-urnplmailparamsjmaplabelgroups) — one row per name across the
mailboxes, or with **`labelsApart`** each mailbox's label on its own row with the account's name. `true`: each account lists its own labels, nested, beside its folders, and the
merged list keeps only labels on no account. A label is shared when the same `labelId` is on more
than one account; mark it. Rename one from under an account for that account alone:

```json
["Mailbox/set", {"accountId": "1", "update": {"42": {"name": "Trips", "plmail:renameScope": "account"}}}, "r"]
```

Where the label is on other accounts too, this account's part is split off as a label of its own;
where another label already has the name, this account's part joins it ("Flights2" back to
"Flights"), and a name a label on this account already has is refused. The Mailbox keeps its id,
and its `labelId` changes when it joins or splits. Such an update takes `name`, `parentId` and
`color` only. `"label"`, or no scope at all, renames the label everywhere. A Mailbox created with
`Mailbox/set` is bound to the account it is sent to straight away and reaches its provider, as
"New label…" under an account does on the web.

Like the other hints at the top of the Session, these are as of the Session: fetch the Session
again when they change.

### Remote images (`urn:plmail:params:jmap:remoteimages`)

Whose remote images load without asking ([#934](https://github.com/karatektus/pl_mail/issues/934)):
the same list as the web's "Always show images from this sender", per **user**, so the phone and
the browser agree. At the top of the Session: `{ "alwaysShowImages": false }`, the user's switch
to load every message's images.

- **`TrustedImageSender/get`** (no `accountId`) returns every entry as `{ id, address, kind }`.
  `kind` is `address` (that sender), `pattern` (a `*` in the local part, matching anything there,
  everything else literal) or `domain` (`address` is `*@domain`). A sender's images load when an
  entry of either kind matches its address, compared in lower case.
- **`TrustedImageSender/set`**: `create` with `{ "address": … }` trusts an address, a pattern or a
  domain (`*@x.org`, `@x.org` and `x.org` all mean the domain); trusting it twice answers with the
  entry already there. `destroy` removes one entry. plMail's `distrust`, a list of addresses, is
  the reader's "Stop showing": every entry that trusts the sender goes, and their ids are in
  `destroyed`. Entries are not updated.

The state token is a hash of the list: when it moves, read the list again.

### Reactions (`urn:plmail:params:jmap:reactions`)

Gmail's emoji reactions ([#1151](https://github.com/karatektus/pl_mail/issues/1151)), drawn on the
Email they answer and sent by the server. At the top of the Session: `{ "sendReactions": false }`,
the user's switch — off by default, and off means the client offers no way to send one.

- **`Email/get`** has four more properties, returned only when named in `properties`:
  - `reaction`: the emoji when this Email is a reaction, else `null`.
  - `reactionTo`: the id of the Email it is drawn on. Hide this Email in the conversation when it is
    set, as the web does; when it is `null` the reaction's message is not here and the Email stays.
  - `reactions`: one entry per emoji, `{ emoji, count, people, mine }` — `people` the names of the
    others who chose it, `mine` whether the user did.
  - `canReact`: whether to show the button. It already includes the setting, the shared mailbox's
    send right and Gmail's limits; check nothing else.
- **`Email/react`** `{ accountId, emailId, emoji }` builds the reaction (a reply to everybody) and
  sends it after the same hold as a written mail (the person's `undoSendSeconds`). It answers
  `{ accountId, emailId, undoWindow, newState }` with the reaction's own Email id and how many
  milliseconds Undo may be offered for; `0` when undo send is Off, then offer none.
  `invalidArguments` for anything that is not exactly one emoji; `forbidden` with a `reason`
  (`settingOff`, `mailingList`, `tooManyRecipients`, `notAddressed`, `tooManyReactions`, …) and a readable `description` when the server refuses.
- **`Email/unreact`** `{ accountId, emailId }` takes a reaction back while it is held
  ([#1155](https://github.com/karatektus/pl_mail/issues/1155)), as Gmail does for its Undo Send
  window. `emailId` is the reaction's id from `Email/react`. It answers
  `{ accountId, emailId, newState }`: the reaction's Email is destroyed and the Email it was drawn
  on changes. `cannotUnsend` when it has already left; then nothing changed and the chip stays.

A reaction arriving changes the Email it answers, so that Email comes back in `Email/changes` and
its `reactions` should be read again.

### Saving attachments to integrations (`urn:plmail:params:jmap:integrations`)

The web reader's "Save to…" ([#936](https://github.com/karatektus/pl_mail/issues/936)): the
**server** uploads an email's attachment to one of the user's connections — Paperless-ngx,
Nextcloud, WebDAV, a photo library, any provider that can take an upload — so the bytes never pass
through the client. Per **user**; the Session entry is an empty object.

- **`Integration/get`** (no `accountId`) returns the connections "Save to…" offers: active and able
  to take an upload. Each is `{ id, name, provider, providerName, destinationKind, acceptedTypes,
  defaultDestination, lastDestination, isHealthy, lastError }`. `destinationKind` is `folder`,
  `album` or `tag`. `acceptedTypes` is null for "anything" or a list of media-type patterns
  (`["image/*", "video/*"]` for a photo library): do not offer an attachment of another type.
  `defaultDestination` is the one configured in the web's settings; `lastDestination` is where the
  last chosen save went. No credentials or hosts are included.
- **`Integration/upload`** takes `{ accountId, integrationId, blobIds, destination? }`. `blobIds`
  are attachments' `blobId`s from `Email/get` in that account. Without `destination` each goes to
  the connection's default, as a save without the picker does on the web; with one (a folder, album
  or tag id) it is checked against the service first and remembered as `lastDestination`. The
  response lists `uploaded` blobIds and `notUploaded` as SetErrors: `notFound` (not an attachment
  of this account), `unsupportedType` (a type the service refuses) or `serverFail` with the
  service's reason. The call returns when the uploads are done.

The other direction, the web composer's "Attach from…"
([#938](https://github.com/karatektus/pl_mail/issues/938)): the server fetches a file from a
connection into the account, and the client attaches it like anything it uploaded. `Integration/get`
lists every connection that can do either; `canUpload` marks those "Save to…" offers and
`canAttach` those the picker offers. `canThumbnail` says its files have previews, and
`isMediaLibrary` that it is a photo library (Immich, Google Photos), which the web's picker draws as
a grid of photos rather than a list of names.

- **`Integration/browse`** takes `{ integrationId, folderId?, cursor?, query? }` and returns one
  folder: `entries`, each `{ id, name, kind, isFolder, size, type, modifiedAt }`, plus `breadcrumb`
  (root first), `shortcuts`, `nextCursor` for the next page and `canSearch`. Without `folderId` it
  is the root; `query` searches within the folder where `canSearch`. Ids are opaque. Open a folder
  (a person in a photo library is one too) by passing its `id` as `folderId`. A service that cannot
  be reached is a `serverFail` with its reason. `buckets` is the web picker's date bar, a photo
  library's months newest first, each `{ cursor, label, count, title, month }` (`month` is `2026-07`, `title` its English name):
  pass `folderId: "timeline"`
  with a bucket's `cursor` to open the library at that month. It is empty in a folder, an album, a
  person and a search.
- **Previews** ([#943](https://github.com/karatektus/pl_mail/issues/943)): the capability's
  `thumbnailUrl` is a template like `downloadUrl`, with `{integrationId}` and `{fileId}` (the
  entry's `id`, URL-encoded). `GET` it with the usual credential; it answers an image, or 404 when
  the file has no preview, so draw your own icon then.
- **`Integration/fetch`** takes `{ accountId, integrationId, fileIds }` and stores each file as an
  upload of that account, exactly what `POST /jmap/upload` would make of it. `created` maps each
  file id to `{ blobId, type, size, name }`; put the `blobId` in an `Email/set` attachment as with
  any upload. `notCreated` has `tooLarge` (over the composer's attachment limit) or `serverFail`.

### AI features (`urn:plmail:params:jmap:ai`)

The web's AI features, for an app ([#946](https://github.com/karatektus/pl_mail/issues/946)):
writing help in the composer, a summary of a conversation and translating a message. The **server**
makes every model call; the host, the model and any key stay there. Per **user**: the Session entry
is `{ "features": { … } }`, one key for each feature this person may use. A feature switched off —
by the installation or in the person's own Settings → AI — is absent, so offer only what is listed.
A server without the capability has none of this. Ignore feature keys you do not know: more will
come, and each will use the same object.

Every feature runs as an **`AiJob`**, because a model can take a minute to answer and a phone does
not hold a connection that long. Start one, then poll it.

- **`AiJob/set`** `{ accountId, create: { "k1": { feature, input, onlyStored? } } }`. `feature` is a
  key of `features`, `input` what that feature takes (below), with ids from `accountId`. `created`
  holds the whole job: often already `done`, when the answer was stored (a message translated
  before, on the web or another phone). Otherwise the work starts once the response has gone.
  `onlyStored: true` never asks the model: it answers what is stored, even out of date, or a
  `failed` job with `error: "notStored"`. `notCreated` SetErrors: `forbidden` (switched off),
  `notFound` (an id not in this account) or `invalidProperties` with a `reason`: `unknownFeature`,
  `unknownTask`, `tooShort`, `empty`, `encrypted`, `invalid`. `destroy: [id]` stops a job: the model
  call is dropped and nothing is stored.
- **`AiJob/get`** `{ accountId, ids }` returns `{ id, feature, status, text, result, error, created }`
  per job. `status` is `waiting` (the model is loading or reading — say so, it can take half a
  minute), `generating` (writing; `text` is what it has written so far), `done` (`result` is the
  answer) or `failed` (`error` is a kind, such as `timeout`, `unreachable` or `no_answer`; show a
  generic "could not answer"). Poll every second or two until `done` or `failed`. A job is kept for
  an hour.

The features, and what each takes and gives:

| `feature` | capability | `input` | `result` |
|---|---|---|---|
| `writing` | `tasks` (`reply`, `shorten`, `formal`, `proofread`), `systemPrompt` (the person's note, to prefill an editable box), `readsReply` | `task`, `draft`, `subject`, `inReplyToEmailId`, `systemPrompt` | `{ text }` |
| `summary` | `minMessages` | `threadId`, `full` | `{ text, fresh, partial, full }` |
| `translation` | `language` (the person's choice, or null) | `emailId`, `language` (your interface language) | `{ text, from, fromLabel, alreadyInTarget, partial, leavesOutQuote, fresh }` |

- **Writing** answers in plain text for the composer to insert or to replace the draft with. The
  conversation is read on the server from `inReplyToEmailId`, as deep as the person's setting says.
  Leave `systemPrompt` out to use their saved note; send `""` to set it aside for this attempt.
  Nothing is saved.
- **Summary** is stored per conversation and shared with the web. Open a thread with
  `onlyStored: true` to show a stored one; `fresh: false` means the conversation has moved on, so
  offer to summarise again. `partial` means the model saw only the recent part of a long
  conversation; offer `full: true` then, which reads all of it on the server's worker and can take
  minutes. `full` in the result says a summary of the whole conversation is what is shown.
- **Translation** is stored per message and language, and shared with the web. `fromLabel` names
  the source language in `language`. `alreadyInTarget` with an empty `text`: the message is in the
  reader's language and nothing was translated. `partial`: only the beginning of a long message was
  translated; `leavesOutQuote`: the quoted history of a reply was left out.

Everything a model wrote is marked as such, as the web marks it: the violet-to-blue gradient means
AI, a translation is shown on a dashed violet sheet with an "AI" mark in its lower right corner, and
"Show original" is always one tap away.

### Notification settings (`urn:plmail:params:jmap:notifications`)

Which mail is worth a notification, chosen once per **user** and not per device: the same switches
on the web, in every browser and in your app. The server applies them to browser pushes itself. Your
app still receives every `StateChange` (it needs them to sync) and applies them before it rings.

- **`NotificationSettings/get`** (no `accountId`; the singleton id is `"singleton"`) returns
  `{ id, scopes, skipRead }`. `scopes` is the list of switches that are **on**, always spelled out:
  `["category:primary"]` for a user who never chose. A key is `category:<built-in>`,
  `tab:c<id>` for a tab of the user's own (the `InboxTab` id after the prefix), or
  `label:<labelId>` (`Mailbox.labelId`, so one switch covers the label in every account).
  `skipRead` is the browsers' "Only notify for unread mail"; an app that already knows what is read
  has no need for it.
- **`NotificationSettings/set`** `update: { "singleton": { "scopes": [...], "skipRead": bool } }`.
  `scopes` replaces the whole list; a key that could never be a scope is `invalidProperties`. A key
  for a tab or label that no longer exists is kept and simply never matches. `create` and `destroy`
  are refused with `singleton`.
- The state is a hash of the object, not a sequence: there is no `/changes`. Read it again when you
  open your notification screen and on each sync.
- The Session's capability carries `scopePrefixes` and `defaultScopes`.

Which scopes one message falls under: the tab the web shows it in when it is in the Inbox
(`Thread.inboxTab`; `category:primary` for everything in the Inbox when `inboxTabs` is false), plus
`label:<id>` for each label without a role. Where the inbox has no tabs the Inbox label also counts.
Sent mail and drafts fall under nothing.

### Preferences (`urn:plmail:params:jmap:preferences`)

The rest of what a person sets under Settings on the web: profile, reading, the list, the sidebar,
pins, notification content, encryption and Libravatar. Each property is the same value the web reads,
so a change in your app shows on the web and the other way round.

- **`Preferences/get`** (no `accountId`; the singleton id is `"singleton"`) returns every property:
  `firstName`, `lastName`, `jobTitle`, `phone`, `timeZone` (IANA, `null` for the server's default),
  `locale` (`null` for the server's default), `markReadAfter` (seconds, `0` at once, `null` never),
  `archiveMarksRead` (the server marks mail read when you archive it and unread again when you put it
  back; send no `$seen` with either), `conversationView`,
  `newestFirst`, `swipeLeft`, `swipeRight`, `deleteNowButtons`, `searchSort`, `accountInboxTabs`,
  `labelsByAccount`, `labelsApart`, `foldersInLabels`, `pinDurationDays` (`null` until unpinned), `pinKeepOnMove`,
  `pinReminderAt`, `notificationContent`, `protectSubject`, `autocryptHeader`, `attachPublicKey`,
  `signPlainMail`, `blockPartialEncryption`,
  `lookUpKeyServers`, `publishLibravatar`, and the sorting card: `inboxTabs` (draw tabs at all),
  `tabSorting` (`rules` or `assistant`: what files mail into the tabs) and
  `tabSortingOverridesProvider` (whether that outranks the mail provider's own answer). A change to
  either of the last two re-sorts the mailbox on a worker. And Settings → Assistant:
  `assistantFeatures` (`{ search, categorise, writing_help, summary, contact_help, translation }`,
  the person's own switch for each; a patch may name any of them), `assistantAboutMe`,
  `assistantInstructions`, `assistantReplyContext` and `assistantTranslateInto` (`null` for the
  person's language). Switching on a feature the installation does not offer is refused. And the rest
  of Reading and writing: `messageList` (the list's look: `layout`, `preview`, `attachments`,
  `labels`, `sender`, `date`, `messageCount`, `replied`, `star`, `avatars`, `accountCorner`,
  `unreadEmphasis`, `tabUnreadCount`; a patch may name any of them; draw your rows by them where
  your design allows), `forwardQuoteFolded`, `sendFeedback` (`optimistic` gives the screen back
  at once, `hold` waits until the server has the message) and `undoSendSeconds`
  ([#1228](https://github.com/karatektus/pl_mail/issues/1228)): how long a send is held so it can
  be called off, one of `undoSendChoices`; `0` is Off. Send with `HOLDFOR` set to it (none for `0`)
  and offer Undo for two seconds less, as the web does; with `0` offer no Undo. And
  `sendAndArchiveByDefault` ([#1012](https://github.com/karatektus/pl_mail/issues/1012)): whether the
  Send button of a reply also archives the conversation, once the mail has gone; keep the other
  choice beside it. And `startMailbox` ([#1403](https://github.com/karatektus/pl_mail/issues/1403)):
  where plMail opens. `inbox` (also what nothing chosen reads as), `all` (All Mail), `starred`,
  `inbox:<id>` (a unified inbox, by its `UnifiedInbox` id) or `label:<path>` (a label row, by its
  `LabelGroup` path). Open there when your app starts; if that inbox or label row is no longer in
  your lists, open the Inbox and leave the value alone, as the web does. A malformed value is
  `invalidProperties`; a place that has gone since is not, because it may come back.
- **`Preferences/set`** `update: { "singleton": { ... } }` with any of them. A patch is checked whole:
  a value out of range is `invalidProperties`, naming the property, and nothing in that patch is
  written. Values are refused, never clamped. `updated` reports what the server changed (a trimmed
  name, an emptied optional field read back as `null`). `create` and `destroy` are refused with
  `singleton`.
- The state is a hash of the object; there is no `/changes`.
- The Session's capability carries the choices and ranges: `locales`, `swipeActions`, `searchSorts`,
  `markReadMaxSeconds`, `pinDurationMaxDays`, `pinReminderMax`, `tabSortings`, and
  `tabSortingAssistant`: whether `assistant` may be chosen. The web offers it greyed out when not;
  setting it anyway is accepted, and mail the assistant has not judged is sorted by the rules.
  For the assistant: `assistantFeatures` (the features the installation offers; show the others as
  switched off by the administrator), `assistantReplyContexts`, `translationLanguages`,
  `assistantAboutMeMax` and `assistantInstructionsMax`. A longer text is refused, not cut.
  `messageList` maps each list key to its choices (the switches as `[true, false]`), and
  `sendFeedbacks` lists the send feedback choices, `undoSendChoices` the undo send times in
  seconds (`[0, 5, 10, 20, 30]`).

### Settings for an app's settings screens (`urn:ietf:params:jmap:usersettings`)

Every user setting of the web, described so an app can draw its settings screens from the server
instead of copying the web's cards. A setting the web gains reaches your app without a release.

- **`UserSettings/get`** (no `accountId`; `ids` may name settings, `null` for all) returns `list`,
  one object per setting, and `tree`: the areas, pages and cards in the web's order, each with
  `id` and `label`, and `visible` on a page. A setting carries `id`, `area`, `page`, `card`,
  `type`, `label`, `hint`, `keywords` (for your search, from the web's ⌘K index), `visible` and
  `url` (the card on the web). Text is in the person's language. Hidden settings stay listed, so
  search still finds them; draw them only when `visible`.
- `type` is `boolean`, `choice` (`options`: `value`, `label`, `hint`), `number` (`min`, `max`,
  `step`, `unit`; a fraction where `step` is one, as for the glass sliders, a whole number
  otherwise), `text` (`maxLength`, `multiline`), `color` (`"#rrggbb"`) or `link`. Every type but
  `link` has `value`,
  `default`, `enabled` with `disabledReason` (an administrator's switch, say), and `nullable`
  with `nullLabel`: `null` is a value of its own there ("Never", "Server default").
- A `link` is anything that needs a screen of its own. `screen` names it (`filters`,
  `inboxTabs`, `unifiedInboxes`, `labels`, `templates`, `accounts`, …) for an app that has an
  editor for it; open `url` otherwise, and for a `null` screen, which is the web's alone. A `type`
  your app does not know is drawn as a link too.
- **`UserSettings/set`** `update: { "<id>": { "value": … } }`. Each setting stands on its own, as
  a row of the web's cards does: a refused value is that setting's `notUpdated`, with a
  `description` in the person's language to show under the row, and the others are written.
  `updated` carries `{ "value": … }` where the server stored something else (a trimmed name).
  Setting a `link` is refused.
- The state is a hash of every value; there is no `/changes`.
- The Session's capability carries `types` and `serverVersion`, the version the web's footer
  shows, for "Server … · App …" beside the account.

### Filters (`urn:plmail:params:jmap:rules`)

The filters a person edits, as Settings → Filters on the web keeps them: their own, and the own
filters of each shared mailbox they manage. Every rule about what a filter may say lives on the
server; an app sends what the person built and shows the server's answer.

- **`MailRule/get`** (no `accountId`) returns the filters in the order they are tried: `name`,
  `accountId` (`null` for every account; a shared mailbox's own filter names the mailbox),
  `ofMailbox`, `runsOn`, `conditions`, `actions`, `isEnabled`, `stopProcessing`, `sortOrder`, and read-only
  `runState` (`idle`, `queued`, `running`, `completed`, `failed`) and `runProcessed`. Beside `list`,
  `mailboxes` names the accounts whose own filters the person edits.
- `runsOn`, on a person's filter, lists the accounts it runs on: each runs a copy of it, naming its
  own label with the same path, and the copies are not listed as filters of their own. It is `null`
  on a mailbox's own filter. Set it on `MailRule/set` to tick and untick mailboxes, each one of
  `mailboxes`; a new filter without it runs on every mailbox of the person's own. Every change to
  the filter reaches its copies; updating a copy of someone else's filter on its own stops it
  following. `MailRule/run` on a filter queues its copies.
- `conditions` is the same tree `Email/query` takes as its filter, `{}` for every message, limited
  to the vocabulary the Session's capability lists. `hasLabel` and `notLabel` name a label id, as
  `Mailbox.labelId` gives it.
- `actions` is a list of `{type, …}`: `applyLabel`, `removeLabel` and `moveToFolder` carry
  `labelId`; `fileInCategory` carries `inboxTabId` (an InboxTab id); `saveToIntegration` carries
  `integrationId` and may carry `folder`; `markRead`, `star`, `archive`, `trash` and `markSpam` carry
  nothing else.
- **`MailRule/set`** creates, updates and destroys, with `ifInState`. `ofMailbox: true` on create
  makes a shared mailbox's own filter, with `accountId` naming the mailbox; it cannot change
  afterwards. The checks are the web's: a condition or action it would not store is
  `invalidProperties`, naming it. A create reports every property it was not sent.
- **`MailRule/preview`** `{conditions, ruleAccountId, ofMailbox}` answers what the web shows under
  its editor: `valid`, and then `count` (at most 500) and `capped`, or `error` naming what is wrong.
  Call it as the person edits instead of checking anything in the app.
- **`MailRule/run`** `{ids}` applies filters to the mail already there, as the web's Run does:
  queued, and `runState` tells how far it got. `notQueued` gives `notFound` or `alreadyRunning`.
- The Session's capability carries `conditions` (by kind), `keywords`, `operators`, `actions`,
  `maxConditions` and `maxDepth`.

> **This IS reachable over JMAP.** `Appearance/get` and `Appearance/set` serve the singleton object
> (id `"singleton"`, no `accountId` — it hangs off the `User`), and the Session's appearance
> capability publishes the vocabularies and ranges: `themes`, `logoStyles`, `logoMotifs`, `layouts`, `densities`,
> `backgroundKinds`, `backgroundPresets`, `unreadEmphases`, `fontFamilies`, `ranges.previewLines`,
> `ranges.fontScale`, `ranges.popoverAlpha`. Model the same two-axis Theme×Layout shape with the same semantic tokens and
> read the server's values into it. Two things to know before writing: booleans are validated
> strictly, so `"1"` and `"0"` are refused rather than coerced; and the three per-surface densities
> take an explicit JSON `null` to mean "follow the global density", which is a different instruction
> from leaving the key out. The rule being enforced is "don't hardcode a palette". The
> export format already exists, so it is a small addition.

> **`logoStyle` is read-only, and it is the mark the user is actually looking at.** The value is one
> of the fixed set the Session publishes as `logoStyles` — `"berry"` (the product default),
> `"product-blue"`, `"petrol-copper"` and twenty-nine more — so a client that maps them onto assets
> of its own can check the list at discovery time and know when it is holding one it has nothing
> for. Treat an unrecognised value as the default rather than as an error; the set grows.
>
> It cannot be set. Not an oversight and not a permission: on the server it is *derived*, from the
> theme, from whether the user has unlinked the mark from the theme, and only then from a stored
> colourway. Every one of the thirty-two is also a theme name, and by default picking a theme
> dresses the mark to match — which is why what you read back is the mark as the web draws it in the
> topbar and the favicon, not a column. Sending `logoStyle` with a *different* value is refused with
> `invalidProperties`; sending it with the value you just read is accepted and ignored, so
> get → change one field → set works as it does for every other property. **To move the mark, set
> `theme`** — the new colourway comes back in that call's `updated` map. Unlinking the mark from the
> theme is a web-only setting today.

> **`logoMotif` and `logoPaint` are the logo as the user sees it, and both are read-only.** On the web
> the logo is two choices: an icon, then its paint. The icon is the pl mark or one of nine motifs, from
> the Session's `logoMotifs` — `"pl"`, `"blue-horn"`, `"at-horn"`, `"love-letter"`, `"airmail"`,
> `"happy-mail"`, `"snail-mail"`, `"mailbox"`, `"pl-stamp"`, `"wax-seal"`. The paint is `"original"`,
> the motif's own design, or one of `logoStyles`. For `"pl"` the paint is always a colourway, and always
> the value `logoStyle` holds; `"original"` only ever comes with one of the nine motifs. `logoStyle`
> keeps its meaning beside them — the pl mark's colourway, whatever the icon — so a client that knows
> only the mark goes on drawing the mark. Treat an unrecognised motif as `"pl"` and an unrecognised
> paint as `"original"`; both sets grow.
>
> What an icon looks like in a paint is not on the wire, and should not be transcribed. Every icon ×
> every paint → the colour of each of its parts is one table, printed by
> `php bin/console app:branding:export-paints` in the schema of
> [`logo-paints.json`](../tests/Domain/Enum/Theme/fixtures/logo-paints.json): a part is a `#rrggbb`, a
> `null` for a part not drawn, or seven gradient stops. Generate your assets from that output and
> regenerate them when it changes. For a picture rather than a table,
> `/branding/icon/{motif}/{paint}.svg` serves the icon as its rounded tile, with no session needed.
>
> Neither can be set: both are refused a *different* value with `invalidProperties` and accept an echo,
> exactly like `logoStyle`. The icon is chosen in the web UI.

> **Radius applies to panes, not controls.** Modals, the compose window, dropdowns, menus and toasts
> take `--app-radius`. Buttons, inputs, chips and list rows keep a *fixed* small radius — they must
> not grow to 2rem corners. This distinction is deliberate and easy to get wrong.

### Semantic colour tokens

Never reference raw palette values. Build your client against the same semantic token set the CSS
uses, so a theme change re-resolves everything at once. The canonical list lives in the
`@theme inline` block of [app.css](../assets/styles/app.css):

| Token | Use |
|---|---|
| `surface` | Card / pane background. |
| `line` | Hairline dividers (very low alpha). |
| `raised` / `hover` | Subtle raised fills and hover states. |
| `ink` / `ink-soft` / `ink-muted` / `ink-faint` | Text, in four decreasing weights of emphasis. |
| `accent` / `accent-strong` / `accent-soft` / `accent-ink` | The accent and its variants. |
| `sunken` | Recessed wells (inputs backgrounds, code blocks). |
| `field` / `field-border` | Form controls. |
| `danger` / `warning` / `success` / `info` | Status. Each has a `-soft` background variant. |
| `inverse` / `inverse-ink` | Tooltips and inverted chips. |

Composed surfaces: `pane` (card with border + shadow), `pane-flat` (no shadow), `popover` (**fully
opaque** — a translucent dropdown over a photo grid is illegible), `main-pane` (the content card,
respects `mainTint`/`mainAlpha`), and `app-bg` (the gradient/image background plus scrim).

### The mail sheet — where the theme stops, and how it stops

Rendered mail bodies do not take the app's palette. Mail arrives authored for a white background, so
handing it a dark surface produces black text on black. The web UI's `mail-sheet` utility redeclares
the palette channels locally so *everything inside* — including your own chrome, if you nest any —
resolves to light values.

**On the web that is the light sheet, and in a dark theme it is a choice.** On a phone it cannot be:
a mail app whose reading pane is the one screen that stays white at night is not acceptable, and
users will say so. Since #230 the web follows the phones too: with the appearance's `darkReading`
on (the default), a dark theme's sheet is the theme's own main surface and every message is
restyled or redrawn as below, with **Show as sent** above it (the third row does not arise
there: the sanitizer inlines a mail's `<style>` and its media queries go with it). Off, the sheet
stays light in every theme. A native client may read `darkReading` to do the same; the phone apps adapt in any dark
theme regardless.

So a client should render dark — but **not by inverting everything**, which is the approach
that reliably looks broken. Photographs come out as negatives, logos come out in the wrong brand
colours, and a message that already ships its own dark styles double-inverts into something worse
than either extreme.

Choose a strategy per message, from what its HTML declares about itself:

| The message | What to do |
|---|---|
| Brings no colours of its own — a typed reply, most personal mail | **Restyle it** in your dark palette. Nothing is inverted, so nothing can look like a negative. This is the best available result. |
| Has a palette of its own — newsletters, anything designed | **Invert with `hue-rotate(180deg)`**, then invert `img`, `picture`, `video`, `svg` and background-image elements *back*. That second rule is the one everyone forgets, and skipping it is what gives inversion its reputation. |
| Already declares `prefers-color-scheme` | Tell it the scheme is dark and **leave it alone.** The sender did the work. |
| Any of the above, in light appearance | Render exactly as sent. |

Two things follow. **Offer a way back to the original** wherever you transformed a message —
inversion gets some mail wrong, and being told a mangled message is fine is worse than seeing that it
was mangled. And note `invert`+`hue-rotate` is a matrix approximation rather than a true HSL
rotation, so round-tripped colours come back desaturated, the strong ones visibly (a yellow button
turns beige); that is the cost of the technique.

**The web no longer pays it.** It redraws a mail with a palette colour by colour instead, in OKLab:
the page becomes the sheet, a white card on a grey page is lifted from it by the contrast it was sent
with, a tint a dark tint of the same hue, a grey text swaps ends, and vivid or
already dark colours stay, with text lightened until it reads at 4.5:1. Nothing is filtered, so
pictures need no turning back. Inversion is its fallback. The code is `plan()` in
`templates/mail/_frame_script.js`, plain JavaScript a client with a web view can copy; inverting is
still fine where that is not an option.

What has not changed: **never pass the user's *theme* into the message renderer.** The message gets
one of the treatments above, worked out from the sheet and its ink, not the accent colour, the pane alpha or the background image.

### Layout and navigation

**Desktop / tablet (≥768px)** — three regions:

```
┌──────────────────────────────────────────────┐
│ topbar: search, sync, account, settings      │
├────────────┬─────────────────────────────────┤
│ sidebar    │ list        │ reading pane      │
│ Compose ▸  │ (threads)   │ (thread)          │
│ Inbox   12 │             │                   │
│ Starred    │             │                   │
│ Sent       │             │                   │
│ Labels…    │             │                   │
└────────────┴─────────────────────────────────┘
```

The sidebar collapses to a **56px icon rail** (state persisted; on web it is applied before first
paint so the wide sidebar never flashes). Active and hovered nav rows use a Gmail-style pill that
runs off the left edge and caps with a full radius on the right.

**Mobile (<768px)** — the sidebar becomes a **slide-in drawer over a backdrop**, and list/reading
become **two stacked panes**: tapping a row replaces the list with the thread, and Back returns to
the list. On the web this is done with `history.pushState`, so the hardware/browser Back button works
naturally — a native client should map this to a standard navigation stack push.

Compose on mobile is **fullscreen**; on desktop it is a **docked window** in the bottom-right
(`fixed bottom-4 right-6`), and several can be open at once.

### The list row

From [`_thread_row.html.twig`](../templates/_partials/_thread_row.html.twig), one row shows:

- **Participants** — everyone who has written in the conversation, oldest first. Not the newest
  sender; that made every thread you had answered look like it came from you.
- **Subject**, falling back to a translated "(no subject)".
- **Snippet** — first ~100 chars of the latest message's plain-text body, tags stripped.
- **Message count** when > 1.
- **Date** — last message time.
- **State affordances**: unread (weight/indicator), starred, attachment paperclip.
- **Hover actions** (desktop): archive, trash, snooze, mark read/unread, label.

Unread and starred are exposed as `data-unread` / `data-starred` on the row, so styling keys off
state rather than duplicated classes. Mirror that: one row component, state-driven.

**Draft rule (subtle, get it right):** a row opens the *compose* surface instead of the reading pane
only when the row **is** the draft — i.e. a thread holding a single draft message, or a bare draft
message row. A real conversation carrying an unsent reply still opens the thread, and that draft is
edited from inside the reading pane. In the Drafts list this is overridden: every row there opens its
draft.

### Motion, gesture and touch

- **Motion is functional, not decorative.** Drawer slide, pane transition, toast in/out. No spring
  physics, no parallax, no hero animations on mail rows.
- **Honour reduced-transparency.** The CSS forces `paneAlpha: 1`, `popoverAlpha: 1`, `paneBlur: 0`,
  `scrimAlpha: 0` under `prefers-reduced-transparency: reduce`. Do the same, and honour
  reduced-motion too.
- **Safe areas.** The web app runs `viewport-fit=cover` and pads by `env(safe-area-inset-*)`. Native
  clients get this for free but must not let the compose dock or toolbar sit under the home indicator.
- **The web app has no swipe gestures on rows** — actions are buttons. A native client *should* add
  swipe-to-archive / swipe-to-trash, because that is the platform idiom; just make sure whatever a
  swipe does is also reachable as an explicit control, and is undoable.
- **Nothing scrolls the page sideways.** Panes scroll their own overflow. Toolbars that don't fit
  scroll horizontally with the scrollbar hidden.

### Copy and tone

Read [translations/](../translations/) for the actual strings. The register throughout is calm,
concrete and lowercase-ish — plain sentences, no exclamation marks, no "Oops!". Errors name the
cause. The UI ships in **English and German**; if you add strings, add both, and design for German
being ~30% longer.

### Accessibility baseline

- Text inputs render at ≥16px on small screens (below that iOS zooms on focus regardless of viewport
  settings). Match this.
- Everything clickable must look and behave clickable, and everything reachable by pointer must be
  reachable by keyboard/screen-reader.
- Icon-only controls carry `aria-label`s in the web UI. Carry accessibility labels natively.
- Contrast must hold in all six themes, which is precisely why the semantic tokens exist.

---

## 3. The API

### Which API to use

plMail exposes **JMAP** (RFC 8620 / RFC 8621) at `/jmap`. **This is the API for third-party and
native clients.** It is the only stable, documented, versioned surface.

The web UI's own routes (`/mail/*`, `/compose/*`, `/settings/*`) return **HTML and Turbo Streams**,
not JSON. They are internal, unversioned, CSRF-protected and will change without notice. Do not build
against them.

Known JMAP clients that already work against this server: **ltt.rs** (Bearer) and **Sterna** (Basic).
Testing against one of them is the fastest way to sanity-check your own implementation.

### Authentication

The JMAP firewall is **stateless** and accepts two credential types.

**App passwords — available today, and what you should use.**

The user creates one in **Settings → App passwords**. The secret is shown exactly once and looks
like:

```
plmail_<64 hex chars>
```

Only a SHA-256 digest is stored server-side, plus a 6-character hint so the listing can show which is
which. Tokens are **user-scoped, not account-scoped**: one credential enumerates every connected mail
account. They can be revoked individually. `lastUsedAt` is updated at most every 5 minutes, so it is
a coarse "recently active" signal, not an audit log.

Send it either way:

```http
Authorization: Bearer plmail_abc123…
```

```http
Authorization: Basic base64(user@example.com:plmail_abc123…)
```

If you send Basic, the username **is verified** against the token's owner — a wrong address is
rejected with a clear message rather than silently operating as whoever owns the token.

**JWT — wired, but not yet issuable.** The firewall accepts JWTs (for a future first-party app) and
the server generates a keypair on first start, but **there is currently no endpoint that issues
one**. A `Bearer` token that starts with `plmail_` is routed to the app-password authenticator;
anything else falls through to JWT.

Today, build against app passwords. But if you're writing the *first-party* app, a proper login
endpoint issuing short-lived JWTs is exactly the kind of thing to request — most of the plumbing is
already there. Don't fake a session layer on top of app passwords to get around it; ask.

**Failure shape** — `401` with `application/problem+json` and a `WWW-Authenticate: Basic
realm="plMail JMAP"` challenge:

```json
{ "type": "urn:ietf:params:jmap:error:unauthorized", "status": 401, "detail": "Invalid or revoked app password." }
```

### Session discovery

```http
GET /.well-known/jmap        (or GET /jmap/session)
Authorization: Bearer plmail_…
```

Returns the Session object. Everything else is discovered from it — **never hardcode the other
paths**, and always re-read `apiUrl` etc. from here:

```json
{
  "capabilities": {
    "urn:ietf:params:jmap:core": {
      "maxSizeUpload": 50000000,
      "maxConcurrentUpload": 4,
      "maxSizeRequestObject": 10000000,
      "maxConcurrentRequests": 4,
      "maxCallsInRequest": 32,
      "maxObjectsInGet": 500,
      "maxObjectsInSet": 500,
      "collationAlgorithms": ["i;ascii-numeric", "i;ascii-casemap", "i;unicode-casemap"]
    },
    "urn:ietf:params:jmap:mail": {},
    "urn:ietf:params:jmap:submission": {},
    "urn:plmail:params:jmap:push": {
      "vapidPublicKey": "BN…",
      "fcm": true,
      "fcmConfig": {
        "projectId": "plmail-abc123",
        "applicationId": "1:1234567890:android:0123456789abcdef",
        "apiKey": "AIza…",
        "senderId": "1234567890",
        "packageName": "de.pluetzner.plmail"
      }
    }
  },
  "accounts": {
    "7": {
      "name": "me@example.com",
      "isPersonal": true,
      "isReadOnly": false,
      "accountCapabilities": {
        "urn:ietf:params:jmap:mail": {
          "maxMailboxesPerEmail": null,
          "maxMailboxDepth": null,
          "maxSizeMailboxName": 255,
          "maxSizeAttachmentsPerEmail": 50000000,
          "emailQuerySortOptions": ["receivedAt", "sentAt", "from", "to", "subject", "size", "pinned", "relevance"],
          "mayCreateTopLevelMailbox": true
        },
        "urn:ietf:params:jmap:submission": {
          "maxDelayedSend": 2592000,
          "submissionExtensions": { "FUTURERELEASE": ["HOLDFOR", "HOLDUNTIL"] }
        }
      }
    }
  },
  "primaryAccounts": { "urn:ietf:params:jmap:mail": "7" },
  "username": "me@example.com",
  "apiUrl": "https://mail.example.com/jmap/api",
  "downloadUrl": "https://mail.example.com/jmap/download/{accountId}/{blobId}/{name}?accept={type}",
  "uploadUrl":   "https://mail.example.com/jmap/upload/{accountId}",
  "eventSourceUrl": "https://mail.example.com/jmap/eventsource?types={types}&closeafter={closeafter}&ping={ping}",
  "state": "…"
}
```

**Critical modelling detail:** *one JMAP account is exposed per connected mail account.* A user with
three mailboxes sees three JMAP accounts under one login. **The unified inbox is a client-side
concern** — you run one `Email/query` per account and merge the results yourself, ordering by
`receivedAt`. There is no server-side cross-account query.

`urn:plmail:params:jmap:push` is a **vendor extension** describing which push transports this
instance can actually deliver over; RFC 8620 defines no standard place for any of it.

| Key | Meaning |
|---|---|
| `vapidPublicKey` | Your `applicationServerKey` for a Web Push subscription. **Empty** means Web Push is unconfigured — don't offer it. |
| `fcm` | Whether Firebase is configured *and* switched on. Always present, `true` or `false`. |
| `fcmConfig` | The inputs to Android's `FirebaseOptions.Builder`. **Absent entirely when `fcm` is false** — not null. |
| `fcmEncryption` | `true` when an FCM subscription may carry `keys` and the server seals payloads with content in them — see [Sealed payloads over FCM](#sealed-payloads-over-fcm). Absent on a server that predates it, which refuses `keys` on an FCM create. |

`fcm` is always present so you can tell "this server does not do FCM" from "this server predates
FCM"; the right reaction to each is the opposite one. `fcmConfig` takes the opposite rule for the
opposite reason: a null object invites you to read `.projectId` off it and get null, and an absent
key cannot be dereferenced. Check `fcm` first.

Note `capabilities` advertises the push URN but the *supported* `using` list is Core, Mail and
Submission only. Do not put the push URN in `using`.

#### Push on Android

Web Push assumes a **push service**: something that owns the endpoint URL, holds the connection to
the device and receives the server's encrypted POST. Browsers ship one. A native Android app does
not, and Android's own service is FCM, which speaks its own protocol — `WebPushSender` cannot POST
to it.

So an Android client has three options:

1. **UnifiedPush.** The user installs a *distributor* app; it supplies an RFC 8030 endpoint and
   decrypts the RFC 8291 `aes128gcm` payload this server already sends. No server configuration at
   all.
2. **Firebase.** Nothing for the user to install, and what most Android users expect. Supported
   since the server gained `FcmSender`, and the admin has to paste a Firebase project's credentials
   before it works — Google then learns that a message arrived and when.
3. **An embedded distributor**, where the app holds the socket itself. Costs a foreground service
   and a permanent notification, per app.

**Initialising Firebase against a self-hosted instance.** The normal Android arrangement — a
`google-services.json` processed at build time — cannot work here: one APK serves every installation
and every installation has its own Firebase project. So the server publishes the four public values
instead, as `fcmConfig` above, and you build `FirebaseOptions` from them at runtime after fetching
the session:

```kotlin
val options = FirebaseOptions.Builder()
    .setProjectId(config.projectId)
    .setApplicationId(config.applicationId)
    .setApiKey(config.apiKey)
    .setGcmSenderId(config.senderId)
    .build()
```

All four ship inside every Firebase app's APK and are public by nature; the service-account key that
can actually *send* never leaves the server. If the instance registered several Android packages,
the one published is `de.pluetzner.plmail` (the Play Store app) where present, then
`de.plmail.google` (the APKs released on GitHub), and the first registered client otherwise.

`packageName` is the fifth value and the only one that is not an input to `FirebaseOptions`: it is
the Android package the other four were registered against, published so a client can compare it
with its own. Firebase binds a `mobilesdk_app_id` to one package and refuses a registration from
any other, so an instance whose project registers a package your build does not use is complete,
valid, reported live by the admin page — and incapable of delivering anything. Compare it before
you call `register()` and say both names; the failure is otherwise indistinguishable from a broken
Firebase. **Treat an absent or empty `packageName` as unknown, not as a mismatch**: every server
older than this field publishes four values and nothing else.

For (1) this repository can supply the push service too, so a self-hoster does not have to find one:

```bash
docker compose --profile push up -d ntfy
```

That is the whole setup. It is off by default, adds no plMail code, and needs no configuration of
its own: the endpoint URL is derived from the `SERVER_NAME` set at first boot, because the host
phones already reach is the only thing it has to be. Override `NTFY_BASE_URL` if push should live
somewhere else.

The derived URL is `http://$SERVER_NAME:8090`. Two consequences worth knowing. It cannot be folded
behind the app's own Caddy at a path the way the Mercure hub is at `/.well-known/mercure` — ntfy
refuses a `base-url` with a path at startup — so it takes a port of its own. And the endpoint URL is
itself the secret, so facing the open internet you want TLS in front of it and `NTFY_BASE_URL` set to
the https address; over a LAN or Tailscale the default is fine as it stands.

It is baked into every endpoint issued, so changing it later forces every device to re-register.

On a LAN or Tailscale address the server also has to be told the endpoint is meant: push endpoints
on a private address are refused unless their host is in `PUSH_ALLOWED_HOSTS`, because the server
POSTs to them on every change. Set it to the same host as `SERVER_NAME`.

Payloads are encrypted to the device's own key before they reach it, so the push service cannot read
mail whichever one you use. It does learn *when* mail arrives, which is the argument for running
your own rather than a public one.

### The API endpoint

```http
POST /jmap/api
Content-Type: application/json
Authorization: Bearer plmail_…
```

```json
{
  "using": ["urn:ietf:params:jmap:core", "urn:ietf:params:jmap:mail"],
  "methodCalls": [
    ["Email/query", { "accountId": "7", "filter": { "inMailbox": "42" }, "sort": [{ "property": "receivedAt", "isAscending": false }], "limit": 50 }, "q0"],
    ["Email/get",   { "accountId": "7", "#ids": { "resultOf": "q0", "name": "Email/query", "path": "/ids" }, "properties": ["id","threadId","subject","from","receivedAt","preview","keywords","hasAttachment","mailboxIds"] }, "g0"]
  ]
}
```

Back-references (`#ids`) are supported and are the intended way to pair query with get in one round
trip — important over a slow home uplink.

Two argument details that cost more to debug than to read:

- **`accountId` must be a JSON string.** An integer is rejected with `invalidArguments`, not coerced.
- **`Email/get` returns `list` in repository order, not the order you asked for**, and computes
  `notFound` by difference. If you paired it with `Email/query` you must re-order the result against
  the query's `ids` yourself, or your list arrives sorted by database id.

Request-level errors come back as `application/problem+json` with status 400 and a `type` of
`urn:ietf:params:jmap:error:notJSON` / `notRequest` / `unknownCapability`.

### Implemented methods

Everything registered in [`src/Jmap/Method/`](../src/Jmap/Method/):

| Method | Notes |
|---|---|
| `Core/echo` | |
| `PushSubscription/get` / `PushSubscription/set` | No `accountId`; per-user. |
| `Mailbox/get` / `Mailbox/query` / `Mailbox/changes` / `Mailbox/set` | `Mailbox/set` takes `"plmail:renameScope": "account"` to rename for one account; see [List view](#list-view-urnplmailparamsjmaplistview). |
| `Email/get` / `Email/query` / `Email/changes` / `Email/set` | `/get` carries two plMail extensions, each only when asked for by name: `replyFrom` and `senderPicture`. |
| `Thread/get` / `Thread/changes` | `/get` carries four plMail extensions: `snoozedUntil`, `category`, `inboxTab`, `isNew`. |
| `Thread/set` | plMail extension. `snoozedUntil`, `isNew`, `inboxTab`, and the instruction `moveTo` — see [Moving](#moving-threadset-moveto) and §4. |
| `InboxTab/get` / `InboxTab/changes` / `InboxTab/set` | `urn:plmail:params:jmap:inboxtabs`. The user's tabs, the same on every account. See [Inbox tabs](#inbox-tabs-urnplmailparamsjmapinboxtabs). |
| `UnifiedInbox/get` / `UnifiedInbox/changes` / `UnifiedInbox/set` | `urn:plmail:params:jmap:unifiedinboxes`. The user's unified inboxes and their accounts, the same on every account. See [Unified inboxes](#unified-inboxes-urnplmailparamsjmapunifiedinboxes). |
| `LabelGroup/get` / `LabelGroup/changes` / `LabelGroup/set` / `LabelGroup/apply` | `urn:plmail:params:jmap:labelgroups`. The rows of the merged label list and the Mailboxes of each; the user's own colour and hiding; Label as and Move to a row. See [Label groups](#label-groups-urnplmailparamsjmaplabelgroups). |
| `SearchSnippet/get` | |
| `Calendar/get` / `Calendar/changes` | `urn:ietf:params:jmap:calendars`, in the draft's shape. Each calendar is in its owner's account: a mail account, a connection (`c<id>`) or `local`. |
| `CalendarEvent/get` / `CalendarEvent/query` / `CalendarEvent/set` / `CalendarEvent/changes` | An id is the series, not an occurrence; `/query` requires a date window, and `expandRecurrences: true` makes it answer per occurrence. |
| `TaskList/get` / `TaskList/changes` / `TaskList/set`, `Task/get` / `Task/changes` / `Task/set` / `Task/query` / `Task/queryChanges` | `urn:ietf:params:jmap:tasks`, draft-ietf-jmap-tasks-07, each list in its owner's account, as calendars are. A step is a Task with `plmail.org:parentId`; My Day is a view by dates. See [Tasks](internals/jmap.md#tasks). |
| `EmailSubmission/get` / `EmailSubmission/set` / `EmailSubmission/changes` | |
| `Identity/get` / `Identity/set` | `bcc` is the address's default Bcc from Settings, and writable; plMail adds `bccInherited`. See [Identities](#identities-bcc). `replyTo` is the address's default Reply-To, the same way, with `replyToInherited`. `/get` also carries `replyHtmlSignature` and `replyTextSignature`, read-only: what a reply from that identity signs with, which differs from `htmlSignature` when the account has a signature for replies. Sign replies with these, new mail with the RFC ones. |
| `Template/get` / `Template/set` / `Template/render` | `urn:plmail:params:jmap:templates`. No `accountId` argument on get and set; per-user. See [Templates](#templates). |
| `TemplateFolder/get` / `TemplateFolder/set` | Same capability. The folders a user made; the per-account folders of the web tree are not objects. |
| `Email/import` | RFC 8621 §4.8, plus the plMail argument `fingerprints` for an encrypted draft. See [End-to-end encryption](#end-to-end-encryption-urnplmailparamsjmapkeys). |
| `Keyring/get` / `ContactKey/get` / `ContactKey/lookup` / `ContactKey/smimeSigner` / `RecipientPolicy/set` / `DecryptedMail/pending` / `DecryptedMail/store` | `urn:plmail:params:jmap:keys`. See [End-to-end encryption](#end-to-end-encryption-urnplmailparamsjmapkeys). |
| `SharedMailbox/get` / `SharedMailbox/set` | `urn:plmail:params:jmap:shared-mailbox`. A member's own settings for each mailbox shared with them; no `accountId` argument. See [Shared mailboxes](#shared-mailboxes-urnplmailparamsjmapshared-mailbox). |
| `AiJob/get` / `AiJob/set` | `urn:plmail:params:jmap:ai`. Writing help, summaries and translations as jobs to poll. See [AI features](#ai-features-urnplmailparamsjmapai). |
| `AddressBook/get` / `AddressBook/changes`, `ContactCard/get` / `ContactCard/changes` / `ContactCard/query` / `ContactCard/set` | `urn:ietf:params:jmap:contacts`, RFC 9610, cards in JSContact (RFC 9553). Each address book is in its owner's account, as calendars are. The address book to build on. |
| `Contact/autocomplete` / `Contact/query` / `Contact/get` / `Contact/set` / `Contact/referenceEmails` / `Contact/duplicates` / `Contact/merge` / `Contact/mergeUndo` | `urn:plmail:params:jmap:contacts`, plMail's own. `autocomplete` ranks recipient suggestions from addresses seen in mail and from the address books (`inAddressBook: true`); `duplicates`, `merge` and `mergeUndo` find and join duplicate contacts. Its `get`, `query` and `set` overlap the IETF methods above and are there for the current apps; a new client uses `ContactCard/*`. |
| `Appearance/get` / `Appearance/set` | `urn:plmail:params:jmap:appearance`. No `accountId`; per-user. See [The two-axis appearance model](#the-two-axis-appearance-model). |
| `NotificationSettings/get` / `NotificationSettings/set` | `urn:plmail:params:jmap:notifications`. See [Notification settings](#notification-settings-urnplmailparamsjmapnotifications). |
| `TrustedImageSender/get` / `TrustedImageSender/set` | `urn:plmail:params:jmap:remoteimages`. See [Remote images](#remote-images-urnplmailparamsjmapremoteimages). |
| `Email/react` / `Email/unreact` | `urn:plmail:params:jmap:reactions`. See [Reactions](#reactions-urnplmailparamsjmapreactions). |
| `Email/purge` | `urn:plmail:params:jmap:disposal`. Deletes mail in Trash or Spam for good. See [Deleting for good](#deleting-for-good-urnplmailparamsjmapdisposal). |
| `AttachmentPreview/get` | `urn:plmail:params:jmap:attachmentpreview`. The web's document viewer for an app. See [Attachment previews](#attachment-previews-urnplmailparamsjmapattachmentpreview). |
| `Integration/get` / `Integration/upload` / `Integration/browse` / `Integration/fetch` | `urn:plmail:params:jmap:integrations`. See [Saving attachments to integrations](#saving-attachments-to-integrations-urnplmailparamsjmapintegrations). |
| `Blob/copy` | RFC 8620 §6.3 ([#940](https://github.com/karatektus/pl_mail/issues/940)): copies uploads, attachments (`p-`) and messages (`m-`) between two of the user's accounts, each copy an upload of the target account, as `POST /jmap/upload` would make it. Use it when a draft's From moves to another account, so its attachments go along without passing through the client. A blob that is not the source account's is `blobNotFound`. |

**Not implemented today.** None of these is a deliberate exclusion — they haven't been needed yet. If
your client wants one, **ask for it rather than engineering around it** (see [§0](#0-read-this-first-the-server-is-under-active-development)):

- **`Email/queryChanges` and `Mailbox/queryChanges` do not exist.** `Email/query` returns
  `canCalculateChanges: false`. To refresh a list you re-run the query. Use `Email/changes` for the
  object-level delta and re-query for ordering.
- **Anchor-based paging is not supported.** `anchor` raises `unsupportedFilter`; use `position` +
  `limit`. Negative positions (anchoring from the end) are rejected **by `Email/query`**;
  `Mailbox/query` does accept them and anchors from the end.
- **`Email/query` returns `total` unless you send `calculateTotal: false`; `Mailbox/query` only with
  `calculateTotal: true`.** Counting is a second query, so a pager that does not show a count
  should send `false`.
- **`VacationResponse/*`** is absent. `SearchSnippet/get` is not — it was listed here as missing
  while `SearchSnippetGetMethod` was in the tree.
- **`Calendar/set` does not exist.** Calendars are made, renamed and removed in the web app or on
  their CalDAV server; their events are written with `CalendarEvent/set`.

### Object mapping — the four things that surprise people

**1. A JMAP `Mailbox` is a plMail *label binding*, not an IMAP folder.**

Labels are user-scoped and span accounts; a `LabelBinding` is the per-account instance of a label,
and *that* is what has a stable identity inside one JMAP account. So:

- `Mailbox.id` = binding id.
- `Mailbox.labelId` = the **user-scoped label id** this binding materialises. A plMail extension,
  not RFC 8621. Binding ids are per-account by necessity, so one label reachable from three accounts
  is three Mailboxes with three unrelated ids and nothing tying them together. This is what lets a
  client collapse them into a single sidebar row — matching on `name` instead breaks the moment the
  label is renamed in one account. It is **not** an id you can pass to `inMailbox` or `Email/set`;
  those take binding ids, always.
- `Mailbox.name` = the **leaf** name (JMAP models hierarchy via `parentId`, so `"Invoices"`, not
  `"Work/Invoices"`).
- `Mailbox.parentId` = the parent's *binding* id, or `null` if the parent has no binding in this
  account (so a child never points at an unresolvable id).
- Roles map from plMail's `LabelRole`: `inbox`, `sent`, `drafts`, `trash`, `junk` (plMail's `Spam`),
  `archive`, plus `flagged`, `important` and `all`. An unmapped role degrades to `null` — the
  mailbox still appears.
- `myRights`: system labels (`role !== null`) are not renamable or deletable; custom labels are fully
  mutable. Everything else is permitted.
- `isSubscribed` mirrors the label's visibility toggle. Note **Archive is created hidden by default**
  and only appears once the user switches it visible.

Sidebar order for system labels is fixed: Inbox 0, Sent 10, Drafts 20, Spam 30, Trash 40, Archive 50.
Custom labels sort after, alphabetically.

**2. `Email.mailboxIds` comes from the per-message label join, translated into the binding id space.**

Not from the thread-level union — reading that would report a mailbox for every message in the
thread. Standard JMAP map shape (`{"42": true}`), and `{}` when empty (never `[]`).

The join stores user-scoped **label** ids, but the ids published here are **binding** ids, so they
match `Mailbox.id` and can be passed straight back to `inMailbox` and `Email/set`. **One id space
throughout — there is no case where you need to translate.** A label the account has no binding for
is omitted rather than published as an id you could not resolve.

> Until mid-2026 this property emitted untranslated label ids. Because both are autoincrement ints
> from different tables, the wrong ids usually *looked* valid and named some unrelated mailbox, so
> the symptom was a plausible wrong answer rather than an error — and it was invisible on a
> single-account install, where the two sequences tend to line up. If you are reading this against
> an older server, that is what you are seeing.

**3. Bodies are synthetic parts.**

plMail stores a *flattened* body (`bodyText` / `bodyHtmlSafe`), not a MIME tree. So every Email
publishes at most two body parts with the fixed `partId`s **`"text"`** and **`"html"`**. They are
stable per message, which is all `fetchTextBodyValues` / `fetchHTMLBodyValues` need. Treat `partId`
as opaque anyway, as the spec requires.

**Note the capitalisation: `fetchHTMLBodyValues`, not `fetchHtmlBodyValues`.** That is the RFC 8621
spelling and what the server reads. An unrecognised argument is simply absent, so getting it wrong
returns empty `bodyValues` with no error at all.

**The HTML published is always the sanitised version**, never the raw column — this body is handed
straight to third-party clients that render it.

`preview` is the plain-text body, whitespace-collapsed, capped at 256 characters.

**4. Keywords are partly columns, partly flags.**

| Keyword | Backed by |
|---|---|
| `$seen` | `seen_at` timestamp column |
| `$flagged` | `starred_at` timestamp column |
| `$draft` | the IMAP `flags` JSON array |
| `$answered` | the IMAP `flags` JSON array |

Any **other keyword is rejected** with `unsupportedFilter` when filtered on. Do not invent custom
keywords for your own state; they will not round-trip.

Address shape is translated at the boundary: plMail stores `{name, address}`, JMAP emits
`{name, email}`. `messageId` / `inReplyTo` / `references` are emitted as bare ids with angle brackets
stripped.

### The New marker: `Thread.isNew`

plMail marks a conversation **new** until its row has actually been put in front of the user, and
then for no longer than 24 hours whatever happens. That is what the web's "New" badges, its category
tabs and its sidebar dots are drawn from, and it is deliberately **not** the same axis as unread:

> new = never displayed to this user **AND** arrived inside `MessageThread::NEW_WINDOW` (`PT24H`)

A conversation you read on your laptop is still new to a client that has never drawn its row, and
retiring the marker does not mark anything read. The two are allowed to disagree — that is the
feature, not a bug in it. See [`MessageThread::isNewAt()`](../src/Entity/Mail/MessageThread.php).

**Reading it.** `Thread/get` returns `isNew` (boolean) on every thread, always present. The window
is applied server-side against one clock reading per response, so two threads in one answer cannot
straddle the boundary. Do not re-implement the 24 hours client-side: it would be a second copy of
`NEW_WINDOW` that drifts the day somebody changes it.

**Retiring it.** `Thread/set` accepts `isNew: false`, and nothing else — `true` is refused with
`invalidProperties`. Send it for the rows you have actually shown the user, after you have shown
them. It is idempotent: a repeat does not move the recorded timestamp, so the record keeps saying
when the row was *first* displayed, and you may safely send it for every row on every draw.

**Why this matters more than it looks.** Before this existed, a mailbox triaged entirely on a phone
opened in the browser with every conversation from the last day still badged and every category tab
still dotted, because only the web could retire a marker. If your client draws mail lists, report
the displays — otherwise you are leaving the user's other clients wrong.

Retirement is deliberately **not** reported as a `Thread` state change. A client drawing a page of
mail would otherwise push dozens of state changes to every other device the user owns, for a column
none of them needs told about urgently; the next ordinary `Thread/get` carries the new value.

### Email/query filters

Compiled by [`EmailFilterCompiler`](../src/Jmap/Query/EmailFilterCompiler.php). **Anything not
understood raises `unsupportedFilter` rather than being silently ignored** — a quietly-dropped filter
returns too many emails and the client cannot tell.

| Condition | Behaviour |
|---|---|
| `inMailbox` | Mailbox (binding) id. |
| `inMailboxOtherThan` | Non-empty array of binding ids. |
| `before` / `after` | UTCDate against `received_at` (`<` and `>=`). |
| `minSize` / `maxSize` | `>=` / `<` on byte size. |
| `hasKeyword` / `notKeyword` | Only the four keywords above. |
| `hasAttachment` | Boolean. |
| `text` | **Real full-text search** — Postgres `tsvector` + `websearch_to_tsquery('english')`. Stemmed, ranked, not a substring scan. |
| `body` / `subject` / `from` | `ILIKE` substring. `from` covers both address and display name. |
| `fromAddress` | **plMail extension.** The sender's whole address, case-insensitive. Not a substring, and not the display name. |
| `fromDomain` | **plMail extension.** The part of the sender's address after the `@`, whole and case-insensitive; given without the `@`. A subdomain does not match. |
| `fromAddressPattern` | **plMail extension.** The sender's whole address against a pattern, `*` standing for any run of characters, none included; case-insensitive. Nothing else is special. |
| `fromDomainPattern` | **plMail extension.** The sender's domain (after the last `@`) against a pattern: `*.example.com` is every subdomain, not `example.com` itself. |
| `subjectPattern` | **plMail extension.** The whole subject against a pattern. |
| `to` / `cc` / `bcc` | Substring over the serialised JSON address array (matches name or address). |
| `filename` | Substring over attachment filenames. Inline parts have null filenames and never match. |
| `listId` | Substring over the canonicalised `list-id` header. |
| `header` | RFC 8621: `[name]` is true when the message has that header, `[name, text]` when one of its values contains the text (case-insensitive). The name is given without the colon. A header that appears several times matches on any of its values. |
| `headerPattern` | **plMail extension.** `[name, pattern]`: one of the header's values, whole, against a pattern. |

`AND` / `OR` / `NOT` FilterOperators nest freely. Note `NOT` is implemented as `NOT (a OR b …)`.

`EmailFilterCompiler` also understands `hasLabel` / `notLabel`, which take **user-scoped Label ids**
rather than Mailbox (binding) ids. These exist for mail rules, which have no reason to know about
the JMAP id space. They are not part of the client-facing filter vocabulary — use `inMailbox`.

**Sort:** `receivedAt`, `sentAt`, `from`, `to`, `subject`, `size`, `pinned`, and the plMail
extension `relevance` ([#1402](https://github.com/karatektus/pl_mail/issues/1402)): how well the
mail matches the `text` conditions of the filter, a match in the subject counting more than one in
the sender and that more than one in the body. Mail that matches equally well comes newest first.
Without a `text` condition every message ranks the same, so `relevance` is then the date order;
a `text` inside `NOT` does not rank. Use it for the search order the web calls Most relevant
(`searchSort: "relevance"` in Preferences), descending. **Limit:** capped at 500 (`null` or larger
becomes 500). `collapseThreads` is supported.

The full-text config string (`'english'`) must match how the column was generated — a mismatch
silently returns nothing, because the stemmed tokens never line up. Just don't try to route around it.

### The web UI's search syntax

Your search box should accept the same Gmail-style operators the web UI does, and translate them into
JMAP filter conditions. From [`SearchQueryParser`](../src/Service/Search/SearchQueryParser.php):

| Typed | Means |
|---|---|
| `from:alice` | `from` |
| `to:bob` | `to` |
| `subject:invoice` | `subject` |
| `has:attachment` | `hasAttachment: true` |
| `is:unread` / `is:read` | `notKeyword: "$seen"` / `hasKeyword: "$seen"` |
| `is:starred` | `hasKeyword: "$flagged"` |
| `in:inbox\|sent\|drafts\|trash\|archive\|junk` | `inMailbox` of the role's mailbox |
| `after:2024-01-01` / `before:2024-12-31` | `after` / `before` |
| anything else | free text → `text` |

Quoted strings are kept together. Unknown operators fall through to free text rather than erroring —
match that leniency.

### Writing: Email/set

Creates drafts, updates keywords and `mailboxIds`, and "destroys".

- **`destroy` is a move to Trash**, not a row delete. There is no hard-delete path anywhere in the
  product. Present it as Trash in your UI.
- Every mailbox/keyword change goes through the same propagator the web UI uses, so a change made by
  your client reaches Gmail / IMAP / Graph exactly as one made in the browser. Archiving from your
  app archives in Gmail.
- `ifInState` is honoured — use it for conflict detection on batch mutations.
- Draft creation writes through the same draft writer the composer uses.
- **`attachments` works on `update` as well as `create`, and is a whole value.**
  Attach a file to a draft that already exists by sending the complete list you want it to end
  up with — the `p-` blobIds `Email/get` gave you for the parts you are keeping, plus the `u-`
  blobId of whatever you just uploaded. Parts you leave out are removed, and their bytes are
  deleted. A part re-listed by its `p-` blobId keeps its id and is not re-uploaded; supply a
  different `name` on it and the file is renamed. There is no need to recreate the draft.
- **A blobId that will not resolve fails the whole update.** You get
  `notUpdated[id].type = "invalidProperties"` and *nothing* in that patch is applied — not the
  attachments, not the subject beside them. Retry the whole patch after re-uploading.

**Semantic reminder:** "archived" in plMail's domain model means *carries no Inbox label*. To archive,
remove the Inbox mailbox id. The Archive label itself is IMAP location bookkeeping for plain-IMAP
accounts, and is hidden by default.

### Deleting for good: `urn:plmail:params:jmap:disposal`

`Email/set` `destroy` moves mail to Trash, because a client that knows only RFC 8621 is right to
expect a destroy it can still undo. Deleting for good, here and at the mail provider, has a method
of its own, which a client has to ask for on purpose
([#1401](https://github.com/karatektus/pl_mail/issues/1401)):

```json
["Email/purge", { "accountId": "7", "ids": ["456", "457"] }, "p"]
→ { "accountId": "7", "purged": ["456"],
    "notPurged": { "457": { "type": "notDiscarded", "description": "…" } }, "newState": "…" }
```

- **Only with the person's switch on.** The capability's top-level value is
  `{ "deleteNow": true|false }`, the web's Settings → Inbox → Disposal (`deleteNowButtons` in
  Preferences). With it off, draw no Delete forever button; the call is refused with `forbidden`.
- **Only mail already thrown away.** An Email that is not in Trash or Spam is `notDiscarded` and
  stays where it is; an unknown id is `notFound`. Emptying the bin is `Email/query` on Trash, then
  this, up to 500 ids a call (`requestTooLarge` above that).
- It cannot be undone, so ask first, as the web does. The purged Emails, and any Thread left empty,
  come back through `Email/changes` and `Thread/changes` as destroyed.

### Moving: Thread/set `moveTo`

"Move to" — file a conversation under a label and take it out of the list the user was looking at —
is one instruction on `Thread/set`, not a `mailboxIds` patch you compose yourself:

```json
["Thread/set", {
  "accountId": "7",
  "update": { "812": { "moveTo": { "mailboxId": "17", "fromMailboxId": "42" } } }
}, "m0"]
```

- **`mailboxId`** is where the conversation goes: one of the user's own labels, or the Inbox, Spam
  or Trash mailbox. Anything else — Sent, Drafts, Archive — is refused with `invalidProperties`.
- **`fromMailboxId`** is the list the user was in. Send the mailbox the list is showing; send `null`
  or leave it out for a list with no mailbox of its own (a search, Starred, a category tab).
  **You name the view; the server decides what that takes off.** From the Inbox that is "label and
  archive", from a label it swaps that label for the target, from Trash or Spam it takes the mail
  out of the bin without putting it back in the Inbox, and from anywhere else the only thing that
  comes off is the Inbox. See [Mail → Move to](features/mail.md#move-to) for the whole table.
- A `fromMailboxId` that does not resolve is refused, not read as "no view" — the two differ in
  whether the Inbox comes off.
- It is not a property: nothing reads it back. The result is the changed `mailboxIds`, reported
  through `Email` and `Thread` state like any other label change.
- **Undo is a move the other way round**: target and view swapped. That is exact for a single
  conversation moved between two places; it does not restore labels the way the web's Undo does.

**Do not rebuild this from `Email/set`.** Attaching the target and detaching the view looks
equivalent and is not: leaving the Inbox for a tag is an *archive* on a plain IMAP account, leaving
the bin is a provider *restore*, and only the messages that carried the view's label lose it. The
Android app did it that way for one release and filed mail in two places on plain IMAP.

A server older than this answers `notUpdated[id].type = "invalidProperties"` naming `moveTo` as
not settable. That is the one case where falling back to an `Email/set` patch is right.

### Sending: EmailSubmission/set

Sending is queued on the same message bus the web composer uses. That pipeline performs the whole
draft→sent transition itself (adds Sent, removes Drafts, clears `\Draft`, sets `sentAt`, re-points the
mailbox), so a client that omits `onSuccessUpdateEmail` still ends up correct.

```json
["EmailSubmission/set", {
  "accountId": "7",
  "create": { "s1": { "emailId": "#draft1", "identityId": "3" } },
  "onSuccessUpdateEmail": { "#s1": { "mailboxIds/42": null, "mailboxIds/17": true } }
}, "c0"]
```

Things to know:

- **A submission has no table of its own — its id *is* the Email id.** plMail sends each draft at most
  once, so the mapping stays one-to-one. It is still fully gettable: see
  [what a submission looks like afterwards](#reading-a-submission-back) below.
- `undoStatus` is reported as **`"pending"`**: the send is genuinely queued and has not happened yet
  when the call returns.
- **The web UI's undo-send grace period is deliberately NOT applied to JMAP submissions.** A JMAP
  client asked to send *now*. If you want an undo window in your app, implement it client-side by
  delaying the submission call.
- **Scheduled send** is supported, in the spec's spelling: RFC 8621 §7 carries the SMTP
  FUTURERELEASE extension (RFC 4865) as envelope parameters rather than defining a property.
  Put `HOLDFOR` (seconds) *or* `HOLDUNTIL` (a date-time) — not both — in
  `envelope.mailFrom.parameters`, and read the real release time back off `sendAt`:

  ```json
  ["EmailSubmission/set", {
    "accountId": "7",
    "create": { "s1": {
      "emailId": "#draft1",
      "envelope": { "mailFrom": { "parameters": { "HOLDFOR": "3600" } } }
    } }
  }, "c0"]
  ```

  `maxDelayedSend` in the account's submission capabilities is the ceiling — 30 days — and it is
  enforced, not clamped: a longer hold is refused rather than shortened. A hold that has already
  elapsed sends immediately. The rest of the envelope is checked rather than applied: plMail sends
  the From and the recipients stored on the Email, so a `mailFrom.email` or `rcptTo` naming anything
  else is refused instead of silently ignored.
- **Cancelling before release**: update the submission's `undoStatus` to `"canceled"`. That is
  reliable while the mail is held, a race once it has been dispatched with no hold, and refused with
  `cannotUnsend` once it has been sent. A cancel on an Email you never submitted is refused with
  `notFound` — there is no submission to call off, and accepting it used to leave a flag behind that
  swallowed the user's next send.
- Errors: `invalidProperties` (missing/unknown `emailId`, malformed envelope, hold too long),
  `forbiddenFrom` (an `identityId` this account may not send as), `invalidRecipients`,
  `alreadyExists` (already sent), `noRecipients`, `cannotUnsend`, `notFound` (nothing to cancel).

### Reading a submission back

`EmailSubmission/get` answers for a submission from the moment it is accepted, in all three of the
spec's states:

| State | `undoStatus` | `sendAt` |
|---|---|---|
| Queued or held, not gone yet | `"pending"` | when it is due — the real release time |
| Cancelled before it left | `"canceled"` | when it *would* have left |
| Sent | `"final"` | when it actually left |

An Email that was never submitted is `notFound`. That is the only `notFound` case: it is the absence
of a submission rather than a state of one.

**This changed, and if you wrote against the old behaviour you can now delete code.** A held
submission used to answer `notFound` for the entire hold and then appear as `"final"`, which meant
the release time you were told in the create response was the only copy in existence — lose the
response, and the schedule was unknowable. Clients had to keep their own device-local list of
scheduled sends, and a phone and a laptop signed into the same account could not agree about when a
mail was going out. Don't do that any more: `sendAt` off `EmailSubmission/get` is authoritative and
shared by every device.

Practically:

- **Poll the submission, not the Email**, for anything about sending. `EmailSubmission/changes`
  reports all three transitions — the submit as `created`, an accepted cancel as `updated`, and the
  mail actually leaving as `updated` — so a scheduled-send list can be kept current from the change
  log alone.
- **`sendAt` on a `"pending"` submission is a promise about the queue, not a guarantee to the
  second.** It is when the worker is allowed to start, and a busy install starts late. Show it as a
  time, not as a countdown to zero.
- A submission that was held when this feature was deployed keeps its old behaviour — `notFound`
  until it sends — because its release time only ever existed in a queue entry. There is at most one
  hold's worth of those.

**Identities** come from the same list the web composer's From dropdown shows — the account's
sendable aliases, primary first. An account with no alias rows yet yields one synthetic identity for
the account address itself. Always let the user pick, and default to the primary: the `identityId`
on a submission decides the From address the mail really goes out with, and one that is not an
identity of that account is refused with `forbiddenFrom` rather than falling back to the account
address.

<a id="identities-bcc"></a>**An identity's `bcc`** is the default Bcc the web composer adds for that
address (its "Always Bcc" setting). Put it in Bcc when the identity is chosen, and swap it when
the user changes From, as the web does: take out only the old identity's addresses, keep what the
user typed, and add nobody the mail already goes to. The setting has three states — the account's
list, a list of the address's own, deliberately none — and `bcc` alone cannot tell the first from
the last, so plMail adds a boolean, `bccInherited`, to every identity:

```json
["Identity/set", {"accountId": "1", "update": {
  "3": {"bcc": [{"email": "archive@example.org"}]},
  "4": {"bcc": null},
  "5": {"bccInherited": true}
}}, "s"]
```

Identity 3 now has its own list, 4 Bccs nobody (`[]` says the same), and 5 goes back to the
account's list. `bccInherited: false` on its own starts an own list from the one in force. The
limits are the Settings page's: valid addresses, at most 10. Only an alias's own Bcc can be written;
the account's list itself is set in Settings.

<a id="identities-reply-to"></a>**An identity's `replyTo`** is the default Reply-To the web composer
fills in for that address. Put it on the draft's `replyTo` when the identity is chosen, and swap it
when the user changes From; `Email/set` keeps a draft's `replyTo` like its `bcc`. Writing it works
as for `bcc`, with `replyToInherited`: `null` or `[]` means replies go to the identity's own address.

**Which identity answers a mail** is the server's to say, and it says it in `replyFrom` — a plMail
property of `Email/get`. Ask for it by name when you fetch the message a reply or a forward is built
from; it is left out of a get with no `properties`, because it carries a signature:

```json
["Email/get", {"accountId": "1", "ids": ["42"], "properties": ["subject", "from", "to", "replyFrom"]}, "g"]
```

```json
"replyFrom": {
  "id": "addr-eW9Ac2hvcC5leGFtcGxl", "name": "John Smith", "email": "yo@shop.example",
  "replyTo": null, "bcc": null, "textSignature": "", "htmlSignature": "", "mayDelete": false
}
```

It is a whole Identity, or `null`. Open the reply on it — sender, name and signature — and pass its
`id` as the submission's `identityId`; on `null`, or against a server that does not know the
property and leaves it out, stay on the primary identity. It is the address the mail was sent to:
the same answer the web composer opens a reply on, so do not work it out from To and Cc yourself.

- For mail that came in for an alias it is that alias's identity, with the `id` it has in
  `Identity/get`.
- For mail that came in for an address at one of the account's **catch-all domains** it is an
  identity `Identity/get` does not list — there is one per address anybody ever writes to. Its `id`
  is good in `EmailSubmission/set` like any other, for as long as the account still has the domain;
  after that it is `forbiddenFrom`. Show it in your From picker beside the listed ones for this one
  message, and do not store it as something to offer on the next.
- On a draft it is the address the draft is already written from, which is what to reopen it on.
- When the account is set to reply from its default address (Settings → Aliases, **Reply from**),
  it is `null` for mail that came in for an alias, and the reply stays on the primary identity.

**A typed address at a catch-all domain.** The account's `urn:ietf:params:jmap:mail` capability
lists its `catchAllDomains` ([#1173](https://github.com/karatektus/pl_mail/issues/1173)); an empty
or missing list means none. For a new message, your From picker may offer any address at one of
them: its identity id is `addr-` followed by the unpadded base64url of the lowercased address, and
`EmailSubmission/set` and `Email/set` take it like any other.

**Whom Reply all copies in** is the server's to say too: `replyAllCc`, a list of EmailAddress
objects ([#1251](https://github.com/karatektus/pl_mail/issues/1251)), asked for by name like
`replyFrom`. It leaves out the account's own addresses and whoever the reply already goes to. Offer
Reply all only when it is not empty, and open the reply with it as the Cc. An older server leaves
the property out.

**An address can have several identities, one per name.** An alias with other names in Settings →
Aliases is listed in `Identity/get` once under its own name, with the alias id, and once per other
name, with an id of the form `41-n` followed by the base64url of the name. They share `email`,
signature and `bcc`; only `name` differs, and the mail goes out under the `name` of the identity it
is submitted with. `Identity/set` with a `create` naming an address the account already has and a
`name` it does not send under yet adds that name, and answers with the new id; an update of `name`
on such an identity renames it and answers with its new `id`, since the old one now names nothing;
`destroy` takes the name off. Changing the signature or `bcc` on any of them changes them for the
address, and so for all of its names.

**Say which identity a draft is written from when you save it.** RFC 8621 names the identity on the
submission only, so a draft would otherwise have no sender until it is sent, and one written from an
alias would come back from Drafts on the primary address. plMail takes `identityId` on `Email/set`
too, on a create and in an update patch:

```json
["Email/set", {"accountId": "1", "update": {"87": {"identityId": "addr-eW9Ac2hvcC5leGFtcGxl", "subject": "Re: Order"}}}, "s"]
```

The draft is then stored from that address, `from` and `replyFrom` report it, and it is what the
draft reopens on, on any device. Send the id with every save, and include it in whatever decides
that a draft has unsaved changes — a From menu that changes nothing else must still save.

- The ids are the ones `EmailSubmission/set` takes, an address identity included.
- An id the account may not send as is **ignored**, and the rest of the save goes through: this is
  an autosave, and losing the text over the sender would be the worse failure. The submission still
  names its identity and is where `forbiddenFrom` is answered.
- **Check the session first.** A server that knows the property says so with `"draftIdentity": true`
  in the account's `urn:ietf:params:jmap:mail` capability. One that does not refuses the whole
  update patch as `invalidPatch` for naming a property it cannot change, so leave the key out there.

### Shared mailboxes: `urn:plmail:params:jmap:shared-mailbox`

With **Team features** on, a mailbox somebody shared with the user is a JMAP account of its own in
the session, after the user's own accounts. It has `"isPersonal": false`, and `"isReadOnly": true`
when the user may only read it. Its `accountCapabilities` carry `urn:plmail:params:jmap:shared-mailbox`
with what the user may do there. These are the same rights the web checks:

```json
"urn:plmail:params:jmap:shared-mailbox": {
  "owner": {"name": "Sam Owner", "email": "sam@example.com"},
  "mail": "organize",
  "send": "on_behalf",
  "manage": false,
  "mayFlag": true,
  "mayDraft": true,
  "maySend": true,
  "addresses": ["support@example.com"],
  "senderName": "Chris from Support"
}
```

- `mail` is `read` or `organize`. `send` is `none`, `draft` (drafts only), `on_behalf` or `as`.
  `manage` includes everything.
- `addresses` are the mailbox's addresses the user may write from. `Identity/get` on the account
  lists the same ones.
- `urn:ietf:params:jmap:submission` is listed only when the user may send.
  `mayCreateTopLevelMailbox` is false without `organize`.
- `urn:plmail:params:jmap:account` gives the colour, `managed: true`, and `hidden` when the user put
  the mailbox away. Leave a hidden mailbox out of what you show, as the web does.

Every method on the account checks the right it needs:

| Needs | Methods |
|---|---|
| read | every `/get`, `/query` and `/changes`, `SearchSnippet/get`, downloads, `Identity/get` |
| a send right or organize | `Email/set` updates that change only `keywords` (read, flagged, answered) |
| a draft right | `Email/set` create, and updates to anything but `keywords` and `mailboxIds` |
| organize | `Email/set` `mailboxIds`, destroying a non-draft, `Mailbox/set`, `Thread/set`, `Email/import` |
| send | `EmailSubmission/set` |
| manage | `Identity/set` |

A call without the right is answered `forbidden`: for `Email/set`, per item in `notCreated`,
`notUpdated` or `notDestroyed`; for the others, as a method error. When the share is taken away,
or team features are switched off, the account is gone. A call naming it gets `accountNotFound`,
and the session state changes, so read the session again. The session state also changes when
the user's rights change.

A submission from a shared mailbox is held to the user's `addresses`; any other From is
`forbiddenFrom`. The user is recorded as the writer. With `on_behalf` the mail goes out with the
mailbox in `From:` and the user in `Sender:`. A held or scheduled send checks the right again
when it is due, and is refused if the right has gone by then.

Push sends a shared mailbox's state changes to every member, except members who hid it.

**The member's own settings.** `SharedMailbox/get` and `SharedMailbox/set` (no `accountId`
argument, one object per mailbox shared with the user, `id` = its account id) hold what the user set
for each mailbox. Nothing here changes the mailbox for anyone else:

| Property | |
|---|---|
| `name` | The owner's name for it. Server-set. |
| `nickname` | What the user calls it (at most 40 characters), or `null`. |
| `colorIndex` / `customColor` | A palette entry (0–7) or `#rrggbb`, or both `null` for the owner's colour. Setting one clears the other. |
| `hidden` | Put away: out of the list, counts, search and the unified inboxes, and push leaves it out. Refused while `alwaysVisible` (an administrator's choice, server-set). |
| `sortOrder` | Its position among the shared mailboxes, from 0. Setting it moves the mailbox there. |
| `unifiedInboxId` | The user's unified inbox that also lists its mail, or `null`. Not allowed while hidden. |
| `showLabels` | Whether its labels join the user's label groups while it is in an inbox (#1347). `true` by default. |
| `sendMode` | `none`, `draft`, `on_behalf` or `as`. Server-set. |
| `senderName` | The name the user sends under from it (members who may send), or `null` for the mailbox's. |
| `signature` | Their signature for it as HTML (members who may write), or `null` for the mailbox's. Sanitised. |

`SharedMailbox/set` takes updates only, because an administrator gives and takes shares. A refused
change comes back in `notUpdated`: `invalidProperties` for a bad value, `forbidden` for a sender
name or signature the user has no right to, and `notFound` for a mailbox not shared with them.
`state` is a hash of the list, as with templates. The session's `nickname`, colour and `hidden` for
the account follow these settings.

**Working together.** The capability's `people` lists everyone on the mailbox: the owner first,
then the members, each with `id`, `name` and `mayBeAssigned`. Use it for the names in what
follows.

- **Assigning.** `Thread.assigneeId` is the user id the conversation was given to, or `null`.
  Anyone with a send right sets it with `Thread/set`, to someone whose `mayBeAssigned` is true or
  to `null`. Anyone else gets `invalidProperties`. The change is logged in the mailbox's activity,
  as on the web.
- **Who has it open.** While a conversation of a shared mailbox is open, send
  `Thread/set {"presence": "reading"}` every 10 seconds. Send `"replying"` while the user writes a
  reply, and `null` when they leave. `Thread.presence` lists the others on it now, as
  `[{"userId", "name", "state"}]`, never the user themselves. A beat holds for 25 seconds.
  Presence is not part of the Thread state, so read it again with `Thread/get` at the same beat.
  On a mailbox that is not shared, the beat is accepted and does nothing.
- **Who wrote it.** Ask `Email/get` for `writers` by name. It returns
  `{"startedBy", "sentBy", "onBehalf"}` for mail written in plMail: who started the draft, who
  saved or sent it last, and whether it went out on behalf. It is `null` for mail that came in.

On a shared mailbox, `Thread/set` needs read for `isNew` and `presence`, a send right for
`assigneeId`, and organize for `snoozedUntil`, `moveTo` and `inboxTab`.

**Calendars, task lists and address books.** A shared mailbox's calendars, task lists and address
books are on its account too. They carry the usual `urn:ietf:params:jmap:calendars`, `...:tasks`
and `...:contacts` capabilities, and the same methods work with that `accountId`.

- Every member reads them. Only members who may `organize` write events, tasks and cards.
  Otherwise `CalendarEvent/set`, `Task/set` and `ContactCard/set` answer `forbidden`, and a
  calendar's `myRights` allow reading only.
- Anything a member writes belongs to the mailbox's owner, as on the web.
- The lists themselves are the owner's to arrange: `TaskList/set` is `forbidden`.
- Contact photos are served from `/jmap/contacts/photo/{id}` to every member. Only members who may
  `organize` upload one with that account's `accountId`.
- `Contact/duplicates`, `Contact/merge`, `Contact/mergeUndo` and `Contact/referenceEmails` work on
  the user's own contacts only, as on the web. On a shared account they are `forbidden`.
- A calendar's `isVisible` is the member's own choice to show or hide it.
- The states are the owner's, so every member sees the same tokens. Push passes the owner's changes
  on to the members.

### Policies: `urn:plmail:params:jmap:policies`

What an administrator allows the user, after adding up the user's groups and their own settings.
It sits at the top level of the session, because it is per person:

```json
"urn:plmail:params:jmap:policies": {
  "isAdmin": false,
  "features": {"ai": true, "rules": true, "templates": false, "labels": true,
               "encryption": true, "integrations": true, "groupware": true, "signature": true},
  "mailboxes": {"add": "domains", "domains": ["example.com"], "max": 3,
                "oauth": true, "managedServerSettings": false, "shareOwn": true}
}
```

- Hide what is off. The server refuses the methods of a feature that is off with `forbidden`
  either way. For example, `Template/*` is refused with `templates` off, and creating a label is
  refused with `labels` off.
- `isAdmin` says whether the user is an administrator of this server, so an app can send them to
  `/admin?section=mailboxes` to fix an organisation mailbox. It is about the person, not a policy,
  and it is the same with team features off. A server that does not send it is older than v0.6.0:
  treat the user as not an administrator.
- `signature: false` means the user's signature comes from the organisation. `Identity/get` already
  returns that signature.
- `mailboxes.add` is `yes`, `domains` (only addresses at `domains`) or `no`. `max` is the most
  mailboxes the user may have, or `null` for no limit.
- `mailboxes.shareOwn` says whether the user may share their own mailboxes with other people on
  this server. It works with team features off too.
- With team features off, everything is allowed.

The values can change while the app is open. Read the session again when a method answers
`forbidden` for a feature you had shown.

#### Sharing the user's own mailbox

There is no JMAP method for sharing; it happens on the web. Link to
`/settings/accounts?share={accountId}`. That page opens the share editor for the mailbox. A server
older than v0.6.0 ignores `share` and shows the accounts list.

Offer the link on an account of the user's own (`isPersonal: true`, no
`urn:plmail:params:jmap:shared-mailbox`) whose `urn:plmail:params:jmap:account` entry has
`managed: false`, when either holds:

- `mailboxes.shareOwn` is true, or
- the same entry has `shared: true`. The mailbox already has shares, and the user can still take
  them away while the policy is off.

```json
"urn:plmail:params:jmap:account": {"color": "#1d4ed8", "darkColor": "#60a5fa",
                                   "managed": false, "hidden": false, "shared": true}
```

### Sender pictures

`senderPicture` is a second plMail property of `Email/get`: the picture the web shows beside the
message's sender, as a path on this server, or `null` for initials. It is the web's choice, made by
the same code: another user's profile picture, a photo on one of the user's contacts, then what the
server looked up and this user allows (a company's BIMI logo only on a message that passed the
sender check, Gravatar or Libravatar, a website icon). Ask for it by name; it is left out of a get
with no `properties`.

```json
["Email/get", {"accountId": "1", "ids": ["42"], "properties": ["from", "senderPicture"]}, "g"]
```

```json
"senderPicture": "/jmap/sender-picture/s678-3f2a9c01b7de"
```

Fetch it from the server's origin with the same `Authorization` header as every JMAP request. The
path changes whenever the picture does, so cache the bytes by path for as long as you like. The
answer is a PNG, a JPEG or WebP (a profile or contact picture), or an SVG (a BIMI logo). A path
that answers 404 has been replaced; ask `Email/get` again.

### Templates

Reusable messages: the user writes one in **Settings → Templates** (or in your app) and inserts it
while composing. The user-facing behaviour is in [Templates](features/templates.md); this is the
wire. Declare `urn:plmail:params:jmap:templates` in `using`.

**Two objects, both per user.** Neither method pair takes an `accountId` argument — send one and
you get `invalidArguments`, as with `Appearance/get`. `accountId` is instead a *property*: the mail
account an object is filed under, or `null` for the top level.

| `Template` | |
|---|---|
| `id` | |
| `name` | Required. Shown in lists, never sent. |
| `subject` | String or `null`. May contain variables. |
| `htmlBody` | Sanitised HTML with the variables in it as `{{tokens}}`. |
| `accountId` | A Session account id, or `null`. |
| `folderId` | A `TemplateFolder` id, or `null`. |
| `organisation` | `null` for the user's own. For a template the organisation wrote for them: `{"everyone": true, "group": null}` or `{"everyone": false, "group": "Support"}`. **Read-only**, and so is the whole template. |

**Organisation templates.** `Template/get` also lists the templates an administrator wrote for
everyone or for one of the user's groups (team features). Offer them for insertion and render
them with `Template/render` like the user's own. Don't offer to edit or delete them, since
`Template/set` changes only the user's own. When the Templates policy is off for the user, their
own templates are left out and `Template/set` is refused. Organisation templates are still listed
and rendered. `Template/get` is refused (`forbidden`) only when there are none.

| `TemplateFolder` | |
|---|---|
| `id` | |
| `name` | Required. |
| `accountId` | A Session account id, or `null`. **Create-only.** |
| `parentId` | Another folder's id, or `null`. **Create-only** — a folder cannot be moved. |

**Draw the tree yourself.** The web shows one folder per mail account at the top of the tree. Those
are not `TemplateFolder` objects and have no id: draw one node per account in the Session and put
into it every template and folder whose `accountId` is that account and whose `folderId` /
`parentId` is `null`. Objects with all of them `null` sit at the top level. Offer every template
whichever account the user is writing from, and list the current account's first — filing says
where a template is usually wanted, not where it is allowed.

**A folder decides its contents' account.** On a write you may send `folderId` (or `parentId`)
alone and the server fills in `accountId`, echoing it in `created` / `updated`. Sending both is
accepted when they agree and `invalidProperties` when they do not. Updating only a template's
`accountId` moves it to that account's top level and clears `folderId`.

**`/get` with `ids: null` returns everything; there is no `/query` and no `/changes`.** A user has
a few dozen of these. `state` is a hash of the list, not a counter: when it differs from the one
you hold, fetch the list again. Nothing is pushed for templates, so re-read when your picker opens.

**Bodies are sanitised on the way in**, with the same allow-list as inbound mail, because a
template written in your app is inserted into the web compose window too. When the stored
`htmlBody` differs from what you sent, the response carries the stored one.

**Destroying a folder destroys no template.** Folders inside it go with it; the templates in any of
them move up to where the folder was, and the `Template` state changes.

#### Variables

A variable is the text `{{name}}` or `{{name|key=value|key=value}}` inside `subject` or
`htmlBody`. The Session's capability object lists the vocabulary, so offer exactly these:

```json
"urn:plmail:params:jmap:templates": {
  "variables": [
    { "name": "recipient.first_name", "group": "recipient", "filledBy": "recipient" },
    { "name": "recipient.name",       "group": "recipient", "filledBy": "recipient" },
    { "name": "recipient.email",      "group": "recipient", "filledBy": "recipient" },
    { "name": "sender.name",          "group": "sender",    "filledBy": "server" },
    { "name": "sender.email",         "group": "sender",    "filledBy": "server" },
    { "name": "signature",            "group": "sender",    "filledBy": "server" },
    { "name": "date",                 "group": "date",      "filledBy": "server" }
  ],
  "dateFormats": ["short", "medium", "long", "full", "weekday", "iso"],
  "dateOffsetUnits": ["d", "w", "m"],
  "maxNameLength": 255
}
```

Two variables take arguments:

- `{{date|offset=+7d|format=long}}` — `offset` is a sign, a number and one of `dateOffsetUnits`;
  `format` is one of `dateFormats` or `pattern:` followed by an ICU pattern (`pattern:dd.MM.yyyy`).
  Both are optional; the default is today, `long`. No `{`, `}` or `|` inside an argument.
- `{{signature}}` follows the address in From. `{{signature|account=<accountId>}}` or
  `{{signature|alias=<identityId>}}` names one that is used whatever address is in From.

Braces around anything that is not one of the listed names are ordinary text and are left alone.
Show variables as chips in an editor if you can; store them as the tokens.

#### Inserting one: `Template/render`

**Never insert `htmlBody` from `Template/get`.** Ask the server to render it:

```json
["Template/render", {
  "id": "12",
  "accountId": "3",
  "identityId": "7",
  "recipient": { "name": "Dana Whitfield", "email": "dana@example.org" }
}, "r1"]
```

`accountId` is **required here** — it is the account the message is being written from.
`identityId` is the Identity in From when that is not the account's own address; it decides which
signature `{{signature}}` means. `recipient` is the first **To** address, and optional.

```json
["Template/render", {
  "accountId": "3",
  "id": "12",
  "subject": "Reminder: invoice from September 25, 2026",
  "htmlBody": "<p>Hi Dana,</p><p>…</p><div class=\"pl-signature\" data-pl-signature>…</div>",
  "textBody": "Hi Dana,\n…",
  "openVariables": []
}, "r1"]
```

What to do with the answer:

- **`subject` fills an empty subject line only.** Never overwrite one the user typed, or a reply's.
- **Insert `htmlBody` at the caret** (or `textBody` in a plain-text composer). From then on it is
  the user's text.
- **One signature.** If `htmlBody` contains a `data-pl-signature` block and the message already has
  one, replace the existing block instead of adding a second. A block that also carries
  `data-pl-signature-pinned` was named by the template: do not swap it when From changes.
- **`openVariables` is not empty when a recipient variable could not be answered** — no `recipient`
  was sent, or it has an address and no name. plMail does not guess a first name from an address.
  Those variables are still in the bodies: in `htmlBody` as
  `<span data-pl-var="recipient.first_name">First name</span>`, in `subject` and `textBody` as
  `{{recipient.first_name}}`. Either render again once the recipient is known (if the user has not
  edited the inserted text yet), or replace the markers yourself when To gains an address. **Ask
  before sending while any remain** — a message sent with one open reads "Hi First name,".

Dates are computed in the user's time zone and written in the language the user has set in
plMail, as are the labels inside open markers.

### End-to-end encryption: `urn:plmail:params:jmap:keys`

plMail encrypts with OpenPGP and S/MIME end to end. **The server never holds a readable key or the text of an
encrypted message**; your app does the cryptography, as the web app does in the browser (concept:
[issue #28](https://github.com/karatektus/pl_mail/issues/28), section 13). This capability gives
you what you need. The capability object carries the constants; `accountCapabilities` carries
`keepsDecryptedMail` per account.

**Every wrapping** is `v1.<iv>.<ciphertext>`, both base64 (standard alphabet), AES-256-GCM, with the
**purpose string as associated data**: `purposes.userKey` for a user key, `purposes.addressKeyToken`
for an address key's token, `purposes.smimeKey` for an S/MIME private key, `purposes.pairingTransfer`
for the pairing bundle.

**Getting the keys onto the device — pairing.** When the browser that shows the pairing QR code has
the keyring open, the URI carries the transfer key in its fragment:
`plmail://pair?host=…&code=…#k=<base64url, 32 bytes>`. The fragment never reaches the server. The
redeem answer (`POST /device/pair`) then has a `keys` field next to `secret` and `username`; open it
with the transfer key (`purposes.pairingTransfer`) to get JSON
`{"v": 1, "userKeys": [{"id": 3, "key": "<base64, 32 bytes>"}]}`. Store the user keys under a
Keystore key of your own. A QR code without `#k=` pairs without keys.

**Signing in through the browser (#950).** Instead of a QR code, an app can open
`/device/connect?name=<device>&challenge=<S256>` in a browser tab (a Custom Tab on Android). The
page is behind the web login, so password, two-factor and single sign-on all work there. Make the
challenge as OAuth's PKCE does: a random verifier (32 bytes, base64url), and
`challenge = base64url(SHA-256(verifier))` without padding, 43 characters; a page opened without one
refuses. Once the person confirms, the browser opens the same `plmail://pair?host=…&code=…` link a
QR code carries, with `#k=` when that browser had the keyring open. Redeem it with
`{"code": …, "deviceName": …, "verifier": …}`: a code from this page is refused without the matching
verifier, and spent by the attempt, so a code another app caught on its way is worth nothing.
Codes from a QR code have no challenge and ignore a verifier.

**Fallback — the keyring's secret, once.** `Keyring/get` (no `accountId`, one object with id
`singleton`) returns `root`, `rootKdf: {salt, iterations}` and `userKeys: [{id, wrapped, status}]`.
`root` says which secret the keyring hangs off, and so what to ask the person for:

- `password` — their plMail password. `rootKdf` is the same as `kdf`, the login's own parameters.
  It is null while the account's stored hash is still of the password itself; such an account has
  no keyring yet.
- `passphrase` — their **encryption passphrase**, on an account that signs in only through single
  sign-on and has no plMail password. Ask for the passphrase, never for a password, and say it is
  not the sign-in provider's password. A `rootKdf.salt` of null means encryption is not set up yet:
  there is nothing to open, and setting it up is done in the web app (Settings → Encryption), not
  through JMAP.

Either way, derive `masterKey = PBKDF2-SHA256(secret, rootKdf.salt, rootKdf.iterations, 32 bytes)`
(the secret NFC-normalised, UTF-8) and
`wrapKey = HKDF-SHA256(masterKey, salt = empty, info = kdf.wrapKeyInfo, 32 bytes)`, then open each
active `wrapped` with `purposes.userKey`. A secret that opens none is wrong — for a passphrase that is
the only check there is; the server holds nothing to compare it with. The passphrase can change in
the web app; when a cached `wrapKey` stops opening the user keys, ask again.

**Address keys.** `Keyring/get` also returns `addressKeys: [{id, userKeyId, fingerprint, publicKey,
privateKey, token, status, addresses: [{email, primary}]}]`. Open `token` with the user key
`userKeyId` (`purposes.addressKeyToken`); it is the passphrase of the armored `privateKey`. New
addresses, renewed keys and password changes in the web app need no new pairing: they hang off the
user key you already hold. Sign with the `active` key whose `addresses` has the From address
`primary`; decrypt with any of them.

Each address key also carries `publications: [{host, email, state, checkedAt}]` — where the person
published it on a key server and what the server last said (`unpublished`, `pending`, `published`,
`revoked`) — and the keyring `publishTo: [host]`, the servers they can publish to. Publishing itself
is done in the web app (Settings → Encryption); there is no JMAP method for it.

**Reading.** Email has five plMail properties: `cryptoType` (`pgp_encrypted`, `pgp_signed`,
`pgp_inline_encrypted`, `pgp_inline_signed`, `smime_encrypted`, `smime_signed` or null),
`encrypted`, `signatureState` (`valid`, `untrusted`, `invalid`, `unknown_key`, `key_changed` or
null — for signed mail, checked by the server), `signer`, and `decryptedOnServer`. For an encrypted
message `bodyValues` are empty unless `decryptedOnServer`; download its `blobId` (the ciphertext as
it arrived), decrypt, and parse the inner MIME message yourself. Check a signature inside the
encryption against `ContactKey/get`.

**Contacts' keys and composing.** `ContactKey/get` lists the keys plMail holds (`status: current`
is the one in use; `changed` waits to be accepted in the web app), with each recipient's `encrypt`,
`sign` and `scheme`, and where the key came from: `origin` (`wkd`, `keyserver`, `attached`,
`autocrypt`, `manual`) and `originHost`, the key server's host name for `keyserver` (null otherwise).
`ContactKey/lookup` with `{emails, lookup: true, accountId, from}` answers what the web composer is
told: each recipient's key — looked up through the server if plMail has none, on their domain's WKD
and then on the public key servers the installation and the person allow — and the sender's own
key. Each recipient's `key` carries `origin` and `originHost` too (both null for the person's own
key, which `own: true` already says); show where a key came from, as the web app does, since a key
from a key server only means somebody confirmed the address to that server. Encrypt when every
recipient has a key, as the web app does.

Each recipient also carries `encrypt` — `auto`, `always` or `never` — for the person's own addresses
too. With the message left on automatic, `never` on any recipient means it is not encrypted, and
`always` refuses to send it unencrypted because somebody else on it has no key. The web app sets it
from a panel the lock opens, with On / Off / Auto per recipient that has a key; do the same with
`RecipientPolicy/set` `{email, encrypt}`, which answers `{email, encrypt}` and is `notFound` for an
address plMail has no key for (mail to it is unencrypted whatever is set).

**Sending.** Build the MIME message yourself, encrypt it to every recipient **and the sender** (or
sign it), upload it, and `Email/import` it with `keywords: {"$draft": true}`. For an encrypted
message add `fingerprints` — the primary fingerprints of the recipients' keys (and your own) you
encrypted to — and `signer`; the import is refused with `forbidden` unless they are every
recipient's current key. Then `EmailSubmission/set` sends it: the server writes the outer headers
from the message and puts your Content-* headers and body on the wire **byte for byte**, so a
signature over them holds. The same check runs again when it leaves; change the recipients and it is
not sent. Undo and scheduled send work as for any submission.

**S/MIME.** `Keyring/get` also returns `smimeCertificates: [{id, userKeyId, fingerprint, certificate,
chain, privateKey, addresses, subject, issuer, notBefore, notAfter, status}]`: the person's own
certificates (PEM) with their PKCS#8 private keys, each wrapped directly under the user key
`userKeyId` with `purposes.smimeKey`. `status` is `active` or `retired` (replaced by a newer
certificate; decrypt with it, never sign or encrypt with it). `ContactKey/lookup` answers each
recipient with `smime: {fingerprint, certificate, verified, notAfter}` or null — the contact's
current, unexpired certificate, or the person's own for their own addresses — and the sender with
`smime`, the fingerprint of the certificate for the From address. The web app encrypts with
OpenPGP when every recipient has a `key`, otherwise with S/MIME when every recipient has `smime`,
the sender has one and there is no Bcc; do the same. An S/MIME `Email/import` is classified from
its Content-Type (`application/pkcs7-mime; smime-type=enveloped-data`, or `multipart/signed` with
`application/pkcs7-signature`): give the SHA-256 certificate fingerprints you encrypted to in
`fingerprints`, and the sender's certificate fingerprint in `signer` — a signed or encrypted
S/MIME import is refused with `forbidden` unless that is the person's active, unexpired certificate
for the From address. Encrypt with AES-256-CBC and RSA PKCS#1 v1.5 key transport, recipients
named by issuer and serial number, and sign with SHA-256 — what Outlook and Thunderbird read.

**Reading S/MIME-encrypted mail.** The server cannot see a signature inside an encrypted message,
so after you decrypt one and check its signature, ask the server what it means:
`ContactKey/smimeSigner {accountId, emailId, certificate, chain?}` with the signer's certificate and
the rest of the signature's chain (PEM). The answer is `{state, signer}`: `state` is `valid`
(vouched for by the trust store, or the person's own certificate), `untrusted` (intact, but nobody
vouches for it), `key_changed` (unvouched-for, and not the certificate on record for the sender) or
`invalid` (it does not name the sender, or cannot be read), and `signer` is its SHA-256
fingerprint. The sender is the message's own From, never yours to give. The server also keeps the
certificate for the sender, unless it is the person's own or `invalid`, so `ContactKey/lookup`
offers it and a reply can be encrypted. Show the state the way the web app does. Only an
`smime_encrypted` Email is accepted (`forbidden` otherwise); one that is not in the account is
`notFound`.

**Web Key Directory.** `Keyring/get` also returns `wkd: [{email, state, published, fingerprint,
urls: {advanced, direct}}]` — the person's addresses on the domains the installation publishes keys
for, and what its Web Key Directory does for each. `state` is `published`, `switched_off`, `no_key`
or `not_sign_in_address` (only the sign-in address is ever published); `fingerprint` is the key
that is or would be served. Empty when the installation publishes no keys. Switching publishing is
the web app's (Settings → Encryption); there is no JMAP method for it.

**Encrypted subjects (RFC 9788).** The web app puts `Subject`, `From`, `To` and `Cc` inside the
encrypted entity, marked `protected-headers="v1"`, and sends `...` as the outer subject. Read the
inner `Subject` after decrypting and show it instead of an outer `...` (or `[...]`); fill a reply's
subject from it. When you send, do the same: the inner headers in your entity, `Subject: ...` on the
message you import.

**Accounts that keep decrypted mail.** When `keepsDecryptedMail` is true, work through
`DecryptedMail/pending` (`{accountId, limit}` → `ids`): download each Email's blob, decrypt, upload
the **inner MIME message whole**, and hand it over with `DecryptedMail/store`
(`{accountId, emails: {emailId: blobId}}` → `stored`, `notStored`). The server parses and sanitises
it itself; search, parcels, dates and rules then work on it.

**Shared mailboxes.** A shared mailbox can have a key of its own (team features). The shared
account's `urn:plmail:params:jmap:keys` capability carries `mailboxKey: {fingerprint, held}`, or
`null` when the mailbox has no key of its own and mail to it is encrypted to the owner's address key.
`held: false` means the user is still waiting for the key: an administrator's browser hands a copy
over. Say "Waiting for the key" rather than failing to decrypt. A copy is opened in three steps:

1. **Receiving key.** `Keyring/get` returns `receivingKeys: [{id, userKeyId, fingerprint,
   publicKey, privateKey, token}]`. Open `token` with user key `userKeyId`
   (`purposes.receivingKeyToken`). It is the passphrase of the armored `privateKey`.
2. **Copy.** `mailboxKeys: [{id, accountId, fingerprint, publicKey, privateKey, status, expiresAt,
   receivingKeyId, wrapped, keepDecrypted}]` holds one entry per mailbox the user holds a key for.
   `wrapped` is an OpenPGP message encrypted to receiving key `receivingKeyId`. Decrypting it gives
   the token.
3. **Mailbox key.** The token is the passphrase of the copy's `privateKey`. Decrypt the shared
   account's mail with it.

When writing from the shared mailbox, pass its `accountId` to `ContactKey/lookup`. `sender` then
names the mailbox key (`fingerprint`, and `mailbox` set to the account id). Sign with that key
and encrypt the sent copy to it, as the web does. `DecryptedMail/pending` and `DecryptedMail/store`
work on the shared account for anyone who may read it, when `keepDecrypted` is true. The keyring
stays read-only here: the receiving key is made, and copies are handed over, in a browser.
`mailboxKeyRequests` are for the owner's browser; an app ignores them.

**Do not** send decrypted text anywhere else, cache it unencrypted on disk, or show an encrypted
message's text in a notification ("Encrypted message" is the whole of it unless
`decryptedOnServer`). When the app password answers 401, delete the keys with it.

### Blobs: upload and download

**Upload** — `POST {uploadUrl}` with raw bytes and a `Content-Type`:

```json
{ "accountId": "7", "blobId": "u-91", "type": "image/png", "size": 40213 }
```

Max 50 MB (matches `maxSizeUpload`); larger gets `tooLarge` / 413. The declared type is stored as
metadata and echoed back, exactly as the spec requires — nothing is parsed or trusted. Uploads are
*staged*: unused ones are swept by a scheduled `app:prune:blobs` job, so upload close to when you
reference the blob.

**Download** — `GET {downloadUrl}` with `{accountId}`, `{blobId}`, `{name}` filled in.

`blobId` is namespaced and opaque: `m-<id>` (a whole message's RFC822 source), `p-<id>` (an
attachment part), `u-<id>` (a staged upload). Do not parse it — the namespacing exists precisely
because the underlying tables have independent autoincrement ids.

**Security behaviour you must design around:** the `accept` query parameter is **ignored** (honouring
it would let a caller relabel HTML as an image). `X-Content-Type-Options: nosniff` is always set, and
**only `image/*` is served inline** — everything else comes back as an attachment disposition. This
matters more here than in the web UI because a JMAP client may hand the URL straight to a webview.
Don't build a viewer that assumes inline rendering of arbitrary types.

The `{name}` segment is used only for the download filename and is never trusted for lookup.

### Attachment previews: `urn:plmail:params:jmap:attachmentpreview`

The web opens Word, OpenDocument, RTF, spreadsheet, CSV, text and slide attachments in a viewer,
and lists what is in an archive. The readers live on the server, in one copy; your app does not
parse these files ([#1404](https://github.com/karatektus/pl_mail/issues/1404)). Ask what an
attachment can be shown as:

```json
["AttachmentPreview/get", { "accountId": "7", "blobIds": ["p-123", "p-124", "p-125"] }, "a"]
→ { "accountId": "7", "notFound": [], "list": [
    { "blobId": "p-123", "kind": "page", "format": "xlsx",
      "url": "https://mail.example.com/app-preview/…", "expires": "2027-01-02T10:30:00Z" },
    { "blobId": "p-124", "kind": "archive", "format": "zip", "archive": { … } },
    { "blobId": "p-125", "kind": "none", "format": null, "reason": "unsupported" } ] }
```

- **`page`**: open `url` in a WebView. It is the web viewer's page without the web around it: no
  title bar, no download button (draw your own), no session and no cookie. Add any of
  `theme=light|dark` (left out, the person's own theme), `lang=<locale>` (left out, theirs) and
  `textSize=<percent>` (50–200) as query parameters. The URL is good until `expires`, for
  everything the page loads (its pictures, its sheet tabs), and stops working earlier if the person
  loses access to the mailbox. The top-level capability value says how long that is
  (`{ "grantLifetime": 1800 }`, seconds); ask again each time the viewer opens rather than keeping
  URLs. A document that will not read opens a page that says so, as on the web.
- **`archive`**: the listing as data, for your own list: `files`, `size` (both a lower bound when
  `complete` is false), `truncated` (entries were left off), `encrypted`, and `entries`, each with
  `path`, `name`, `depth`, `isFolder`, `size`, `modified` (UTCDate or `null`) and `encrypted`, in
  the order to draw them, folders before what is in them. Nothing inside an archive can be opened.
- **`none`**, with `reason`: `unsupported` (no reader for it: a PDF, a picture or video, a legacy
  `.doc`; show what you can show yourself), `encrypted` (the part is still ciphertext), `tooLarge`
  or `unreadable`. Offer download and open-with instead.
- Up to 50 blob ids a call. An id that is not one of this account's attachments is in `notFound`.

### Staying current: push

Three mechanisms, in descending order of what you should prefer.

**1. `PushSubscription` — the right answer for background delivery.**

Two transports behind one object. A create carrying `url` and `keys` is a **Web Push** subscription;
a create carrying `fcmToken` is a **Firebase** one. `fcmToken` is a plMail extension of RFC 8620's
object; everything else — `deviceClientId`, `types`, `expires`, the handshake — is identical.

```jsonc
// Web Push
["PushSubscription/set", { "create": { "s1": {
  "deviceClientId": "phone-42",
  "url": "https://ntfy.example.com/…",
  "keys": { "p256dh": "…", "auth": "…" },
  "types": ["Email", "Mailbox"]
}}}, "0"]

// Firebase — only when the session says "fcm": true
["PushSubscription/set", { "create": { "s1": {
  "deviceClientId": "phone-42",
  "fcmToken": "cX9…:APA91b…",
  "types": ["Email", "Mailbox"]
}}}, "0"]
```

The two shapes are exclusive. A create carrying both `fcmToken` and `url` is refused with
`invalidProperties` naming the conflict, rather than one being picked for you. `keys` is required
with `url` and **optional with `fcmToken`** — send it, see
[Sealed payloads over FCM](#sealed-payloads-over-fcm). A create
carrying `fcmToken` on an instance where FCM is unconfigured or switched off is refused with
`forbidden` — check the capability first; this is only a backstop.

`PushSubscription/get` reports which kind you got back, as a read-only `transport` of `"webpush"` or
`"fcm"`. You need it because `deviceClientId` is stable per device and re-registering *replaces* the
row: a phone that moved from a UnifiedPush distributor to Firebase has one subscription, not two.
Neither `keys` nor `fcmToken` is ever returned — both are the address of a device, and echoing them
would let anyone who can read one response push to it. `url` is `null` on an FCM subscription.

**Rotating an FCM token** is `PushSubscription/set` `update` with `fcmToken` on an existing FCM
subscription — the one address property an update may change, because Android reissues tokens on its
own schedule. It re-arms the handshake: `verified` goes back to false and a fresh `PushVerification`
is sent to the new token, so handle that the same way you handled the first one. `url` and `keys`
remain create-only; changing where an encrypted payload goes means a new create.

**There is a mandatory verification handshake, and it is the whole point.** On create, the server
immediately sends a `PushVerification` object to the address you gave — POSTed to the endpoint for
Web Push, delivered as an ordinary FCM data message for Firebase, identical JSON either way. You read
the code out of it and echo it back via a `PushSubscription/set` update. **Until you do, the
subscription receives nothing.** This is what stops the endpoint being an open relay — without it
anyone with an account could register a stranger's address. Budget for this round trip in your
onboarding.

**Every attempt to reach your device is logged server-side, and you can tell the user where to
look.** The verification you are waiting for, and every `StateChange` after it, writes a row visible
to that user in **Settings → Notifications** (per device: transport, verified state, and the last
delivery with its outcome) and to an admin at **/admin/push**. So "the app registered and never got
its code" is answerable without anyone reading a container log: the row says whether the server tried
and what the transport answered — `UNREGISTERED`, a 410, or "skipped, this install has no keys". The
log records the payload's `@type` and nothing else of it, so it never becomes a record of the user's
mail activity; do not build a feature that assumes more is kept.

**2. EventSource (SSE) — for a foreground session, briefly.**

`GET {eventSourceUrl}`, `text/event-stream`. Emits a `state` event immediately on connect (so you know
where you stand without an extra round trip), then further `state` events on change, plus `ping`
events (default 30s, minimum 5s).

**Read this before you use it:** each connection **holds a PHP worker for its entire life**. Under
FrankenPHP that is a hard capacity limit — N connected clients means N occupied workers, and once
they're all taken the server stops answering ordinary requests. On a home NAS, N is small.
Consequently the server **hard-closes every connection after 300 seconds** and expects you to
reconnect. Reconnect with backoff, and **disconnect as soon as your app backgrounds**. Background
delivery belongs on Web Push, not here.

`?closeafter=state` gives you one StateChange and an immediate close — the cheap way to resync
without holding a connection.

**3. Polling** — the fallback. Keep it infrequent; this is someone's Raspberry Pi.

**What a push actually contains:**

```json
{ "@type": "StateChange", "changed": { "7": { "Email": "9", "Mailbox": "3" } } }
```

Deliberately tiny. **JMAP never pushes mail content, only the news that a state token moved.** You
then call `Email/changes` to find out what. Tracked types: `Mailbox`, `Email`, `Thread`,
`EmailSubmission`. `Identity` is excluded — it changes only when the user edits their own addresses,
which they just did in your app.

**Over FCM the same JSON arrives as a data message**, never a `notification` payload — the system
tray must not draw anything before your app has seen it, because only you know whether the user is
already looking at that mailbox. The object above is the string value of one data key:

```json
{
  "message": {
    "token": "cX9…:APA91b…",
    "data": { "payload": "{\"@type\":\"StateChange\",\"changed\":{\"7\":{\"Email\":\"9\"}}}" },
    "android": { "priority": "HIGH", "ttl": "86400s", "collapse_key": "plmail-state-change" }
  }
}
```

So `RemoteMessage.getData()["payload"]` is a JSON string, and its `@type` is either `StateChange` or
`PushVerification` — the two types that carry no content. Collapse keys are per type — `plmail-state-change` and `plmail-push-verification`
— so a backlog of state changes collapses to the newest without ever discarding an undelivered
verification. Messages live 24 hours.

A token the server is told is `UNREGISTERED` or `NOT_FOUND` **destroys the subscription**, exactly as
a 404/410 does for Web Push. Quota rejections and Firebase outages do not.

#### Sealed payloads over FCM

A state change and a verification are tokens and ids, and travel as readable JSON in `payload`.
Anything that carries **content** — today `CalendarAlert`, a reminder with the event's title, and
`UpdateAvailable` — is never sent through Firebase readable. It is sealed to a key your app
registers, or it is not sent to that device at all.

Register the key with the subscription, exactly as a browser does for Web Push (RFC 8291): generate
a P-256 key pair and a 16-byte secret on the device, keep the private key there, and send

```json
["PushSubscription/set", { "create": { "s1": {
  "deviceClientId": "phone-42",
  "fcmToken": "cX9…:APA91b…",
  "keys": { "p256dh": "<base64url, 65-byte uncompressed point>", "auth": "<base64url, 16 bytes>" },
  "types": ["Email", "Mailbox"]
}}}, "0"]
```

An existing FCM subscription can be given keys, or new ones, with an `update` carrying `keys`. It
redoes no handshake. Check `fcmEncryption` in the session first: a server without it refuses the
property.

A sealed message has **no `payload` key**. It has `encrypted` instead:

```json
{ "message": { "token": "…", "data": { "encrypted": "<base64url>" }, "android": { "priority": "HIGH", "ttl": "86400s" } } }
```

The value is, base64url-encoded, byte for byte the body a Web Push POST would have carried with
`Content-Encoding: aes128gcm`: the RFC 8188 header (16-byte salt, 4-byte record size, 1-byte key
length, the server's 65-byte public key) followed by one encrypted record. Decrypt it as RFC 8291
§3.4 describes — ECDH between your private key and the key in the header, HKDF with your `auth`
secret — strip the trailing `0x02` delimiter, and you have the JSON object, to be handled like any
other payload. RFC 8291 Appendix A is a complete test vector.

```json
{ "@type": "CalendarAlert", "title": "Dentist", "body": "in 15 minutes",
  "url": "/calendar/day/2026-10-16", "tag": "412/display-15m/2026-10-16T09:00:00Z" }
```

`tag` identifies one reminder for one occurrence: use it so a redelivery replaces the notification
instead of adding a second. A sealed message carries no collapse key, so two reminders about two
appointments never replace one another.

**A device that registered no key is not sent these at all.** The delivery log records the skip as
`no-encryption-key`. Reminders on that device then depend on whatever the app schedules locally.

Every token comes from the same state manager the `/get` and `/changes` methods use, so a push and a
subsequent `/changes` can never disagree.

**Paging changes:** `/changes` returns at most **256** rows per call and sets `hasMoreChanges`. The
limit is deliberately modest for mobile — loop until it clears.

### Sync model, end to end

Understanding where mail comes from helps you set the right expectations in your UI:

| Account type | Ingest | Instant delivery |
|---|---|---|
| IMAP | plMail's own IMAP client, one IDLE connection per folder, all in one supervised process | IMAP IDLE — works on a LAN, no public URL needed |
| Gmail | Gmail REST + Batch API over OAuth2 | Google Cloud Pub/Sub watch → `/gmail/push` (requires public HTTPS + one-time instance setup) |
| Outlook / M365 | Microsoft Graph over OAuth2 (**not IMAP** — Exchange Online blocks it under Security Defaults) | Graph subscriptions → `/webhook/graph` (requires public HTTPS) |

A scheduled polling sync (every 15 minutes) backs all of them up whenever push isn't available. So:
**your app should never claim mail is "up to date" on the basis of push alone**, and should offer a
manual refresh. Equally, don't hammer a sync endpoint — the server is already trying.

The server fetches an account's **whole** history — there is no retention setting to widen. What
there is is a **backfill** that takes a while on a large mailbox: the newest mail lands first and
the rest follows over later runs, so old mail can be missing *temporarily*. The Session's
`urn:plmail:params:jmap:sync` account capability reports `backfillPending` for exactly this. If a
dated search finds nothing and that flag is set, the honest message is "older mail is still
arriving" — not "no results", and never "widen the sync window".

Threading is currently **RFC Message-ID based**, not Gmail-native `threadId`. Expect occasional
divergence from what the Gmail web UI groups together.

---

## 4. Behaviour: what your app must do

### Feature parity checklist

Ordered roughly by how much users will miss them.

**Reading**
- Unified inbox across accounts (client-side merge; see [§3](#session-discovery)).
- Conversation threading, newest expanded, older collapsed.
- Unread / starred / attachment state at a glance.
- Full-text search with the operator syntax above.
- Attachments and inline images; original (raw) message available on request via the `m-<id>` blob.

**Writing**
- Compose, reply, reply-all, forward. Rich text.
- Contact autocomplete (harvested from synced mail server-side, plus any CardDAV address book the
  user mirrors; ask `Contact/autocomplete` under `urn:plmail:params:jmap:contacts` — the server ranks
  over the whole address book, so it beats a local cache. The OS address book remains a sensible
  *supplement* for people the user has never mailed and has not added to a mirrored book).
- Send from any account **and any sendable alias** — always show the From picker.
- Draft autosave.
- Undo send (client-side for JMAP; see above).
- Scheduled send, driven by the server rather than by your own timer. The hold goes on the envelope
  (`HOLDFOR` / `HOLDUNTIL`) and `EmailSubmission/get` reports the release time and `"pending"` back
  for as long as it is held, so a "Scheduled" list can be built from the server's own answer. This
  entry used to say the opposite, because a held submission answered `notFound` — see
  [reading a submission back](#reading-a-submission-back).

**Organising**
- Move to — `Thread/set` `moveTo`, see [Moving](#moving-threadset-moveto).
- Labels: apply, remove, create, delete. Nested labels exist in the data model; nested label *UI* is
  still on the server roadmap, so flat-with-paths is acceptable.
- Archive = remove Inbox label. Trash = `destroy`. Both undoable.
- Snooze — bring a conversation back later. A **thread-level** property (`MessageThread.snoozedUntil`),
  exposed as `Thread/set`, a plMail extension accepting it, `isNew` and `moveTo` and nothing else.
  It goes through the same `ThreadSnoozeService` the web UI does, so a snooze set from a client and
  one set in the browser mean the same thing — which is the point, and why a locally-tracked snooze
  is still the wrong idea: it would disagree with the web UI and break on reinstall. This section
  used to say snooze was not exposed at all, and cited itself as the canonical "ask, don't work
  around" case; somebody asked.
- Mark read/unread, star.

**Settings**
- Appearance — `Appearance/get` and `Appearance/set` serve the whole object, including `fontFamily`,
  `fontScale`, `previewLines`, `unreadEmphasis`, `actionButtons`, `accountCorner`, `listAvatars`, `tabUnreadCount`, `darkReading`, the three
  per-surface densities and the read-only `logoStyle`, `logoMotif` and `logoPaint` (see [§2](#2-look-and-feel)). Build the token system regardless; read the
  server's values into it rather than inventing your own defaults. The five list properties
  (`previewLines`, `unreadEmphasis`, `accountCorner`, `listAvatars`, `tabUnreadCount`) are the web's
  Settings → Inbox → Message list since #608 and are served here unchanged for existing clients;
  the web's other row options (layout, attachment chips, label placement and so on) are not on the
  wire. `previewLines` reads 1 for the web's inline preview, and writing the number already stored
  leaves an inline preview alone.
- Account list and order.
- Templates — list, edit and insert them over `Template/*` and `TemplateFolder/*`; see
  [Templates](#templates). Insert through `Template/render`, and ask before sending with a
  recipient variable still open.
- Notification preferences.
- App password management is web-only today; link out to the web UI rather than reimplementing.

### Interaction rules

- **Be optimistic, then reconcile.** Star, read, archive and label changes should apply instantly in
  the UI and reconcile against the returned state. The server propagates outward asynchronously
  anyway.
- **Every destructive action is undoable**, and the undo lives in a toast at the bottom of the screen
  for a few seconds. Trash, archive, and send all follow this pattern in the web UI.
- **Reading a thread marks it read**, but only after it has actually been shown — not on prefetch.
- **Back always means back.** The mobile list⇄thread transition is a real navigation step.
- **Offline is a first-class state, not an error.** A home server is unreachable more often than a
  cloud one. Show cached mail, queue mutations, say plainly that you're offline, and retry.
- **Never poll aggressively.** No 5-second refresh loops, no keeping SSE open in the background, no
  re-querying the full list on every foreground.

### Error handling

| Situation | What to show |
|---|---|
| 401 | "Your app password was revoked or is invalid" → re-auth flow. Don't retry silently. |
| `unsupportedFilter` | A bug in your query builder. Log it; don't surface raw JMAP errors. |
| `tooLarge` on upload | Name the 50 MB limit. |
| Server unreachable | "Can't reach your server" — with the hostname. Users self-host; the hostname is genuinely useful to them. |
| Empty search results | If the query had a date/`before:` component and `backfillPending` is set, say older mail is still arriving. |
| No accounts connected | Deep-link to the web UI's account setup; account creation involves OAuth flows that belong in a browser. |

### Things not to do

- **Don't build against the HTML/Turbo routes.** They will change.
- **Don't hardcode `apiUrl`, `uploadUrl`, `downloadUrl` or `eventSourceUrl`.** Read them from the
  session object every time.
- **Don't parse `blobId`.** It's namespaced server-side and the spec forbids it.
- **Don't assume one account.** Ever.
- **Don't hold an SSE connection in the background.** You will take down someone's mail server.
- **Don't render message HTML on a dark background naively** — pick a strategy per message, and
  invert imagery back if you invert (see [§2](#the-mail-sheet--where-the-theme-stops-and-how-it-stops)).
  And don't render non-image blobs inline.
- **Don't invent keywords** — anything beyond `$seen`, `$flagged`, `$draft`, `$answered` is rejected.
- **Don't implement hard delete.** It doesn't exist and shouldn't.
- **Don't build a workaround for a missing server feature without asking first.** The server is
  actively developed and adding to it is a normal, available option — see
  [§0](#0-read-this-first-the-server-is-under-active-development). A workaround that duplicates
  server logic in the client is worse than a one-line request.

---

## 5. Getting a dev environment

```bash
docker compose up --build
```

Nothing to fill in first — secrets generate on first start, and the one setting with no sensible
default (the address plMail is reached at) is asked for on the setup screen. Open the app, create the
first administrator, add a mailbox.

Then, for your client: **Settings → App passwords → create one**, and point your client at
`https://localhost/.well-known/jmap`.

Useful during development:

```bash
docker compose exec php bin/console debug:router
```

```bash
docker compose exec php bin/console app:mail:sync
```

A test stack with its own Postgres (so you never touch real mail) is available via
`npm run test:env:up`, serving at `http://127.0.0.1:8001`. See
[CONTRIBUTING.md](../CONTRIBUTING.md) for the full console command reference and the test suites.

---

## 6. Quick reference

**Endpoints**

| Path | Method | Purpose |
|---|---|---|
| `/.well-known/jmap`, `/jmap/session` | GET | Session discovery |
| `/jmap/api` | POST | All reads and writes |
| `/jmap/upload/{accountId}` | POST | Blob upload |
| `/jmap/download/{accountId}/{blobId}/{name}` | GET | Blob download |
| `/jmap/eventsource` | GET | SSE state changes |

**Limits**

| Limit | Value |
|---|---|
| Upload size | 50 MB |
| Concurrent uploads | 4 |
| Request object size | 10 MB |
| Concurrent requests | 4 |
| Calls per request | 32 |
| Objects per `/get` | 500 |
| Objects per `/set` | 500 |
| `Email/query` limit | 500 (hard cap) |
| `/changes` rows | 256 per call |
| SSE connection lifetime | 300 s |
| App-password `lastUsedAt` write throttle | 300 s |

**Stack, for context**

Symfony 8 / PHP 8.4 · PostgreSQL 18 · Doctrine ORM · Symfony Messenger (Doctrine transport) ·
Mercure (web UI live updates) · FrankenPHP · AssetMapper + Tailwind v4 + Hotwire Turbo/Stimulus ·
libsodium-encrypted credentials · AGPL-3.0 · `linux/amd64` and `linux/arm64`.

**Server roadmap items that will affect clients**

These are already planned. If your client needs one sooner, say so — priorities are negotiable, and a
concrete client requirement is the best reason to move something up.

- Completing the label-based refactor (Label as *the* user-facing concept; Mailbox demoted fully to
  IMAP sync infrastructure).
- Gmail-native `threadId` threading, replacing Message-ID threading.
- Incoming IMAP flag sync over the IDLE stream.
- Nested label UI.
- A JWT issuance endpoint for a first-party app.
