# Files and integrations

plMail can pull a file out of a service you already use and attach it to a message, and push an
attachment the other way into that service. Nine services are supported: **Nextcloud**,
**OpenCloud**, **Immich**, **Paperless-ngx**, **Google Drive**, **Google Photos**, **OneDrive**,
**Dropbox**, and any plain **WebDAV** server — FileBrowser Quantum, a Synology NAS, `rclone serve
webdav`, Apache mod_dav.

Connections belong to one user and are revocable one at a time. Which services are offered at all
is an administrator's decision — see [Administration](admin.md).

## Connecting a service

**Settings → Integrations**. Services your administrator has enabled appear under **Connect a
service**; anything not enabled says *Your administrator has not enabled this service*, and
anything plMail cannot talk to yet is listed separately under **Not available here** with its setup
notes still readable.

How you connect depends on the service:

| Service | How it authenticates | What you supply |
|---|---|---|
| Nextcloud | App password, or approval in the browser | Server address, username, app password — or just the address |
| OpenCloud | App token | Server address, username, app token |
| Immich | API key | Server address, API key |
| Paperless-ngx | API token | Server address, API token |
| Google Drive | Sign-in | Nothing — the consent screen |
| Google Photos | Sign-in | Nothing — the consent screen |
| OneDrive | Sign-in | Nothing — the consent screen |
| Dropbox | Sign-in | Nothing — the consent screen |
| WebDAV | Password or token | Full folder address, username if the server wants one, password or token |

The app-password services also take a **Name**, which is only shown to you and exists so two
connections can be told apart. That is not decoration: you can legitimately have two Nextclouds,
home and work, and the button stays available after the first connection for exactly that reason.

If your administrator has pinned a server address for a self-hosted service, the address field is
absent rather than disabled, and a submitted value is ignored regardless.

For the self-hosted services, create a credential on the service rather than using your login
password. Nextcloud puts app passwords under **Settings → Security → Devices & sessions**; OpenCloud
puts app tokens under your account settings → **App Tokens**; Immich
puts API keys under **Account Settings → API Keys**; Paperless-ngx shows an API token under **My
Profile → API Auth Token**; FileBrowser Quantum creates API tokens for WebDAV. An app password or token is individually revocable and works alongside
two-factor authentication; a login password is neither.

### Connecting Nextcloud by approving in the browser

Nextcloud does not need the copy and paste. The connect form has **Connect with browser approval**
above the fields: it opens your Nextcloud in a new tab, you log in there — two-factor sign-in and
single sign-on work as usual — and approve plMail, and the connection is saved by itself, with the
same check as a typed app password. Under the hood this is Nextcloud's Login Flow v2: Nextcloud
creates an app password named *plMail* and hands it over, so it appears under **Devices & sessions**
like any other and is revoked there the same way.

Fill in the **Name** and, unless your administrator pinned it, the **Server address** first; the
username comes from Nextcloud. The approval stays open for 20 minutes. Using the button on an
existing connection's edit form replaces its credential — the way to recover from a revoked app
password — but does not revoke the old one: remove the old device in Nextcloud yourself.

The button is refused when Nextcloud answers with an approval address on a different host than the
server address, which happens behind a reverse proxy whose overwrite settings point elsewhere. The
app password fields below it still work.

Saving always probes the connection there and then. A connection that stores cleanly but cannot
list a folder is worse than a visible failure, because you would only find out halfway through
writing a message. The result is kept on the connection, so the list can say a connection has gone
stale before you next need it.

## Managing a connection

Each connected service offers **Test**, **Pause** / **Resume**, **Edit** and **Disconnect**.

**Test** re-probes on demand, for when the service was down or a credential was rotated at the far
end. **Pause** keeps the connection but takes it out of every menu. **Disconnect** removes it;
files already attached to mail are unaffected.

On the edit form the credential field is write-only. Leaving it blank keeps the stored one, so
renaming a connection does not mean re-pasting an app password you may no longer have.

## What each service can do

Not every service can do everything, and the interface keys off the capability rather than off the
service name — so a service that gains or loses an ability changes in exactly one place.

| | Browse | Download | Upload | Share link | Preview | Search | Timeline |
|---|---|---|---|---|---|---|---|
| Nextcloud | yes | yes | yes | yes | yes | yes | — |
| OpenCloud | yes | yes | yes | yes¹ | yes | yes | — |
| Google Drive | yes | yes | yes | yes | yes | yes | — |
| OneDrive | yes | yes | yes | yes | yes | yes | — |
| Dropbox | yes | yes | yes | yes | yes | yes | — |
| Paperless-ngx | yes | yes | yes | — | yes | yes | — |
| Immich | yes | yes | yes | — | yes | yes | yes |
| Google Photos | yes | yes | yes | — | yes | — | — |
| WebDAV | yes | yes | yes | — | — | — | — |

¹ Only when the OpenCloud administrator allows public links without a password; see below.

The practical consequences: a service without **Upload** never appears in **Save to** or in the
`saveToIntegration` filter action; a service without **Share link** can only attach a copy; a
service without **Search** gets no search box in the picker. Immich is the only one that can
summarise its library as dates, which is what its scrubber is.

Google Photos has no text search because its Library API offers none — only album and date filters.

Paperless-ngx has no share link for a different reason: it can share a document, but only through a
separate permissioned feature with its own expiry, and publishing a filed document is a much bigger
act than attaching one to a message.

## OpenCloud

OpenCloud is a fork of ownCloud Infinite Scale, and plMail reaches it over the same WebDAV paths as
Nextcloud. It signs people in through an identity provider, so the credential is an **app token**:
create one under your account settings → **App Tokens** and paste it with your username. Pick a long
expiry when you create it — an expired token stops working, and the connection then says so. With
single sign-on the username may be the ID shown on OpenCloud's preferences page rather than your
login name.

The picker opens on your **personal space**, with every **project space** you are a member of listed
first as a folder of its own. Files others shared with you are in the **Shares** folder, as in
OpenCloud's own web interface. You can attach from, save into and make folders in all three, as far
as your permissions there allow. Search covers all of them at once and matches anywhere in a file
name, like Nextcloud's; searching inside a folder keeps to that folder.

There are no calendars or contacts behind an OpenCloud connection. If your server has a calendar
server beside it, connect that as CalDAV.

## Plain WebDAV

For a file server that is neither Nextcloud nor OpenCloud. The address is the **full address of the
folder** plMail should open, path included, not just the host: on FileBrowser Quantum that is
`/dav/` followed by the source name, for example `https://files.example.com:8080/dav/cargobay/`.
plMail opens exactly that folder and everything below it, and nothing above.

The username is optional. FileBrowser Quantum takes an API token as the password and ignores the
username; other servers want both. Connecting checks the address straight away: a wrong path says
so, and a refused password or token reads as expired or revoked, since that is the usual reason.

WebDAV has no public links, previews or search, so the picker shows a file icon instead of a
thumbnail, has no search box, and attaches copies only. Saving into a folder and making new folders
work as on Nextcloud. Only the basic WebDAV methods are used — listing, downloading, uploading and
making folders — so a server that refuses locking, as FileBrowser Quantum does, works as well.

## Paperless-ngx, which has no folders

Paperless replaced folders with tags on purpose, so plMail browses its **tags** as the folder layer.
The picker opens on every tag, as folders, with the newest documents listed under them; opening a tag
lists that tag's documents. **Save to** files an attachment under a tag, and leaving the destination
empty files it under none — Paperless's own inbox, which is where an unsorted document is meant to
land.

Search goes through Paperless's full-text index, which reads the OCR layer as well as the title and
metadata. A scanned receipt is findable by a line item nobody ever typed, which is the point: there
is no reason to open Paperless, find a document and download it before attaching it. Searching from
inside a tag stays inside that tag.

Attaching a document fetches the **archived** copy — the searchable PDF Paperless made when it filed
the document — falling back to the original where it could not make one.

## Attaching from a service

In the compose window, **Attach from a service** opens the picker in a modal. It offers every
service you have connected that plMail can **download** from, since a service you can list but not
fetch from would open a picker that could attach nothing.

Folders are plain links inside the modal, so there is no client-side routing and the back button
behaves. Photo libraries render as a grid of previews and file stores as a list of names — nobody
recognises a photo by reading `IMG_4821.jpg`, and nobody picks a spreadsheet out of a wall of
thumbnails.

Previews are proxied through plMail rather than fetched by the browser, because services put
previews behind the same credential as the originals. Something with no preview at all — a zip, a
face crop that was never generated — gets a neutral placeholder rather than a failed request.

Each selected file is attached as a **Copy** or, where the service supports it, as a **Link**. A
copy pulls the bytes into the draft and counts against the **150 MB per file** attachment ceiling; a
link asks the service for a public URL and moves nothing.

Where a service is down, the picker says so where the files would have been. It does not answer
with an error page — a failing service is a fact about the connection, recorded on it for the
settings list to show, not a reason to stop rendering.

## Saving an attachment out

**Save to** on an attachment in a message uploads it to a connected service that supports
uploading. Where it lands is the service's own default — the files root, or no album — unless a
folder has been set on the connection.

This works for attachments plMail has never stored locally: a Gmail or Microsoft Graph attachment
is materialised on first access and uploads exactly like a locally stored one.

A filter can do the same thing automatically with the **Save attachments to** action; see
[Filters](filters.md).

## Where to read further

- [Administration](admin.md) — enabling services, registering OAuth applications, pinning a server
  address.
- [Filters](filters.md) — saving attachments to a service without being asked.
- [Mail](mail.md) — the compose window and the attachment ceiling.
- [Security model](../internals/security-model.md) — how stored credentials are encrypted.

## Things that bite

**A private or loopback address is refused unless it is allow-listed.** Self-hosted services live on
addresses an authenticated user could otherwise aim plMail's outbound HTTP client at — including
`localhost:5432` and the cloud metadata endpoint at `169.254.169.254`. Loopback, link-local, RFC1918
and carrier-grade NAT ranges are all blocked unless an administrator allowed the host under
[Admin → Integrations → Servers on a private network](../features/admin.md#servers-on-a-private-network). On a home LAN that list is what makes Nextcloud, OpenCloud, Immich, Paperless-ngx
and a WebDAV server reachable at all.

**`http://` is refused unless an administrator allowed it for that host.** Self-hosting on a LAN
without TLS is an ordinary situation, so the tick will often be set for a server there — the point is
that sending credentials in plaintext is a decision about one server rather than a silent default for
all of them.

**A file above the attachment ceiling cannot be attached from Immich, Google Photos, Paperless-ngx or
WebDAV at all.** WebDAV has no public links in the first place. The photo libraries cannot mint a public URL for a single item without creating a shared
album; Paperless can share a document, but only through a permissioned feature with its own expiry,
and publishing a filed document is a heavier side effect than attaching a file should have. So there
is no link fallback on any of the four: over 150 MB, the answer is no.

**OpenCloud refuses public links without a password unless its administrator allows them.** That is
its default, and plMail does not invent a password the recipient would never see, so a file above
the attachment ceiling can only be attached from OpenCloud once the administrator sets
`OC_SHARING_PUBLIC_SHARE_MUST_HAVE_PASSWORD=false`. Until then the picker says so.

**OpenCloud has to accept app tokens.** Depending on the version, the administrator has to add
`auth-app` to `OC_ADD_RUN_SERVICES` and set `PROXY_ENABLE_APP_AUTH=true`; without that every token
reads as a wrong password.

**Saving to Paperless-ngx reports the handover, not the filed document.** The upload endpoint is
asynchronous: it hands the file to the Paperless consumer and answers with a task id, and the
document appears seconds later once the consumer has ingested it — or never, if Paperless rejects it
as a duplicate. plMail says the save succeeded when Paperless accepted the file, which is the last
moment it knows anything. Check Paperless itself if a document does not turn up.

**A newly registered Google Photos application usually cannot browse an existing library.** Google
restricted the Photos read scopes in March 2025; a new app is generally granted only
`appcreateddata`, which sees nothing but media plMail itself uploaded. Saving attachments into
Photos works regardless — browsing may show an empty library until the read scope is approved.

**Google Drive asks for the full `drive` scope, and that needs Google's verification.** The narrower
`drive.file` only ever sees files the application itself created or the user picked through Google's
own client-side picker, so a server-rendered browser would show an empty Drive — and a share link
needs write access to the file being shared.

**Pinning a server address retroactively overrides existing connections.** When an administrator
pins one, connections made before the pin stop using their own address; a stale row cannot keep
reaching somewhere else.

**A connection is re-checked when a filter uses it, not trusted from the stored rule.** A service
disconnected, paused or no longer capable of uploading makes the filter's save action a no-op with
a warning in the log, rather than an error the user sees.
