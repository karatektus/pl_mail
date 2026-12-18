# Behind a reverse proxy

Anything reachable from outside your own network wants a real certificate in front of it, and
plMail is written on the assumption that terminating TLS elsewhere is the normal deployment. Three
settings decide whether that works: `APP_PUBLIC_URL`, `TRUSTED_PROXIES` and `MERCURE_PUBLIC_URL`.
Each of them fails quietly when it is wrong, which is the reason for this page.

Defaults and precedence for everything named here are in the
[configuration reference](configuration.md).

## The shape of it

Your proxy holds the certificate and forwards to the `php` container over plain HTTP:

```yaml
services:
  php:
    environment:
      SERVER_NAME: ":80"        # FrankenPHP serves plain HTTP; no certificate here
```

`SERVER_NAME` defaults to `localhost, :443, php:80`, and Caddy inside the container decides from that name
whether to terminate TLS itself. `:80` tells it not to. Publish only the HTTP port then — `HTTP_PORT`
maps the host port to container port 80 — and let the proxy reach it. The TrueNAS app does exactly
this.

The other half is telling the app who it is:

```
APP_PUBLIC_URL=https://mail.example.com
TRUSTED_PROXIES=127.0.0.1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16
MERCURE_PUBLIC_URL=https://mail.example.com/.well-known/mercure
```

**The failure mode is leaving `SERVER_NAME` at its default behind a proxy.** Caddy then
answers the proxy's plain-HTTP request with a redirect to HTTPS, and the browser goes round in a loop.

## `APP_PUBLIC_URL`

The address plMail is reached at from outside. It is not a cosmetic setting: it is what Google and
Microsoft are told to call back to.

It has no default and cannot be inferred at the moment it is needed, because the process that
registers a push subscription is a long-running worker or a scheduled console command — neither has
a request to read a hostname from. So the setup screen asks for it and writes it into
`var/secrets/generated.env`, the one place a running container can write that every other service
reads. Anything supplied through the environment wins over that stored value.

It is resolved **per call** rather than injected once, which is what lets a worker that booted
before setup see the address an administrator saved afterwards. Saving it also signals every worker
to restart so they pick it up immediately instead of at their next hourly recycle.

Two hard requirements come from the providers, checked locally before a registration is attempted
so that the log says which setting is missing rather than repeating a remote validation error:

- it must start with `https://`
- its host must not be `localhost`, `127.0.0.1` or `::1`

Fail either and calendar push and Microsoft Graph mail push do not register. **That is not an
error condition** — an install with no publicly reachable address simply polls instead, and polling
is unchanged by any of it: `app:mail:sync` syncs each account at its own interval (15 minutes unless
changed on the account's row) and `app:calendar:sync --stale`
every 15 minutes offset off the quarter hour. Push only makes mail and calendar changes arrive
first rather than late.

**The failure mode is a public URL with a trailing path or a trailing slash.** It is trimmed of a
trailing `/` when stored, and webhook URLs are built by appending a generated route path to it — so
anything else in it ends up in the middle of a callback address the provider will happily register
and never successfully call.

## `TRUSTED_PROXIES`

Symfony trusts `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host` and `X-Forwarded-Port`,
but only from the addresses listed here. The committed default covers loopback and the three RFC1918
ranges, which is right for a proxy on the same Docker network or the same LAN.

Get it wrong in the narrow direction — the proxy's address is not in the list — and Symfony
believes it is serving plain HTTP to whatever address the proxy connects from. Four things follow,
and none of them announces itself:

- **OAuth stops working.** The redirect URI handed to Google and Microsoft is generated as an
  absolute URL from the current request, so it comes out as `http://…/oauth/google/callback` and
  does not match what you registered. The provider refuses with a redirect-URI mismatch.
- **Login throttling counts everyone as one client.** The firewall limits five attempts per
  15 minutes, keyed on the credentials being tried and the client address; with every request
  appearing to come from the proxy, one person guessing passwords consumes an allowance the whole
  install shares.
- **Cookies lose their `secure` flag.** Remember-me is configured `secure: auto`, meaning "secure
  when the request is", and the Mercure subscriber cookie is minted from the request the same way.
  Over a connection Symfony believes is plain HTTP, neither is marked secure.
- **Generated absolute URLs are wrong**, including the share and booking links shown in
  Settings → Sharing, which are built with `ABSOLUTE_URL` from the request.

Get it wrong in the wide direction — trusting everything — and a client can forge `X-Forwarded-For`
and present itself as any address it likes, which defeats the per-address rate limits and puts a
chosen value into your logs.

**The committed default is on the wide side of that, deliberately.** It trusts every private
address, because the proxy's own address cannot be known in advance and leaving it out breaks the
four things above. The price is that any other machine on your LAN, or any other container on the
Docker network, that can reach plMail *without* going through the proxy is believed when it sends
`X-Forwarded-For`. It can then pose as a new address for every request and step around the limits
that count per address: the 25-per-15-minutes cap on login attempts from one address, and the cap
on the public booking page. The limit of 20 attempts per **account** does not look at the address
and still holds, so one account cannot be guessed at faster this way.

Once the proxy works, narrow it to the proxy alone:

```dotenv
# the proxy's address, or the subnet of the Docker network it shares with plMail
TRUSTED_PROXIES=127.0.0.1,172.20.0.0/16
```

`docker network inspect <network> --format '{{(index .IPAM.Config 0).Subnet}}'` prints the subnet
of a Docker network. If plMail's port is published only to the proxy and not to the LAN, the wide
default costs nothing — there is nobody else to believe.

**The failure mode is diagnosing this as an OAuth problem.** A redirect-URI mismatch names the URI,
and the `http://` in it is the entire clue.

## Mercure's public URL

The hub is proxied on the app's own origin: `frankenphp/Caddyfile` routes `/.well-known/mercure*`
to `mercure`, the worker container, which runs the hub and answers to that name. The browser reaches
the hub same-origin, the subscriber cookie is a
first-party cookie, and no CORS configuration exists anywhere.

Two variables, and they point in opposite directions:

- `MERCURE_URL` is where the **app** publishes, inside the Docker network:
  `http://mercure/.well-known/mercure`. It rarely changes.
- `MERCURE_PUBLIC_URL` is where the **browser** subscribes. It must be your public address plus
  `/.well-known/mercure`.

`config/bootstrap_generated_secrets.php` derives the second from `APP_PUBLIC_URL` so there is one
less thing to fill in. It does so when `MERCURE_PUBLIC_URL` is unset, empty, or still
`https://localhost/.well-known/mercure`, the value the stock `compose.yaml` sets on every install.
Any other value is yours and is left alone. So a proxied install needs `APP_PUBLIC_URL` and nothing
more — from the environment as above, or from the setup screen.

The scheme matters as well as the host: Symfony derives the subscriber cookie's `secure` flag from
this URL, so an `https` value on a plain-HTTP install mints a cookie the browser will not send back.

If your hub genuinely lives on another domain, the subscriber cookie cannot be issued at all —
`MercureCookieSubscriber` logs that once at info and the page still renders. Live updates are simply
unavailable, which is the honest outcome rather than a 500.

**The failure mode is an app that works perfectly except that nothing ever updates on its own.** No
error is shown, because the page rendered fine; the stream just never opens. The topbar's
connection indicator is where this becomes visible.

## Proxy configuration itself

Caddy sets the forwarded headers automatically:

```caddy
mail.example.com {
	reverse_proxy plmail:80
}
```

nginx needs them spelled out, and needs one more thing — plMail serves **two** long-lived streaming
responses, and a proxy that buffers or times out will break both. The Mercure stream is Server-Sent
Events and a buffering proxy holds the events instead of passing them through. The assistant's
streaming endpoints are worse served by the default read timeout: a thread summary sends nothing at
all while the model reads the conversation, and on a long thread that silence is minutes.

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Host $host;
    proxy_set_header X-Forwarded-Port $server_port;
    # Attachments: PHP takes up to 160M, nginx 1m unless told.
    client_max_body_size 160m;
}

location /.well-known/mercure {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_buffering off;
    proxy_read_timeout 24h;
}

# The assistant streams its answers a token at a time, and says nothing at all
# while the model is reading. nginx's default read timeout is 60 seconds, which
# is shorter than a summary of a long conversation legitimately takes.
location ~ ^/mail/(thread/\d+/summary|compose-assist) {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_buffering off;
    proxy_read_timeout 20m;
}
```

**The failure mode is a summary that fails after a wait, with nothing in the log to say why.** The
proxy closes the connection during the silence; plMail notices only that the reader has gone, which
is indistinguishable from somebody navigating away. It shows as *"The summary could not be written"*
on the card and a **cancelled** call in the assistant's performance panel. Since 0.2, the server log
carries `Thread summary abandoned before it finished` with the elapsed seconds — and a connection
that dies at the same round number every time is a proxy timeout rather than a reader.

plMail sends `X-Accel-Buffering: no` on these responses, which nginx and several hosted proxies
honour and Caddy ignores because Caddy does not buffer in the first place. It does not help with a
read timeout, which is why the block above is still needed.

Attachments go through the same path, so a proxy body-size limit has to clear what PHP itself
accepts: `upload_max_filesize` is `151M` and `post_max_size` is `160M` in the image. nginx's
`client_max_body_size` defaults to `1m`; set it to `160m` or more.

**The failure mode is a proxy body limit smaller than PHP's.** The upload is refused before Symfony
sees it, so the message the user gets comes from the proxy and says nothing about attachments.

## Webhooks that must reach you

If push is the point of putting plMail behind a proxy, these are the paths that have to arrive:

| Path | Who calls it | How it proves itself |
|---|---|---|
| `POST /gmail/push` | Google Cloud Pub/Sub | `?token=` matching `GMAIL_PUBSUB_VERIFICATION_TOKEN`, compared with `hash_equals`; **no token configured means everything is refused** |
| `POST /webhook/graph/notify` | Microsoft Graph, mail | `clientState` minted per subscription |
| `POST /webhook/graph/lifecycle` | Microsoft Graph | as above |
| `POST /webhook/graph/calendar` | Microsoft Graph, calendar events | as above |
| `POST /webhook/google/calendar` | Google Calendar watch channel | channel token in `X-Goog-Channel-Token` |

All five are `PUBLIC_ACCESS` in the firewall, because the caller is a provider holding no session.
Their addresses are built from `APP_PUBLIC_URL`, never from the incoming request — see
[Google](../providers/google.md) and [Microsoft](../providers/microsoft.md) for the console side,
and the [security model](../internals/security-model.md) for what each token is doing.

Google additionally will not deliver calendar notifications to an **unverified domain**: the
callback host has to be verified in the Cloud project that owns the OAuth client. Until then every
`events.watch` is refused, which is at least visible as a warning in the log at registration time.

**The failure mode is a proxy that only forwards `GET`.** Every one of these is a `POST`, and a
rule written for a read-only site drops them with a status the provider treats as a delivery
failure and retries with backoff.

## Behind an SSO gateway

A gateway such as Pangolin, Authentik's proxy outpost or Authelia puts a login of its own in front
of everything it guards: a request without its cookie is redirected to its sign-in page. That is
right for the web interface and wrong for everything that is not a browser. The Android app, a
CalDAV client and Google's push service cannot sign in to a gateway, so with the whole host behind
it they only ever receive the gateway's login page. The app says so when it gets one instead of
plMail ([pl_mail_android#94](https://github.com/karatektus/pl_mail_android/issues/94)).

Keep the gateway in front of the web interface and let these paths through it. Each already carries
a credential of its own, checked by plMail, so the gateway would only add a second login that their
callers cannot pass:

| Paths | Who calls them | What proves the caller |
|---|---|---|
| `/.well-known/jmap`, `/jmap/…` | the Android app and other JMAP clients | an app password (`Authorization: Bearer plmail_…` or Basic) — 32 random bytes, not something a person chose; refused with `401` and `application/problem+json` |
| `/device/pair` | the app, redeeming a pairing QR | the code in the QR: random, valid two minutes, burned on first use |
| `/.well-known/caldav`, `/caldav/…` | calendar and contact apps (DAVx⁵, Thunderbird, iOS) | an app password, as above |
| `/gmail/push`, `/webhook/…` | Google, Microsoft and JMAP servers delivering push | the per-subscription tokens in [Webhooks that must reach you](#webhooks-that-must-reach-you) |
| `/share/…`, `/book/…` | whoever holds a shared calendar or booking link | the token in the link |
| `/avatar/…`, `/.well-known/openpgpkey/…` | other mail clients looking up a picture or a key | nothing: public by design, and off until someone opts in |
| `/mail/image-proxy`, `/mail/inline/…` | your own browser, from inside a message | an HMAC signature in the URL; the message body renders in a sandboxed frame that sends no session cookie, so if images inside messages show broken behind the gateway, this row is why |

Only the first three matter for the app. Leave out the rows you do not use: without Gmail or Outlook
there are no webhooks to receive. The last row matters to anybody who reads mail through the gateway
in a browser; the examples below list the app's paths, so add the two image paths to them the same
way.

### Pangolin

On the resource, open **Rules**, switch on **Enable Rules**, and add one rule per path with the
action **Bypass Auth** and the match type **Path**:

```text
/.well-known/jmap
/jmap/*
/device/pair
/.well-known/caldav
/caldav/*
```

A `*` standing alone as a path segment matches any number of segments, none included, so `/jmap/*`
covers `/jmap` and `/jmap/upload/a1`. Rules are tried in ascending order of their priority number
and the first that matches decides, so these must come before any rule that sends requests on to
authentication. A bypassed request reaches plMail with its `Authorization` header as sent.

### Authentik

On the proxy provider, put one regular expression per line into **Unauthenticated Paths**:

```text
^/\.well-known/(jmap|caldav)$
^/jmap(/.*)?$
^/device/pair$
^/caldav(/.*)?$
```

In proxy mode and in forward auth for a single application, the expressions are matched against
the path, as above. In forward auth at **domain level** they are matched against the whole URL, so
each needs the scheme and host in front: `^https://mail\.example\.com/jmap(/.*)?$`. An expression
that does not compile is skipped with only a warning in the outpost's log, which leaves that path
behind the login without anything saying so.

Switch **Intercept header authentication** off. With it on, authentik reads every `Authorization`
header as a credential meant for itself and answers one it cannot use, such as a plMail app
password, with its own `401`. Its documentation does not say whether that also happens on an
unauthenticated path; turning it off is what it recommends for an application that uses the
header itself.

### Authelia

A `bypass` rule above the rule that guards the host; the first rule that matches wins:

```yaml
access_control:
  rules:
    - domain: 'mail.example.com'
      policy: 'bypass'
      resources:
        - '^/\.well-known/(jmap|caldav)$'
        - '^/jmap([/?].*)?$'
        - '^/device/pair$'
        - '^/caldav([/?].*)?$'
    - domain: 'mail.example.com'
      policy: 'two_factor'
```

### Cloudflare Access

Add a second self-hosted application for the same hostname that covers only these paths, with one
policy whose action is **Bypass** and whose rule is **Include → Everyone**. A path is more specific
than the bare hostname, and the more specific one takes precedence, so the application that guards
the web interface stays as it is:

```text
mail.example.com/.well-known/jmap
mail.example.com/jmap
mail.example.com/jmap/*
mail.example.com/device/pair
mail.example.com/.well-known/caldav
mail.example.com/caldav
mail.example.com/caldav/*
mail.example.com/mail/image-proxy
mail.example.com/mail/inline/*
```

Unlike Pangolin's, a trailing `/*` here does not cover the path above it, so `/jmap` and `/jmap/*`
are two entries. A query string is not part of an application path, so `/mail/image-proxy` covers
every signed image URL. Bypass checks no identity and Access does not log these requests; what
proves the caller is plMail's own check from the table above.

If the tunnel checks the Access token itself (`access: required: true` under `originRequest` in
`cloudflared`'s ingress), it refuses a bypassed request as well, because a bypassed request carries
no token: the answer is `403` with an empty body, and in a message every image is missing. Give
these paths an ingress rule of their own, above the one that requires the token:

```yaml
ingress:
  - hostname: mail.example.com
    path: ^/(\.well-known/(jmap|caldav)$|jmap(/.*)?$|device/pair$|caldav(/.*)?$|mail/image-proxy$|mail/inline/\d+$)
    service: http://php:80
  - hostname: mail.example.com
    service: http://php:80
    originRequest:
      access:
        required: true
        teamName: your-team
        audTag:
          - <the AUD tag of the application that guards the web interface>
  - service: http_status:404
```

**The failure mode is a gateway in front of the whole host.** The web interface works, because the
browser carries the gateway's cookie, and everything else fails: the app reports that something
other than plMail answered, calendar apps cannot connect, and push from Google and Microsoft stops
arriving, because they are redirected to a login page instead of reaching plMail.

If what you want is single sign-on for the people rather than a wall in front of the host, plMail
does that itself: see [Single sign-on](../providers/oidc.md).

## Things that bite

**`MERCURE_PUBLIC_URL` is only derived once a public address exists.** With no `APP_PUBLIC_URL` in
the environment and none stored by the setup screen, the stock compose file's
`https://localhost/.well-known/mercure` stays, and live updates work at `https://localhost` and
nowhere else. Admin → Address shows what is stored.

**Push registration failing is not an error state.** Registration is retried hourly by
`app:calendar:push` rather than being tied to the click that connected a calendar, so an install
whose address or domain verification is fixed starts pushing within the hour without anybody
re-subscribing anything.

**`APP_PUBLIC_URL` set in the environment beats the setup screen permanently.** That is the
intended behaviour for a deployment that manages its own configuration — but it also means an
operator who changes the address in the Compose file and expects the setup screen's value to matter
is editing the wrong one, and vice versa.

**The default `TRUSTED_PROXIES` believes your whole private network.** That is what makes a proxy
work out of the box, and it means a machine on the LAN that reaches plMail directly can forge its
address and dodge the per-address rate limits. Narrow it once the proxy is working — see above.

**A wrong `TRUSTED_PROXIES` looks like four unrelated bugs.** OAuth mismatches, everyone sharing a
login-attempt allowance, cookies without `secure`, and share links with the wrong scheme are all one
setting.

**Nothing here changes whether mail arrives.** Polling is the backstop and it is unconditional: 15
minutes for mail, 15 for connected calendars, every minute for snooze wake and reminders. An
install with no public address at all is a supported install; it is just never first to know.
