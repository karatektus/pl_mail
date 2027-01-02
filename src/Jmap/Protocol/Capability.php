<?php

declare(strict_types=1);

namespace App\Jmap\Protocol;

/**
 * JMAP capability URNs (RFC 8620 / RFC 8621) advertised by this server.
 */
final class Capability
{
    public const string CORE = 'urn:ietf:params:jmap:core';
    public const string MAIL = 'urn:ietf:params:jmap:mail';
    public const string SUBMISSION = 'urn:ietf:params:jmap:submission';

    /**
     * Vendor extension: carries the VAPID public key a client needs before it
     * can create a PushSubscription. RFC 8620 defines no standard place for
     * it, and a client cannot call pushManager.subscribe() without it.
     */
    public const string PUSH = 'urn:plmail:params:jmap:push';

    /**
     * Calendar and CalendarEvent under the IETF draft's URN
     * (draft-ietf-jmap-calendars), in the draft's shape: an event's
     * `calendarIds` map, one `recurrenceRule`, a full read without a window —
     * what Stalwart speaks, and what plMail's own JMAP client reads from any
     * server, another plMail included.
     *
     * Once there was a vendor `urn:plmail:params:jmap:calendars` beside it, in
     * plMail's own shape, kept back from the IETF name while the draft moved.
     * That bought nothing but a second shape to answer in: no client but
     * plMail's own could read the vendor one, and the apps moved to this one.
     * It went in #879, as a breaking change. When the draft moves, this moves
     * with it, and the apps are released alongside.
     */
    public const string CALENDARS = 'urn:ietf:params:jmap:calendars';

    /**
     * TaskList and Task under the IETF draft's URN (draft-ietf-jmap-tasks-07),
     * in the draft's shape (#870). Named after the draft from the start, as
     * calendars came to be: plMail's own apps are its only clients so far, and
     * when the draft moves, this moves with it and the apps are released
     * alongside — a breaking change, said so in the changelog.
     *
     * What the draft has no word for is a `plmail.org:` property on the object:
     * a step is a Task with `plmail.org:parentId`, and a finished entry of a
     * repeating task names it in `plmail.org:occurrenceOf`. My Day needs none —
     * it is a view by dates, which a client draws from `due` and `start`.
     */
    public const string TASKS = 'urn:ietf:params:jmap:tasks';

    /**
     * Vendor extension: Appearance/get and Appearance/set — the theme the user
     * picked, so a phone paints what the browser paints.
     *
     * Vendor because it is one: RFC 8620 has no notion of a stored client
     * preference, and the vocabulary behind it (Theme, Layout, Density, the
     * background kinds) is plMail's own stylesheet, not a portable one. A
     * standard-looking URN would invite a client to assume the enums mean what
     * they mean somewhere else.
     */
    public const string APPEARANCE = 'urn:plmail:params:jmap:appearance';

    /**
     * Vendor extension: how much of an account the server has actually got
     * hold of, published in the Session's accountCapabilities and nowhere else
     * — it has no methods.
     *
     * It exists so a client can answer "why is this mail not in search?".
     * Without it the honest answer is unavailable: a search that misses old
     * mail looks identical whether the server has not fetched it yet or the
     * phone has not caught up, and the two need opposite responses from the
     * user. The URN is unchanged from when this published a retention window
     * as well: it is the account's sync state either way, and renaming it
     * would break every client that reads it for no gain.
     */
    public const string SYNC = 'urn:plmail:params:jmap:sync';

    /**
     * Vendor extension: the harvested address book, read-only, for recipient
     * autocomplete — and now also the front door of the writable address
     * book: Contact/query, Contact/get, Contact/set, Contact/referenceEmails,
     * Contact/duplicates, Contact/merge and Contact/mergeUndo.
     *
     * Deliberately NOT "urn:ietf:params:jmap:contacts". RFC 8621 has no
     * Contacts section at all and the JMAP Contacts draft describes an
     * AddressBook of full ContactCards a client may create, update and destroy.
     * plMail has none of that: a Contact here is a row a sync wrote by reading
     * message headers, with a name, an address and a count. Claiming the IETF
     * URN would advertise a writable address book behind a table nobody can
     * write to, and the first client to try would fail on a method that does
     * not exist rather than on a capability it could have checked for.
     *
     * The same call PUSH already made. Should plMail ever grow a
     * real address book, the standard URN can be advertised alongside this one
     * rather than in place of it.
     *
     * (It did grow one: Contact/set writes it. The URN stays, because the
     * object shapes are plMail's own and the reasoning above still holds —
     * renaming would break every client that reads it for no gain, the same
     * reason SYNC kept its URN when its meaning widened.)
     */
    public const string CONTACTS = 'urn:plmail:params:jmap:contacts';

    /**
     * RFC 9610, JMAP for Contacts: AddressBook and ContactCard, cards in
     * JSContact (RFC 9553). A published standard, unlike calendars, and what
     * Fastmail and Stalwart speak — so any JMAP client reads plMail's contacts,
     * another plMail's among them (see App\Jmap\Contact\ContactCards).
     *
     * Beside CONTACTS rather than instead of it: that one is plMail's own
     * autocomplete, duplicate and merge surface, with no RFC equivalent, which
     * the phone apps use. Its Contact/get, /query and /set overlap this one and
     * are for the apps to move off.
     */
    public const string IETF_CONTACTS = 'urn:ietf:params:jmap:contacts';

    /**
     * Email templates: the user's reusable messages, the folders they are
     * sorted into, and rendering one for insertion. Per user, like APPEARANCE,
     * so it appears at the top level of the Session and under no account.
     */
    public const string TEMPLATES = 'urn:plmail:params:jmap:templates';

    /**
     * End-to-end encryption for a native client (phase 6 of issue #28): the
     * person's keyring as the browser keeps it — wrapped, never readable here
     * — their contacts' keys, the key lookup the composer uses, and the queue
     * of encrypted mail an account that keeps decrypted mail still waits on.
     * Also the encryption fields on Email and the `fingerprints` argument of
     * Email/import. See docs/CLIENT_DEVELOPMENT.md.
     *
     * A vendor URN like the others; the concept called it `urn:plmail:keys`.
     */
    public const string KEYS = 'urn:plmail:params:jmap:keys';

    /**
     * Vendor extension: the inbox tabs, as the reader arranged them — which
     * built-in categories are switched on, the tabs they made themselves, and
     * the order of all of them. InboxTab/get and InboxTab/changes, plus
     * Thread.inboxTab and Email/query's threadInboxTab.
     *
     * On every account rather than at the top level like TEMPLATES, though the
     * tabs are the user's: Thread.inboxTab is an account-scoped property, and
     * the change log a phone is pushed from is per account. Every account of a
     * user answers with the same tabs, the way a label is a Mailbox in each.
     */
    public const string INBOX_TABS = 'urn:plmail:params:jmap:inboxtabs';

    /**
     * Vendor extension: NotificationSettings/get and NotificationSettings/set —
     * which mail is worth a notification, per user (#369). The browsers are
     * filtered by the server; the phone apps read this and filter their own
     * pushes, which also drive their sync and so cannot be filtered here.
     * Per user, like APPEARANCE, so at the top level of the Session only.
     */
    public const string NOTIFICATIONS = 'urn:plmail:params:jmap:notifications';

    /**
     * Vendor extension: Preferences/get and Preferences/set — the rest of
     * Settings for the apps (#1119): profile, reading, list, sidebar, pins,
     * encryption. Per user, so at the top level of the Session only.
     */
    public const string PREFERENCES = 'urn:plmail:params:jmap:preferences';

    /**
     * Vendor extension: MailRule/get, /set and /run — the person's own
     * filters (#1121). Per user, so at the top level of the Session only,
     * carrying the condition and action vocabulary an editor is built from.
     */
    public const string RULES = 'urn:plmail:params:jmap:rules';

    /**
     * UserSettings/get and UserSettings/set (#1030): every user setting the
     * web has, described so an app draws its settings screens from the server
     * instead of a copy of the web's cards. IETF-style, as decided for tasks
     * in #870. Per user, so at the top level of the Session only; carries the
     * server's version for "Server x · App y" beside the account.
     */
    public const string USER_SETTINGS = 'urn:ietf:params:jmap:usersettings';

    /**
     * Vendor extension: the reader's unified inboxes (#265) — name, icon,
     * order, and which accounts each one lists. UnifiedInbox/get and
     * UnifiedInbox/changes. On every account for the reason INBOX_TABS is:
     * the change log a phone is pushed from is per account, and every account
     * of a user answers with the same inboxes.
     *
     * Read-only for now. The inboxes are arranged in the web's settings; a
     * client draws them and lists each one's accounts.
     */
    public const string UNIFIED_INBOXES = 'urn:plmail:params:jmap:unifiedinboxes';

    /**
     * Vendor extension: the merged label list (#1347). Every mailbox owns its
     * labels, so two mailboxes with an "Invoices" are two Mailboxes; the web
     * shows them as one row, and LabelGroup/get sends that row, with the
     * Mailboxes it is made of. LabelGroup/changes, and LabelGroup/set for the
     * reader's own colour and hiding. On every account, as UNIFIED_INBOXES.
     */
    public const string LABEL_GROUPS = 'urn:plmail:params:jmap:labelgroups';

    /**
     * Vendor extension: pins (#654, #615). The $pinned keyword on an email
     * that is pinned on its own or is the newest received email of a pinned
     * conversation, so a conversation is pinned when any of its emails
     * carries it. Settable through Email/set: true pins that email, false
     * takes off whatever pinned it, the conversation's pin included. Usable
     * in hasKeyword, and as the `pinned` sort property on Email/query.
     *
     * At the top level only, like NOTIFICATIONS: what it carries is the
     * user's three choices and how many pins they have, so an app can ask
     * "pin anyway?" itself. The server never refuses a pin over the count —
     * the reminder is a question, and the person answers it.
     */
    public const string PINS = 'urn:plmail:params:jmap:pins';

    /**
     * Vendor extension: how the person lists mail (#615). `conversationView`
     * is the web's switch; off, the lists show one row per email, which a
     * client draws with Email/query without collapseThreads. `labelsByAccount`
     * is the web's other list switch (#690, #698). A hint at the top level like
     * PINS, with no methods of its own.
     */
    public const string LIST_VIEW = 'urn:plmail:params:jmap:listview';

    /**
     * Vendor extension: remote images (#934, pl_mail_android#57). At the top level,
     * `alwaysShowImages` — the user's switch to load every message's images —
     * and the methods TrustedImageSender/get and /set, the senders whose images
     * load. Both per user, as on the web.
     */
    public const string REMOTE_IMAGES = 'urn:plmail:params:jmap:remoteimages';

    /**
     * Vendor extension: saving attachments to the user's connections
     * (pl_mail_android#24). Integration/get lists the connections the web's
     * "Save to…" offers, and Integration/upload saves an email's attachments
     * to one of them from the server, so the bytes never pass through the
     * client. Per user, at the top level, with nothing to advertise there.
     */
    public const string INTEGRATIONS = 'urn:plmail:params:jmap:integrations';

    /**
     * Vendor extension: how an account is presented — its colour, `color` and
     * `darkColor` as `#rrggbb`, the dot and row mark the web paints it with
     * (pl_mail_android#132). Per account in accountCapabilities, like SYNC,
     * and with no methods; not under APPEARANCE, which is the user's and is
     * deliberately not repeated per account.
     */
    public const string ACCOUNT = 'urn:plmail:params:jmap:account';

    /**
     * Vendor extension: asking a model for something (#946) — writing help,
     * a summary, a translation, and whatever is added after them. One
     * generic object, AiJob, for every feature; the Session's `features`
     * says which this person may use. The server makes every model call and
     * keeps the host, the model and any key; a client never sees them.
     */
    public const string AI = 'urn:plmail:params:jmap:ai';

    /**
     * Vendor extension: a mailbox somebody shared with this person (#1068),
     * published as a JMAP account of its own (`isPersonal: false`) with this
     * capability saying what they may do in it — the same rights the web
     * checks: read or organize the mail, send none/draft/on behalf/as, from
     * which addresses, and manage. Every mail method on the account checks
     * the right it needs and answers `forbidden` without it. Its own methods,
     * SharedMailbox/get and /set (#1078), are the member's settings for each
     * mailbox shared with them.
     */
    public const string SHARED_MAILBOX = 'urn:plmail:params:jmap:shared-mailbox';

    /**
     * Vendor extension: what an administrator allows this person (#1069) —
     * the feature switches and the rules about adding mailboxes, after their
     * groups and their own settings are added up. At the top of the Session,
     * as they are per person. So an app can hide what would be refused; the
     * methods of a feature that is off are refused regardless (`forbidden`).
     * Everything allowed while team features are off.
     */
    public const string POLICIES = 'urn:plmail:params:jmap:policies';

    /**
     * Vendor extension: reactions (#1151) — Gmail's emoji replies, drawn on
     * the Email they react to. Email/get's `reaction`, `reactionTo`,
     * `reactions` and `canReact` (ReactionProperties), Email/react, which has
     * the server send one, and Email/unreact, which takes it back while it is
     * held (#1155). At the top level, `sendReactions`: the user's
     * switch, off by default, which `canReact` already includes.
     *
     * Vendor because there is nothing else: RFC 9078 defines reactions in
     * mail but no JMAP for them, and there is no draft. If one comes, this
     * moves to it as calendars did, with the apps released alongside.
     */
    public const string REACTIONS = 'urn:plmail:params:jmap:reactions';

    /**
     * Vendor extension: deleting mail for good (#1401). Email/purge, which
     * removes Emails already in Trash or Spam here and at the provider, and at
     * the top level `deleteNow`: the user's switch (Settings → Inbox →
     * Disposal), without which Email/purge is refused.
     *
     * Vendor because RFC 8621 has no such thing: its destroy is what plMail
     * answers with a move to Trash, and a client is right to treat that as
     * undoable. A purge a client could reach by accident would not be.
     */
    public const string DISPOSAL = 'urn:plmail:params:jmap:disposal';

    /**
     * Attachment previews for the apps (#1404): AttachmentPreview/get, which
     * answers a document with a short-lived page to show in a WebView and an
     * archive with its listing as data. The readers are the web viewer's, on
     * the server, in one copy, so an app never parses a Word file itself.
     *
     * Vendor because JMAP has no viewer of its own. The top-level value says
     * how long a page's grant lasts (`grantLifetime`, seconds), so an app
     * knows when to ask for a new one rather than finding out from a 404.
     */
    public const string ATTACHMENT_PREVIEW = 'urn:plmail:params:jmap:attachmentpreview';

    /**
     * Capabilities a client is currently allowed to declare in "using".
     * Grow this list as new object types come online.
     *
     * SYNC is here despite having no methods. A client that reads it out of
     * the Session and lists it in "using" — which is the obvious thing to do
     * with a capability you depend on — would otherwise have its whole request
     * refused with unknownCapability.
     *
     * PUSH is here for the same reason: the Session has advertised it since Web
     * Push came in, and a client that copied the Session's capabilities into
     * "using" had every request refused. AdvertisedCapabilitiesTest now holds
     * every advertised URN to this list, so the next one cannot slip past.
     *
     * @var list<string>
     */
    public const array SUPPORTED = [
        self::CORE,
        self::MAIL,
        self::SUBMISSION,
        self::PUSH,
        self::CALENDARS,
        self::TASKS,
        self::APPEARANCE,
        self::SYNC,
        self::CONTACTS,
        self::IETF_CONTACTS,
        self::TEMPLATES,
        self::KEYS,
        self::INBOX_TABS,
        self::NOTIFICATIONS,
        self::PREFERENCES,
        self::RULES,
        self::USER_SETTINGS,
        self::UNIFIED_INBOXES,
        self::LABEL_GROUPS,
        self::PINS,
        self::LIST_VIEW,
        self::REMOTE_IMAGES,
        self::INTEGRATIONS,
        self::ACCOUNT,
        self::AI,
        self::SHARED_MAILBOX,
        self::POLICIES,
        self::REACTIONS,
        self::DISPOSAL,
        self::ATTACHMENT_PREVIEW,
    ];
}
