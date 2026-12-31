# Other clients

plMail speaks JMAP, so a third-party mail app can read and send through it without going near your
provider's credentials. It is also a progressive web app, so the browser you already use can behave
like an installed client and notify you of new mail with the tab closed.

## The plMail app for Android

The native app is on [Google Play](https://play.google.com/store/apps/details?id=de.pluetzner.plmail)
as a paid app in early access. The same app is free from the
[GitHub releases](https://github.com/karatektus/pl_mail_android/releases/latest), which also carry a
build without any Google code (push through UnifiedPush instead of Firebase). Buying it on Play is,
for now, the main way this project supports itself.

To connect it, open **Settings → App passwords → Pair a device** and scan the QR code with the app.
The same panel links to both downloads.

## Connecting a JMAP client

Two things: an app password, and one URL.

1. **Settings → App passwords → Generate**, named for the app you are connecting. The secret is
   shown once and looks like `plmail_` followed by 64 hex characters.
2. Give the app your **email address** as the username and the **app password** as the password.
3. If it asks for a server or JMAP URL, give it the session address, which the settings page prints
   for you:

   ```
   https://your-domain/jmap/session
   ```

Give it the **session** address, not `/jmap/api`. The API endpoint only accepts POST, so a client
that has been pointed at it will fail its first request in a way that looks like a broken server.
Everything else — the API URL, the upload and download URLs, the event-source URL — is discovered
from the session object, which is exactly how a JMAP client is meant to find them.

`https://your-domain/.well-known/jmap` answers the same thing, for clients that look there.

Credentials go over `Authorization` as either a bearer token or HTTP Basic. With Basic, the username
is genuinely checked against the token's owner — a wrong address is rejected rather than silently
operating as whoever owns the token.

The JMAP firewall is stateless and holds no session, and two-factor authentication does not apply to
it. That is why app passwords exist: a mail client has no way to present a six-digit code. Access is
withdrawn by revoking the app password, not from the Security page.

An app password is **user-scoped**. One credential enumerates every mail account you have connected,
matching the JMAP session object, which is why a client shows all of them at once.

### Limiting what an app password may do

The same page carries three switches — **read**, **send**, and **delete and move** — and a
credential gets only what was ticked. All three are granted by default, which is what an app
password had before the switches existed, so nothing changes unless you untick something.

A capability the credential does not hold is refused **per method call**, with a JMAP `forbidden`
error inline in the response rather than a transport-level 403 — a client that receives a 403
tends to declare the session dead and stop trying, which turns a limited credential into a broken
account. `Email/set` carries three powers in one call, so it is decided per operation: creating a
draft needs **send**, updating keywords or mailboxes needs **read**, and destroying needs
**delete**; a call asking for more than the credential holds is refused whole.

A credential with none of the three can do nothing at all. That is deliberate: a value the server
does not recognise is dropped rather than read as full access, so the failure always goes the safe
way.

## Pairing a device

**Settings → App passwords → Pair a device** shows a QR code for a plMail app to scan. The app
exchanges it for an app password of its own, which then appears in the list under whatever name the
device gave — so somebody with four phones can tell which one to revoke.

The code works **once**, expires after **two minutes**, and carries no credential itself. It is
issued from behind your session; the exchange is not, because a device that could already
authenticate would not need to pair.

The code also tells the app where the server is. That is the public address from **Admin →
Address**, so a phone paired at home keeps working away from it; an install with no address on file
uses the one your browser is on.

## What a client can expect

`Mailbox`, `Email`, `Thread`, `EmailSubmission`, `Identity` and `PushSubscription` are implemented,
along with search snippets and a calendar extension of plMail's own. The full, current list —
including what is deliberately absent, how the id spaces work, and the four object mappings that
surprise people — is in **[Client development](../CLIENT_DEVELOPMENT.md)**, which is the
protocol-level reference and the thing to read before writing anything against this server. Do not
work from this page for that; work from there.

Two notes worth having here rather than there:

- The server is under active development, and the client guide's opening section says what that
  means for your app. Read it first — including its standing invitation to ask for a method rather
  than engineer around its absence.
- Calendars are advertised under the IETF draft's URN, `urn:ietf:params:jmap:calendars`, in the
  draft's shape. JMAP for Calendars is not yet a standard, so when the draft changes, plMail's
  server and apps change with it.

## The web app

plMail ships a web app manifest, so any browser that supports installing one can add it to a home
screen or a dock. It opens standalone, on the inbox.

On iPhone and iPad this is not optional if you want notifications: Safari only offers them once the
app has been added to the Home Screen. Open plMail in Safari, tap Share, then **Add to Home
Screen**, and enable notifications from there.

The service worker deliberately caches **nothing**. A mail client showing stale cached mail is worse
than one that says it is offline, and cache invalidation on an authenticated app is a good way to
leak one account's mail into another session.

## Browser notifications

**Settings → Notifications** turns them on for the device you are sitting at. Each device is
separate — the toggle is about **This device** and says so.

The states it reports:

| State | Means |
|---|---|
| **On — this device gets notified of new mail.** | Registered and verified |
| **Waiting for this device to confirm…** | The verification handshake has not come back yet |
| **Off — this device will not be notified.** | Not registered |
| **Blocked in your browser settings.** | Allow notifications for the site, then try again |
| **This browser cannot receive notifications.** | On iPhone and iPad, add plMail to the Home Screen first |
| **Push is not configured on this server.** | No VAPID keys — see below |

Registration is a genuine handshake, not a claim. plMail sends a verification code to the endpoint
the browser gave it, the service worker posts the code back, and only then is the device
deliverable. First-party or not, the guarantee is the same one a third-party client gets: the
endpoint provably reaches this user's device.

Re-subscribing from the same browser replaces its registration rather than piling up dead endpoints
— browsers rotate the endpoint URL, and plMail keys on an id the browser keeps.

**What it notifies about.** A device registered here is told when new mail arrives that falls under
one of your notification switches (below), and about nothing else: not reading, starring, archiving
or moving something, not spam, not a draft or a copy of something you sent, and not mail being
imported or arriving in a mailbox that is still importing. The notification says "New mail", or
who wrote and the subject if you ask for that (below). A message whose arrival time plMail cannot
work out from its headers is not announced.

Mail counts as new only once your [filters](filters.md) have run. A message a filter marks as read
or moves to Trash or Spam is not announced, and one it archives only for a label you ticked (below).
Neither is mail that was already read when plMail fetched it — opened on your phone a moment
earlier, say.

**Choosing what notifies.** **Settings → Notifications → Which mail notifies → Notify for** has a
box for each inbox tab and one for each of your labels. Until you choose, only **Primary** is
ticked, as in Gmail and in the Android app. Mail notifies when it lands in a tab you ticked, or
carries a label you ticked — also when a filter took it out of the Inbox, so "file under Work and
archive" still reaches you if Work is ticked. If you keep your inbox as one list (no tabs), there is
a single **Inbox** box instead of the tabs. With nothing ticked, no mail notifies.

The choice is yours, not one device's: it applies to every browser you registered and to the Android
app, which reads it from plMail. A browser is told only about mail you ticked, because plMail decides
on the server; the app gets every change (it needs them to stay in sync) and decides with the same
boxes on the phone. Mail the assistant is still sorting is announced once it has been put in its tab,
a few seconds late and only once.

**Show sender and subject** (off by default) puts who wrote and the subject in a browser's
notification instead of "New mail", and a click opens that conversation. Mail that came in together,
a sync that brought three, is one notification: "3 new messages" and who sent them. A click on any
plMail notification uses the plMail tab you have open, as Gmail does, and opens a new one only when
there is none. The words never travel with the push. The push service learns only that something
changed, and the browser asks plMail for the words over your own session when the push arrives, so a
browser that cannot reach plMail at that moment says "New mail". They then show on a locked screen
as well. Like the boxes above, it applies to every browser of yours.

**Only notify for unread mail** (off by default) deals with a push that cannot be recalled: with
notifications on in several browsers, each one says "New mail" even when you read or deleted the
message on your phone a minute later. A browser with this on waits twenty seconds after the push and
asks whether the mail the push was about, or anything that came after it, is still unread. If not,
it shows nothing, and it takes down a notification it had shown for earlier mail. Unread mail from
before the push does not count, and neither does unread mail in a tab or label you did not tick.

**The browser tab icon.** Its own card on the same page, because it is no push: **Show a count**
(off by default) puts a number in the bottom right corner of plMail's icon in the browser tab, black
with a thin white outline, so a pinned tab shows whether mail is waiting. Past 99 it says 99+, and
at nothing it goes away. It keeps up while the tab is in the background and needs no push: it works
with notifications off. Like the boxes above, it applies to every browser of yours. Once it is on,
three choices say what it counts:

- **What it counts:** *New* (the default) counts the conversations from the last day that no list
  has shown you yet, the ones the sidebar marks with a dot; looking at the Inbox clears them.
  *Unread* counts every conversation in the Inbox you have not read.
- **Which inbox** (with more than one account group): every group together (the default), or one
  group's Inbox. An account in two groups is counted once.
- **Which workspaces** (with more than one [workspace](workspaces.md)): *All* (the default) counts
  every account whichever workspace is on screen. *This one* counts only the accounts of the
  workspace on screen, as the tab title does.

Two other kinds of push go to the same devices and are not affected: a reminder from
[Calendar alerts](calendar-alerts.md), and the notice an administrator gets when a newer plMail is
available. Apps that register through JMAP (`PushSubscription/set`), and an Android phone through
Firebase, are different too: they are told about every change, because they ask what moved and
decide for themselves what to show.

**Registered devices** lists every device on the account below the toggle, not just this one: the
phone app, the tablet, the other laptop. Each line says which transport it uses (Web Push or
Firebase), whether the verification handshake completed, and what happened the last time something
was sent to it — delivered, failed, or nothing sent yet. That last part is the useful one when a
phone goes quiet, because "we tried and the address is dead" and "nothing has ever been sent" are
opposite problems and used to be indistinguishable from the outside.

A device whose address is permanently dead is dropped automatically and disappears from the list;
re-enabling notifications on that device registers it again.

Each line also has a **Remove**, which is the only remedy for the opposite problem: a registration
that works exactly as designed and should not exist. The usual shape of it is an old build of an app
still registered under a device id nothing uses any more, so one phone receives every notification
twice. Nothing about that registration fails, so nothing retires it on its own.

Removing it stops deliveries to that device from the next notification onwards. It does not
uninstall anything or switch anything off on the device itself — an app that still wants
notifications registers again the next time it runs, and reappears in the list. What removal does
*not* take with it is the history: the delivery log is keyed on the device id rather than on the
registration, so the rows describing a removed device remain in the admin's log at `/admin/push`
until they are pruned by age.

What the line never says is *what* was
pushed — the record keeps only whether it was a mail state change or a verification, never anything
about the mail itself.

A notification about mail carries **no mail content**. It is a JMAP `StateChange` object, which says
that something moved and nothing about what, so the app fetches the detail when it is opened.
Calendar reminders are the exception: they carry their own text, because a reminder that makes you
open the app to find out what it is about is not a reminder. That payload is encrypted end to end
under the subscription's own key, so the push service sees ciphertext.

If the server has no VAPID keys, nothing here works and the page says so. Generating them is one
command:

```
docker compose exec php php bin/console app:push:generate-vapid-keys
```

## Where to read further

- [Client development](../CLIENT_DEVELOPMENT.md) — the protocol reference: methods, filters, id
  spaces, push, and the behaviour a client is expected to implement.
- [JMAP](../internals/jmap.md) — what is implemented, what is deliberately not, and why.
- [Security](security.md) — app passwords, revocation, and what two-factor authentication does not
  cover.
- [Configuration reference](../install/configuration.md) — `APP_PUBLIC_URL` and the VAPID keys.

## Things that bite

**Pointing a client at `/jmap/api` instead of `/jmap/session` fails in a confusing way.** The API
endpoint only accepts POST. The settings page prints the address to use; copy it from there.

**Two-factor authentication does not protect `/jmap`, and cannot.** Revoking an app password is the
only way to withdraw a client's access.

**An app password reaches every account you have connected.** It is scoped to you, not to one
mailbox, so revoking it disconnects the app from all of them at once — and there is no way to hand a
client only one account.

**The secret is shown once, and there is no second chance.** Not from a screen, not from the
database. Revoke and generate another.

**Notifications need the service worker registered before you subscribe, not after.** The
verification code arrives as a push message, so there has to be something there to receive it — which
is why the sequence is fixed and why a subscription can sit in "waiting to confirm" if the worker
never came up.

**A device that never confirms stays undeliverable.** The state is honest about it rather than
claiming success, but nothing retries on its own; toggling notifications off and on re-issues the
handshake. In the device list it reads as **Not verified** with a delivery beside it — the
verification was sent and the device never answered.

**"Nothing sent yet" beside a verified device is normal.** Push only fires when something actually
changes, so a quiet mailbox produces no deliveries at all. It is only worth reading as a problem
next to an unverified device, where it means the handshake never even left.

**Push notifications require a public HTTPS address.** Without one the browser's push service cannot
reach this server, whatever the toggle says locally.
