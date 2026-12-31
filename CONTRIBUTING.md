# Contributing to plMail

Development setup, test suites and console reference. For installing and running plMail, see the
[README](README.md).

## How work gets in

**Issue first, then code.** Every change starts as an issue somebody agreed to, and every pull
request says which one it finishes. Pull requests used to arrive as code with no agreed problem
behind them, and some had to be redone or closed because the problem had been solved another way
in the meantime. An issue costs a paragraph; a rejected pull request costs the work in it.

1. **Open an issue** with the Bug or Feature form. Questions about running plMail go to
   [Discussions](https://github.com/karatektus/pl_mail/discussions). A new issue is labelled
   `needs-triage`.
2. **A maintainer triages it**: `accepted` means it may be worked on, `needs-info` means a question
   is waiting for you, `wontfix` means no, with the reason. Accepted work gets a milestone, or stays
   in the backlog, which is having none.
3. **Say you are taking it**, in a comment, so two people do not build the same thing.
4. **Open a pull request against the current milestone branch**, not `main`, that says `Closes #N`.
   The template lists what review checks; CONTRIBUTING's sections below say how to run each.

**The current milestone branch** is `milestone/` and the name of the open
[milestone](https://github.com/karatektus/pl_mail/milestones): `milestone/v0.5.0` for `v0.5.0`.
Start your branch from it:

```bash
git fetch https://github.com/karatektus/pl_mail.git milestone/v0.5.0 && git switch -c my-change FETCH_HEAD
```

GitHub suggests `main` as the base when you open the pull request, so change it there. If several
milestones are open, use the one your issue is in. A required check, `base-branch`, refuses a pull
request into `main` or into the branch of a closed milestone and names the branch to use. To move
one that is already open, rebase it onto the milestone branch and change the base with **Edit**
beside its title. `main` takes releases, Dependabot, and what a maintainer labels `deployment`,
such as a fix that cannot wait for the milestone.

**A feature needs an `accepted` issue before it is built.** That is where it is agreed whether
plMail wants it, where it lives, and whether it is a setting. A setting that changes how plMail
behaves for everybody starts off. **A bug fix may come straight as a pull request** if its
description says what the bug was; an issue is still welcome. A large feature — a new provider, a
new section of the app — gets a short design in its issue before any code. **One issue per
feature, not per change:** what comes up while a feature is being built on its branch or a
milestone branch — a follow-up, a small addition asked for along the way — goes into the same pull
request without an issue of its own, and the pull request says what else it brings.

**Milestones are releases.** `v0.3.6` is the next patch release and `v0.4.0` the next minor one;
an issue with no milestone is in the backlog. A pull request belongs to the milestone of the issue
it closes. A release is a milestone with nothing left open, closed when it is tagged (see
[Releasing](#releasing)). An issue closes when the pull request that names it is merged, whether
into `main` or into a milestone branch (`milestone/v0.4.0`); GitHub only does the first itself, so
`.github/workflows/close-milestone-issues.yml` does the second.

**Labels**: one type — `bug`, `enhancement`, `documentation`, `chore` — a status from triage, and
one or more `area: …` (mail, calendar, gmail, outlook, imap, mobile, settings, install).
Pull requests get their area labels from the files they touch
(`.github/labeler.yml`), and a required check refuses a pull request that closes no issue —
unless it is labelled `bug`, `chore`, `dependencies` or `deployment`. `deployment` is for what
goes to `main` on purpose: a milestone or release branch (`milestone/v0.4.0`), whose pieces each
closed their own issue on the way in, or an urgent fix. It also passes `base-branch`. Contributors cannot label their own pull requests, so a bug fix without an issue waits
for a maintainer to label it `bug`.

**`main` is protected.** Everything reaches it through a pull request with green checks, the
maintainers' own changes included, and is squash-merged. The production image follows `main`, so
this is what keeps an unreviewed commit off running installs.

## Stack

| Layer | Technology |
|---|---|
| Backend | Symfony 8, Doctrine ORM, PHP 8.4+ |
| Database | PostgreSQL 18 |
| IMAP | plMail's own client (`App\Infrastructure\ImapClient`); MIME parsed by zbateson/mail-mime-parser (`MessageParser`) |
| Gmail | Gmail REST + Batch API, OAuth2 (league/oauth2-client) |
| Microsoft | Microsoft Graph API, OAuth2 |
| Async | Symfony Messenger, Doctrine transport |
| Push | Mercure hub, Gmail Cloud Pub/Sub watch, Graph subscriptions, Web Push (VAPID) |
| Interop | JMAP server (`/jmap`), authenticated with per-user app passwords |
| Frontend | AssetMapper, Tailwind v4, Hotwire Turbo, Stimulus |
| Runtime | FrankenPHP |
| Credentials | libsodium secretbox via the `encrypted_string` Doctrine type |
| Auth | Session login, TOTP two-factor (`scheb/2fa`), database-backed trusted devices |
| Dev tooling | Docker Compose, Adminer |
| Architectures | `linux/amd64` and `linux/arm64` |

## Development setup

The dev stack is `compose.yaml` plus `compose.dev.yaml`, which builds the dev image and mounts the
source:

```bash
docker compose -f compose.yaml -f compose.dev.yaml up --build
```

To skip the `-f` flags, `export COMPOSE_FILE=compose.yaml:compose.dev.yaml` in your shell. Do not put
it in `.env`: compose reads that file for every install, not only yours.

There is nothing else to fill in: dependencies install themselves on first boot, the secrets are
generated on first start (see below), and the one setting with no sensible default — the address
plMail is reached at — is asked for on the setup screen. Open the app and it offers to create the
first administrator; `app:setup` does the same thing from a terminal.

That first boot takes a few minutes. The dev stack bind-mounts the source tree over `/app`, so the
`vendor/` baked into the image is hidden and a fresh clone has none; the entrypoint runs
`composer install` once to fill it, under a lock so the five services sharing the mount cannot race.
Later boots skip it.

Migrations run automatically via the entrypoint. The worker container starts with the stack and
runs everything that is not the web server (`app:work`): the two push listeners, one consumer per
queue, the scheduler and the Mercure hub, each its own process, each restarted when it stops.

`.github/workflows/docker.yml` builds the published image for both `linux/amd64` and `linux/arm64`,
each on a native runner, then merges the two into one manifest. A change to the `Dockerfile` must
therefore hold on both — nothing may assume x86, and any binary fetched during the build has to
resolve an arm64 asset too. ARM is not a niche here: a NAS or a Raspberry Pi is squarely the kind of
machine plMail is meant to run on.

### The second Dockerfile, and the rule it exists to keep

`docker/postgres/Dockerfile` builds PostgreSQL with pgvector. It is not part of the published image
and CI never builds it — an operator who wants it builds it locally through
`compose.pgvector.yaml`, natively on whatever architecture they are on, so the arm64 rule above
applies to it only in the sense that nothing in it may assume x86.

Two rules govern it, and both have already cost somebody a day:

**pgvector is optional and must never become required.** `plmail_embed_distance()` has two bodies —
a plpgsql loop and pgvector's `<=>` — chosen by the migration, in SQL, once. Every test, every
query and every code path has to work with either. If you find yourself writing PHP that branches on
whether the extension exists, the design has gone wrong; see
[docs/internals/ai-assist.md](docs/internals/ai-assist.md).

**Nothing may change libc under an existing data volume.** That is why the image is built `FROM
postgres:${POSTGRES_VERSION}-alpine` instead of pulling `pgvector/pgvector:pg18`, which is Debian.
musl records no collation version, so `datcollversion` is `NULL`, so Postgres's own mismatch check
never fires — the swap was tested, and 48 collation-dependent indexes in plMail's own schema (24 of
them `UNIQUE`; 84 counting the system catalogues) are
walked with the wrong comparator, returning wrong rows with an empty log. Any future change to the
database image is subject to the same rule: same base, or it does not ship.

`OPTFLAGS=""` in that Dockerfile is load-bearing for the same class of reason. pgvector's Makefile
defaults to `-march=native`, which bakes the build machine's instruction set into `vector.so`;
built on a runner with AVX-512 and run on a host without it, the backend takes SIGILL on the first
distance and the connection closes mid-query with nothing in the log.

The unit and browser suites deliberately run against the **stock** image, so the shipped plpgsql
path is what CI exercises. To develop against pgvector instead, add the overlay to the commands in
[docs/install/upgrading.md](docs/install/upgrading.md) § "Turning on pgvector" — and re-run the
suite without it before opening a pull request.

## Tests

Two suites: PHPUnit for unit tests (`tests/`, mirroring `src/`) and Playwright for browser end-to-end
tests (`tests/e2e/`).

Both run against `compose.test.yaml` — a separate compose project with its own Postgres, so they never
touch the dev stack or the database holding your mail. Playwright runs on the host; the repo
ships an `.nvmrc` and CI reads it, so that file is the one place the version is set.

A new route that takes an id, or a new JMAP method, can make `tests/Security/AccessSweep` fail.
It then says the route's parameters are unclassified, or that somebody without access got an
answer. Say what each parameter names, or add the route to the list it belongs on with why. The
lists and the reasons for them are in
[Every way in is swept](docs/internals/security-model.md#every-way-in-is-swept).

Every user a test or dev stack seeds signs in with its own address as password: `e2e@plmail.test`
with `e2e@plmail.test`, the administrator `e2e-admin@plmail.test` with `e2e-admin@plmail.test`.
`app:test:seed-user` falls back to the address when no `--password` is given; keep new fixture users
to the same rule.

To look at a shared mailbox, seed one rather than sharing somebody's "E2E Mailbox": every seeded
user's mailbox carries that name, so a member would see it twice in the sidebar. This gives
`e2e@plmail.test` a team mailbox "Support" (support@plmail.test) with five conversations, shares it
read-only with one user and with Organize and Send as with another, and turns team features on:

```bash
php bin/console app:test:seed-shared-mailbox --email=e2e@plmail.test --member=e2e-w3@plmail.test:read --member=e2e-w2@plmail.test:organize+as
```

```bash
npm ci
```

```bash
npx playwright install chromium
```

```bash
npm run test:unit:docker
```

```bash
npm run test:e2e:docker
```

| Command | Description |
|---|---|
| `npm run test:e2e:docker:ui` | Playwright's watch UI — pick a test, step it, inspect the DOM at each step |
| `npm run test:e2e:docker:headed` | The same run with a visible browser window |
| `npm run test:e2e:docker:trace` | Headless, but recording a trace and a video of every test — `npm run test:e2e:report` to open them |
| `npm run test:env:up` | Start the test stack (migrates, builds assets, seeds the E2E user) |
| `npm run test:env:down` | Stop it, keeping the database volume |
| `npm run test:env:reset` | Stop it and delete its volumes — next run rebuilds from scratch |
| `npm run test:env:logs` | Tail the test app's logs |

Every one of these talks to the compose stack — there is no second way to serve the app any more.
The `:docker:` variants simply bring the stack up first; `test:e2e`, `test:e2e:ui` and
`test:e2e:headed` skip that and expect one to be running already, so `npm run test:env:up` once and
then `npx playwright test` as often as you like is the fast loop. Playwright never starts a server
itself: it used to be able to start a `php -S` behind a router script, and everything that server
needed to behave — its own front controller, its own copy of the environment, its own php.ini, a
restart loop for when it segfaulted — was work spent on a server nobody is ever served by.
Watching a run on WSL needs WSLg (Windows 11) or an X server; without one, use `:trace` and read the
recording after.

Running a second stack — a worktree, or a second port — means overriding two variables together:

```bash
TEST_HTTP_PORT=8006 docker compose -p my_stack -f compose.test.yaml up -d --build --wait app worker-bulk
E2E_BASE_URL=http://127.0.0.1:8006 \
  E2E_COMPOSE="docker compose -p my_stack -f compose.test.yaml" \
  npx playwright test
```

`E2E_COMPOSE` is the one the specs need: seeding goes through `docker compose exec`, and
`mercure.spec.ts` stops the hub container to prove the stream recovers. Without it those commands
address the default project, and `stop` against a project that does not exist reports success.

The stack runs with the sign-in limits off (`TEST_SIGN_IN_LIMITS_OFF` in `compose.test.yaml`):
every spec signs in from one address, so with the limits on a busy shard is refused, and one real
failure turns into a lockout for every spec after it. PHPUnit forces them back on
(`phpunit.dist.xml`), and the limits are tested there, not in the browser suite. A spec about a
sign-in limit would need the stack started with the variable at 0.

`bin/agent-test [path ...]` does the PHPUnit and PHPStan half of that for the checkout it is run
from, then runs both tools on the paths given (the whole suite and project without any). Its stack
is named after the base branch, not the directory — `plmail_milestone-v0_6_0`, from the
`origin/milestone/*` or `origin/main` nearest the checkout's merge-base, or `--base=BRANCH` /
`AGENT_TEST_BASE` — so every worktree on one milestone shares one stack, its image, its database
and its port. One stack per worktree used to pile up by the hundred, because nothing removed them.
Run from another worktree, the stack's source mount is moved there and only the containers that
carry it are recreated. A run holds a lock on its stack, and a second run at the same time takes
slot `-2`, `-3`, … with its own stack and port instead of sharing a database with a running suite.
`bin/agent-test --reset` drops the stack's database volume, `--down` removes the stack, and
`--prune` removes stacks whose base branch is gone from origin, idle extra slots, and the
per-directory stacks of the old naming. None of them touches a stack a run holds.

The specs are TypeScript, and Playwright runs them without checking their types, so a wrong type
in a spec still runs. `npm run typecheck` checks them (and the JavaScript modules a spec imports);
`.github/workflows/typecheck.yml` runs it on every pull request, so run it before pushing a spec.

The test app is served at `http://127.0.0.1:8001` (override with `TEST_HTTP_PORT`). Individual specs
reseed their own fixtures, so tests are independent and re-runnable.

### Against a real JMAP server

The JMAP client's tests run against a fake server built from the RFCs (`tests/Support/Jmap`). One
more, `StalwartRoundTripTest`, runs the client against a real one — imports a seeded message, marks
it read and checks the server has it read, sends a message through submission and finds it in
Sent. It is skipped unless three variables name an account on a JMAP server, such as a
[Stalwart](https://stalw.art/docs/install/docker) container started for the purpose. Use an account
that holds nothing worth keeping: the test writes to it.

```bash
docker compose -f compose.test.yaml run --rm --no-deps --entrypoint docker-php-entrypoint \
  -e JMAP_TEST_SESSION_URL=http://stalwart:8080/.well-known/jmap \
  -e JMAP_TEST_USERNAME=test@example.test -e JMAP_TEST_PASSWORD=secret \
  app sh bin/test-unit.sh --group stalwart
```

For a hosted account whose password is an API token — Fastmail's, with
`JMAP_TEST_SESSION_URL=https://api.fastmail.com/jmap/session` — add `-e JMAP_TEST_TOKEN_AUTH=1`.

The server has to be reachable from the test container by that name — on the same Docker network,
or by an address the container can resolve. The test lets the client reach a private address,
which the app itself refuses unless an administrator allowed the host under Admin → Integrations.

CI runs the same suites the same way — it boots this very stack from `compose.test.yaml` and then
runs the same commands against it, so "works locally, fails in CI" no longer has a serving path to
hide in. See [.github/workflows/e2e.yml](.github/workflows/e2e.yml). It runs **only on a push to a
milestone branch, on a pull request into `main`, on a release tag, or when you start it by hand.**
A pull request into a milestone branch is not run on its own: those are merged one after another,
and the push that lands them runs the suite on the branch where they meet. It is the expensive
workflow in this repository, and running it on every commit spent most of the account's capacity
proving the same thing over and over.

**It is six jobs, not one, and each has a stack of its own.** One builds the image so that the rest
start from a warm layer cache; one runs PHPStan and PHPUnit; four run the browser suite in quarters
through Playwright's `--shard`; and a last one merges their blob reports into the single HTML report
you download. A fifth browser job runs the install-wide specs beside the shards rather than after
them.

That last point is the interesting one, and it is why `--no-deps` appears in the workflow. The
`chromium-exclusive` project declares `dependencies: ["chromium"]`, and that is exactly right for
anybody running the suite locally against ONE stack — those specs write state there is only one of
per installation, so they have to wait for everything else. In CI they have an installation to
themselves, so there is nothing left to collide with and the dependency would only mean running the
whole suite twice.

The cost is stated where it lives: preparation is per job, so six jobs pay for it six times. That is
more machine minutes for less wall-clock, which is the trade sharding always is, and it only pays
because nearly all of that preparation is cache. **A cold cache makes the workflow slower than the
one it replaced** — worth knowing before blaming a shard.

Changing the shard count means changing two numbers in the same `matrix` block, `shard` and
`shardTotal`. They are kept together for that reason: a fifth index without a matching total asks
Playwright for shard 5 of 4, which it refuses.

Every commit on `main` is still verified, because nothing reaches `main` except through a pull
request, and branch protection requires the jobs above to be green on it before it merges. What
is not required is that the pull request is up to date with `main`, so its checks ran against the
`main` it was opened on, or last updated against. Two pull requests that pass apart can still break
together. `workflow_dispatch` on the Actions tab runs the whole workflow on any branch, and the
suites run locally with `npm run test:unit:docker && npm run test:e2e:docker`, which is faster than
waiting for a runner when you are unsure of a change before pushing it.

A tag does not start the E2E workflow: it starts the image build, and nothing would wait for a suite
beside it. Tag the commit the `Release vX.Y.Z` pull request made, whose run tested that tree — see
[Releasing](#releasing) for what a tag sets in motion and what has to be true before one is pushed.

### How the browser suite stays fast

Three things carry almost all of it, and each is easy to undo by accident.

**Assets are compiled, not served through PHP.** `app-init` runs `asset-map:compile`, and the output
lives in the `app_public_assets_test` volume rather than on the host — the same overlay trick as
`app_var_test`, and for the same reason: the dev stack bind-mounts this directory, and a compiled
`public/assets/` there would be served stale after every source edit. Without the compile, Caddy's
`try_files {path} index.php` sends every asset request into a full Symfony kernel boot. `/login`
alone pulls 54 module preloads plus 2 stylesheets, measured at ~35ms each against ~1.6ms for a real
static file, and Playwright hands every test a cold cache. That one change took the suite from 255s
to 138s.

After changing anything under `assets/`, re-run it:

```
docker compose -f compose.test.yaml exec -T app php bin/console asset-map:compile
```

For a change to a **stylesheet**, build Tailwind first — `assets/styles/app.css` is an input, not the
file that gets served, and `asset-map:compile` will happily copy a stale
`var/tailwind/app.built.css` forward:

```
docker compose -f compose.test.yaml exec -T app php bin/console tailwind:build
```

The failure mode is worth knowing, because it does not look like a stale asset: the browser gets a
perfectly valid stylesheet in which your new rule simply does not exist, so the symptom is "my CSS
has no effect" and the next hour goes on specificity and cascade layers.

**Every worker owns its own user.** `tests/e2e/support/config.ts` derives `e2e-w{N}@plmail.test` from
Playwright's `TEST_PARALLEL_INDEX`, and the `app:test:*` commands take a matching `--email`
(`App\Command\Test\TargetsTestUser`). Passing it is not optional in a spec that asserts on the
*absence* of something: `calendar-sharing.spec.ts` seeds through `app:test:seed-share-event
--email=…`, and without the option the event lands on a different user, the shared page comes back
empty, and every "must not contain" assertion passes for entirely the wrong reason. This is what makes `workers > 1` safe: `seed-mail` deletes every
thread on the account it seeds, which is fine per-user and catastrophic shared. Signing in is a
worker-scoped fixture in `tests/e2e/support/test.ts`, which is why specs import `test` from there and
not from `@playwright/test`.

`fullyParallel` is deliberately **false**. Files run in parallel, tests inside a file run in order —
which is what lets the integration describes and the two-factor spec keep depending on their own
ordering without declaring anything.

**`integrations.spec.ts` runs alone, last.** `IntegrationProviderConfig` and `MailProviderConfig` are
unique on `provider` with no user column, so that state is install-wide and no amount of per-worker
users isolates it. It has its own `chromium-exclusive` project with `dependencies` on the main one —
which is the rule for one stack. In CI that project gets a stack to itself and runs concurrently
with the shards; see the note on `--no-deps` above.

Two smaller things: `video` is off (the trace is the useful artifact and costs nothing on a passing
run), and nothing waits for a TOTP window to roll over — otphp accepts a code minted in window `W`
for any submission in `[30W-15, 30W+45)`, so the wait was superstition.

## Releasing

**A `vX.Y.Z` tag is the release, and nothing after it asks again.** Pushing one publishes the image
as `X.Y.Z`, `X.Y` and `latest`, and from there it travels without anybody here doing anything:

1. Every install on `latest` gets it on its next pull.
2. Renovate in [truenas/apps](https://github.com/truenas/apps) sees the new tag — it runs daily at
   12:00 UTC and is also started by hand — rewrites the tag and digest in
   `ix-dev/community/plmail/ix_values.yaml`, sets `app_version` and bumps the catalogue `version` by
   a patch.
3. That lands in the shared "Update updates-patch-minor" pull request, which a TrueNAS maintainer
   merges, usually within hours. A major version gets a pull request of its own.
4. The merge publishes the catalogue, and TrueNAS offers the update to everyone who installed plMail
   from **Apps → Discover**.

The tag also publishes a GitHub Release, once the image is up: the `release` job in `docker.yml`
cuts the version's section out of `CHANGELOG.md` with `bin/release-notes.sh` and makes it the
release's notes. Nothing is attached; it is the page `releases.atom` and **Watch → Releases**
follow. The job reads the CHANGELOG of the tagged commit, so the `## vX.Y.Z — date` heading has to
be in that commit and spelled as the tag is, or the job fails with the image already out.
Re-running it reads the same commit and fails again; fix the heading on `main` and publish the
release from there by hand:

```bash
bin/release-notes.sh vX.Y.Z > notes.md && gh release create vX.Y.Z --verify-tag --title vX.Y.Z --notes-file notes.md
```

So a tag reaches other people's NAS boxes within about a day, with migrations that run on boot, and
**it cannot be taken back**: there is no cool-down in that Renovate configuration and no way to
unpublish a catalogue version. A bad release is repaired by tagging the next one.

That makes the tag the only gate there is, and two things have to be true before it is pushed:

- **The suites are green on the exact commit being tagged.** The `Release vX.Y.Z` pull request
  described below is that run: it cannot merge until the E2E workflow is green on it, and the
  commit it makes on `main` is the one that is tagged. There is no need to start the workflow by
  hand before it. If anything else merged into `main` after its checks ran, press **Update branch**
  and let them run again, because the protection does not ask for that by itself. A tag starts no
  run of its own.
- **That commit has been installed and used on a real installation.** A push to `main` publishes
  `main` and `sha-<commit>` without touching `latest` or the catalogue, which is what those tags are
  for: pull one onto the production install, let the migrations run against real data, and read
  mail with it. The suites start from an empty database every time; an upgrade never does.

Then, and in this order: write the release's section in a pull request titled `Release vX.Y.Z`
— `main` is protected, so the release commit goes through one like everything else — merge it, tag
the commit it made on `main` and push the tag. The section is written by

```bash
bin/changelog-release.sh vX.Y.Z
```

which puts the entries waiting in `changelog.d/` (highlights first) and whatever is still under
`## Unreleased` under a new `## vX.Y.Z — date` heading, dated today unless a second argument says
otherwise, and deletes the fragments. It refuses a version that already has a section, and a
release with nothing in it. The release commit changes the changelog and `changelog.d/` and nothing
else, so what was tested is what is tagged — except for the highlight pictures that release pushes
past their ten releases, which it deletes (see [Release notes](#release-notes)). Then close the
milestone of that name, moving anything still open in it to the next one (see
[How work gets in](#how-work-gets-in)).

Things that steer what the catalogue receives:

- **No tag, no update.** `main` and `sha-…` are not versions and Renovate ignores them.
- **Two tags before Renovate's next run ship as one update**, the newer one. Nobody on TrueNAS ever
  sees the first.
- **A tag of any other shape is not picked up** — `v0.3.0-rc.1` publishes an image but is not a
  successor to `0.2.58` as far as Renovate is concerned. It does move `latest`, because
  `docker.yml` moves `latest` on anything starting with `v`, so it is not a private tag.

**Renovate moves the image and nothing else.** The catalogue app has a template and an install form
of its own (`templates/docker-compose.yaml`, `questions.yaml`), and a release that needs either
changed — a new required variable, a container added or renamed, a different user — arrives on
TrueNAS as the new image inside the old template. Either keep the image working under the old
template, which is the better answer and the reason `0.2.56` and `0.2.57` exist, or open a pull
request to truenas/apps with the image bump, the template change and a `version` bump in `app.yaml`
together, straight after tagging, and say so on the open Renovate pull request so that one is not
merged first. truenas/apps is the source of that app now; the `pl_mail_truenas` repository is a
working copy to prepare such a change in, and is behind upstream after every release.

## Icons

Every icon is a concept from `assets/icons/catalogue.txt`, written `<i class="sym sym-archive">`
(see DESIGN.md → Iconography). For an icon the catalogue lacks, add a line naming the concept and
its [Material Symbols](https://fonts.google.com/icons) glyph, then run:

```bash
bin/build-icons
```

It fetches a font with only the catalogue's glyphs into `assets/icons/symbols.woff2` and writes
`assets/styles/symbols.css`; commit both. It needs curl and a network, and runs only at your desk:
an install never asks Google for anything.

### Things that bite

- **`hidden` on the `<i>` does nothing.** `.sym` is unlayered, as Font Awesome was, so its
  `display` beats every Tailwind utility on the same element. Put the showing and hiding on a
  wrapper `<span>`.
- **A concept that is not in the catalogue draws nothing**, with no error anywhere.
  `IconsComeFromTheCatalogueTest` catches it, and catches a catalogue edited without running the
  script.
- **Do not reach for a glyph because it looks right.** If the concept exists, use it, even where
  another picture would suit the spot better: one action drawn two ways is what #1344 undid.

## README screenshots

`tests/e2e/screenshots.spec.ts` regenerates the images in `docs/screenshots/`. It asserts nothing and
is not part of the regression suite — run it deliberately, against the E2E stack:

```bash
npm run test:e2e:screenshots -- --project=chromium --workers=1
```

It seeds the demo mailbox onto two users of its own, `e2e-demo-w0@plmail.test` and
`e2e-demo-admin-w0@plmail.test`, and never onto the users the regression suite signs in as:
`app:test:seed-demo` replaces a user's calendar, contacts and labels, and refuses anyone who
already owns a mailbox.

Never point it at a stack holding real mail.

## Release notes

`CHANGELOG.md` is not only for people reading GitHub: every installation reads it from its own image
and shows it in **What's new** after an update (see
[What everyone sees after an update](docs/install/upgrading.md#what-everyone-sees-after-an-update)).
So an entry is written for the person using plMail.

**A pull request adds its entry as a file of its own in `changelog.d/`**, named after the issue
(`266-jmap-read-state.md`), not as a paragraph in `CHANGELOG.md`. Every pull request used to add
its paragraph under `## Unreleased`, at the same place in the same file, so the second of any two
conflicted with the first as soon as that one merged — and fixing the conflict is a push that
re-runs the whole suite, once per pull request in a batch. The release pull request collects the
files (see [Releasing](#releasing)). [`changelog.d/README.md`](changelog.d/README.md) has the
details; the one rule that differs from writing in `CHANGELOG.md` is that a fragment has no
headings, since the files are put one after the other. `### Before you upgrade` is still written
under `## Unreleased` in `CHANGELOG.md`, and so are entries from pull requests that predate this.

Three conventions decide how an entry is shown:

- **An entry is a paragraph that opens with a bold sentence.** The bold part is its headline in the
  dialog; the rest, until the next bold paragraph, is what opens under it.
- **`**Migration:**` and `### Before you upgrade` are for administrators.** They are shown in a box
  only administrators see, so say there what the server needs and leave it out of the rest.
- **A highlight is marked by a comment on the line above the entry**, which GitHub does not render:

  ```markdown
  <!-- highlight screenshot=pull-to-sync -->
  **Pull the mail list down to sync it, on a phone.** …
  ```

  `<!-- highlight -->` alone makes a highlight without a picture. With `screenshot=`, the dialog
  shows `public/whats-new/pull-to-sync.png` beside it, and `ChangelogReaderTest` fails until that
  file exists. Take it with a test of the same name in `tests/e2e/whats-new-screenshots.spec.ts`,
  run like the README's pictures:

  ```bash
  npm run test:e2e:screenshots -- --project=chromium --workers=1
  ```

  Named by feature, not by release, because the pull request that adds a feature does not know which
  release it will ship in. Mark a handful per release; a dialog where everything is a highlight has
  none.
- **A picture is kept for its release and the ten after it.** Every file in `public/whats-new/` ships
  in every image, so they do not stay for good: the `Release vX.Y.Z` pull request that pushes a
  release more than ten back deletes its pictures and turns their markers into plain
  `<!-- highlight -->`, so the entries stay highlights without the picture. `ChangelogReaderTest`
  fails until that is done, and also fails on a file in `public/whats-new/` that no highlight names.

## Secrets and the encryption key

plMail generates its own secrets on first start rather than shipping working ones, and one of them
is load-bearing enough to be worth understanding before you touch this area.

### Where they come from

`frankenphp/generate-secrets.sh` mints anything not already supplied, into a single file on a volume
**every** service mounts:

```
var/secrets/generated.env
```

It runs twice over: as the `secrets-init` compose service, before anything else starts — Postgres and
Mercure read their secrets at container-create time and cannot wait for the app — and again from the
app entrypoint, so a stack assembled without that service still comes up. Generation is idempotent
and takes a `flock`, so four containers starting at once mint each value once between them.

`APP_STORAGE_DIR` decides where blobs live relative to the project root — attachments, raw messages,
uploads and avatars all sit under it, and `var` by default. It exists so a deployment can put the
whole lot on one mount: the TrueNAS app sets it to one data directory and binds a single host path
there, which is why it has one path to fill in rather than five. Attachment paths
are stored relative to the project root, so changing it on an install with mail in it orphans what
is already there.

`config/bootstrap_generated_secrets.php`, loaded through composer's `autoload.files`, makes those
values visible to PHP started any other way — `docker compose exec … bin/console` bypasses the
entrypoint entirely.

**Anything you set explicitly wins.** Nothing is ever generated over the top of a supplied value.

> `docker compose` reads the project's `.env` to resolve `${VAR}`, so a value put there becomes a
> real environment variable in every container and switches off generation for it. That is why
> `APP_SECRET`, `APP_ENCRYPTION_KEY`, `DATABASE_URL` and `MERCURE_JWT_SECRET` are blank in the
> committed `.env`, with a banner saying so. Putting a working secret back defeats the whole
> arrangement.

### Why APP_ENCRYPTION_KEY is different

It is the libsodium key behind the `encrypted_string` Doctrine type: every mailbox password and
OAuth refresh token in the database. Two things follow, and both have bitten:

**Every service must hold the same one.** They run the same image with no shared `var/`, so the key
lives on the `app_secrets` volume and each service mounts it. A service missing that mount mints its
own and quietly stops being able to read what the others wrote. `App\Infrastructure\Setup\EncryptionKeyProbe`
runs at container start and refuses to boot the server rather than write data half the fleet cannot
read.

**It cannot be rotated underneath a running stack.** The other services keep the old key in process
memory until they restart, so for a while half of them cannot read what the other half writes. This
is why `app:reset --full` leaves the secrets alone by default and `--rotate-secrets` is a separate,
loudly warned flag that requires restarting everything immediately afterwards.

`POSTGRES_PASSWORD` is never rotated by the reset at all: Postgres was initialised with it and keeps
its own copy, so a new one locks the app out of the database it just reset. Changing that means
wiping the database volume.

### When the keys disagree

The symptom is a decrypt failure — a worker logging
`Could not decrypt encrypted_string column`, or the server refusing to start with the probe's
message. Recovering the data means putting the original key back; there is no other way.

If the unreadable data is expendable, clear it. The probe is deliberately **fatal only when starting
the server** — a console invocation warns and continues, because refusing it would block the very
command that repairs the situation:

```bash
docker compose run --rm --entrypoint docker-php-entrypoint php php bin/console app:reset --full
```

Then `docker compose down && docker compose up -d`, so every service comes up on the one key in the
file, and create the first administrator again.

## Two-factor authentication

TOTP, through `scheb/2fa`, on the `main` firewall only. Opt-in per user, from Settings → Security or
the step the setup wizard offers.

`/jmap` is deliberately not covered. It authenticates third-party mail clients with app passwords,
which exist precisely because an IMAP or JMAP client cannot present a six-digit code; the way to
withdraw access there is the app password list, not this.

### Why "remember this device" is a table

scheb ships a trusted-device feature already, and plMail replaces its manager
(`App\Security\TwoFactor\DatabaseTrustedDeviceManager`, wired through `trusted_device.manager` in
`config/packages/scheb_2fa.yaml`). The stock one puts the whole grant in the cookie: a JWT holding a
username and a version, signed with `APP_SECRET`. That is stateless and fast, and it **cannot be
taken back** — a stolen cookie stays valid for its full lifetime, and the only revocation on offer is
bumping the version, which drops every device the user owns at once.

Here the cookie is an opaque 32-byte secret and the grant is a row in `trusted_device`, so the
settings page can list what is trusted and revoking one takes effect on that device's very next
request. The cost is one indexed lookup per request on a 2FA-enabled account.

Only a SHA-256 of the cookie secret is stored, on the same reasoning as `ApiToken`: CSPRNG output has
nothing to brute-force, and a digest can be matched by an indexed equality test instead of scanning
every row. The TOTP secret itself goes through the `encrypted_string` type, like every mailbox
password.

### Things that bite

**The TOTP parameters are not yours to tune.** Google Authenticator ignores the `algorithm` and
`digits` parameters in the `otpauth://` URI and assumes SHA-1 and 6 digits regardless. `User` hard-codes
those, and `TwoFactorEnrolmentTest` generates real codes with otphp to prove the configuration written
into the QR and the one validated against have not drifted apart. Get that wrong and enrolment scans
cleanly, then rejects every code, with nothing on either side saying why.

**`leeway` must stay below the 30-second period.** otphp throws
`The leeway must be lower than the TOTP period` for anything `>= 30` — not a narrower window, an
exception on *every* verification. It is 15.

**Adding an onboarding step needs `OnboardingController::STEP_PATTERN` updating.** A route requirement
is an attribute argument, so it cannot be derived from the enum. A missing case does not just 404: the
progress rail generates a URL for every applicable step, so one omission takes down every page of the
wizard. `OnboardingStepCoverageTest` checks both that and the handler.

**Programmatic login must name its authenticator.** The `main` firewall has two now, and
`Security::login()` refuses to guess — see `InstallController`.

### Getting back in

Losing the phone and the recovery codes is recoverable, because plMail runs on hardware its user owns:

```bash
docker compose exec php php bin/console app:user:2fa-disable you@example.com
```

This is not exposed to administrators through the web UI on purpose. An admin who could strip another
user's second factor from a browser would be a second way into every mailbox on the install, reachable
with nothing but a stolen admin session.

## Health

`GET /healthz` — unauthenticated, because Docker healthchecks and uptime
monitors hold no session. It reports whether the database is reachable, whether
the queue is draining, and whether every process that has ever reported a
heartbeat is still beating.

503 only when the database is down, since that is the one failure where serving
is impossible. A backed-up queue stays 200 on purpose: mail is late, not gone,
and restarting the container would not help.

It answers with verdicts and nothing else — no counts, no addresses, no
version. Anyone who can reach the port can read it, so it must never become a
place to learn about the instance; `/admin` is where the numbers live, behind
`ROLE_ADMIN`. `HealthTest` asserts that shape, so an addition that leaks
something fails the suite.

The image's `HEALTHCHECK` points here. It used to probe Caddy's metrics port,
which answers as soon as the web server is listening — well before PHP can
reach the database — so a stack with an unreachable database reported itself
healthy and `depends_on: service_healthy` waited for nothing. The worker
services have no HTTP server and disable the healthcheck; their liveness
reaches this endpoint through heartbeats instead.

## Calendar push

Google and Microsoft calendars can arrive by push rather than waiting for the
fifteen-minute sweep. Both notifications are content-free — they say "something
in this calendar changed" and nothing about what — so a webhook does exactly one
thing, dispatch `SyncCalendarMessage` for the calendar it names, and every
decision stays in the sync engine.

| | Google Calendar | Microsoft Graph |
|---|---|---|
| Mechanism | `events.watch` channel, a plain webhook | `/subscriptions` over `me/calendars/{id}/events` |
| Endpoint | `POST /webhook/google/calendar` | `POST /webhook/graph/calendar` |
| Proof | channel token in `X-Goog-Channel-Token` | `clientState` in the body |
| Lifetime | a week, whatever Google grants | just under three days |
| Renewal | re-register, then stop the old channel | `PATCH` the expiry |
| Teardown | `channels/stop` with (id, resourceId) | `DELETE /subscriptions/{id}` |

**Push is never load-bearing.** A self-hosted install may have no publicly
reachable HTTPS address at all, and registration failing means "stay on
polling", not "error" — `app:calendar:sync --stale` runs every fifteen minutes
regardless and is unchanged by any of this.

### Things that bite

**Google will not deliver to an unverified domain.** The callback host has to be
verified in the Cloud project that owns the OAuth client: verify it in Search
Console, then add it under Domain verification in the Cloud console. Until then
every `events.watch` is refused, which is at least visible — it is a warning in
the log at registration rather than a channel that silently never delivers.
Microsoft has no equivalent requirement. This is also why none of the
`GMAIL_PUBSUB_*` configuration applies here: calendar push is a plain webhook,
not the Pub/Sub path Gmail push takes, and an install with no Pub/Sub at all can
have calendar push.

**Two things register a channel, and both are needed.** Ticking a calendar to
mirror it dispatches a `RegisterCalendarPushMessage`, so a calendar connected at
ten past does not wait fifty minutes for its first channel. `app:calendar:push`,
which the scheduler runs hourly, is the retry rather than the only way in:
registration fails for deployment reasons that have nothing to do with the click
— no public HTTPS address yet, a Cloud project whose domain verification is
pending — and a subscribe that failed for one of those must not leave the
calendar polling for ever. Driven from the sweep as well, the same install
starts pushing within the hour of the address or the verification being fixed.

**The first Google notification after registering is a `sync` handshake** and
means only "the channel is open". Acting on it would put a full calendar read in
the queue for every registration and every renewal in the install.

**`APP_PUBLIC_URL` is the address both providers call back to**, and it is read
per call rather than injected, because the workers that register channels are
long-running and the address is usually saved from the setup screen after they
booted.

## Calendar alerts

An alert is stored where RFC 8984 puts it — in the event's own JSCalendar object
under `alerts`, as a map of `{ trigger, action }` — and nowhere else. There is no
column for it and nothing queries one, which is the point: an alert round-trips
to Google, Microsoft Graph and CalDAV because it is kept in the vocabulary all
three convert to, rather than in a plMail-only field the mappers would have to
learn about one at a time.

`app:calendar:alerts` is what fires them, every minute. It reads
`calendar_event_occurrence` — the same rows every calendar view reads — so a
recurring event produces one alert per occurrence for free, and an instance
somebody moved or cancelled is already moved or cancelled in that table. Nothing
in the alert path re-reads `recurrenceOverrides`, deliberately: a second reading
of it would be a second opinion about where a meeting is.

| | Where it lives |
|---|---|
| The alerts on an event | `jscalendar.alerts`, keyed by trigger and action |
| Reading and building them | `App\Service\Calendar\Alert\AlertReader` |
| What is due right now | `App\Service\Calendar\Alert\DueAlertReader` |
| Sending it, exactly once | `App\Service\Calendar\Alert\AlertDeliverer` |
| A notification | `PushAlertChannel`, over the existing JMAP Web Push stack |
| A reminder mail | `EmailAlertChannel`, through `MailSenderRegistry` |
| The record that it fired | `calendar_alert_delivery` |

### Things that bite

**An alert fires exactly once because the database says so, not because the code
remembers.** `AlertDeliverer` writes the delivery row *before* it sends
anything, in one `INSERT … ON CONFLICT DO NOTHING`, and whether that insert
happened is the same question as whether this process is the one that sends.
Both obvious alternatives lose: send-then-record leaves a window in which a
killed container re-sends on the next sweep, and read-then-insert lets two
overlapping sweeps both decide to send. The consequence is that a delivery which
*fails* is lost rather than retried — chosen deliberately, because "your meeting
starts in ten minutes" is not true fifteen minutes later.

**Turning this on must not deliver a year of history**, and the thing that stops
it is not the table — that is empty on a fresh install either way. It is
`DueAlertReader::LOOKBACK`: a trigger more than an hour old is not due and never
will be. That is also the bound on how much downtime the sweep can catch up
from. Anything that shortens the prune cutoff in `CalendarAlertsCommand` below
that hour re-introduces double firing.

**The occurrence horizon is the alert horizon.** `RecurrenceMaterialiser` only
writes occurrences within a bounded window around now, so an alert on next
decade's birthday exists and does not fire until the nightly sweep rolls the
horizon far enough forward. `MAX_LEAD` in `DueAlertReader` is the matching bound
at the other end: an alert set more than thirty-one days ahead of an event never
fires, because the alternative is a candidate query with no upper bound scanning
the whole table every minute.

**Removing every alert does not clear the reminders at Google.** Google cannot
distinguish "this event has no reminders" from "this event uses the calendar's
defaults" in a way plMail can round-trip, so `reminders` is written only when
there is at least one local alert. Graph has no such ambiguity — `isReminderOn:
false` is written on every push, so clearing an alert here clears it in Outlook.
Both decisions are argued in the mappers' own docblocks.

**A user with no subscribed device and no mail account is a normal state**, not
an error: the alert is claimed, a warning is logged, and nothing is retried.
Leaving the claim off would mean the same impossible delivery attempted sixty
times an hour for the length of the lookback window.

## Sharing a calendar, and letting people book it

Two features that share one mechanism and one settings section: a **shared link**
shows part of a calendar to somebody with no account, and a **booking page**
lets them take an hour of it. Both are gated by a token in the URL and nothing
else, and both live under Settings → Sharing.

Read `App\Service\Calendar\Sharing\PublicLinkToken` before touching either.

### The token is a credential and is not stored

`calendar_share_link.token_digest` and `booking_page.token_digest` hold a
SHA-256, never the token. The same reasoning `DevicePairingService` gives for
hashing its pairing codes, and it gets stronger here rather than weaker: a
pairing code is dead in two minutes, and a share link is alive until it is
revoked — so a database dump would otherwise be a set of working URLs into
somebody's diary for as long as they left the links up.

**The cost is that the address is shown exactly once, when it is created.** There
is no screen that can show it again, because nothing stored can reconstruct it.
The recovery is "regenerate", which mints a new token and makes the old URL 404 —
which is the right thing to do with a URL that went missing anyway. This is the
first thing somebody will try to "fix"; the second is adding a copy button to
the row, which cannot work.

### What a shared link reveals

Busy/free is the floor and has no checkbox. `ShareDetail` is the set of things a
link adds on top — title, location, description, participants — stored as a
jsonb list and edited freely afterwards, because narrowing a link must not
require re-sending it.

**The redaction is a DTO, not a set of `if`s in a template.** `ShareLinkReader`
returns `SharedOccurrence`, whose fields are already null where the link revealed
nothing, and the public templates never receive a `CalendarEvent` at all. That
is what makes "a busy/free link cannot leak a title" a property of the code
rather than a thing to remember: there is no tooltip, data attribute, JSON
payload or `.ics` that could carry one, because the object being rendered has
not got one. `SharedCalendarLeakTest` asserts it over the whole response body.

**`EventPrivacy` is the ceiling and the checkboxes are the floor.** A meeting
marked `Private` is a plain busy block whatever the link says; one marked
`Secret` does not appear at all, because its existence is the detail. The link is
a decision about an audience and the privacy is a decision about one meeting, so
the narrower wins — otherwise the wider is a way to undo it in bulk.

### How double-booking is stopped

By `uniq_calendar_booking_page_start` and by nothing else. Two people pressing
Book on the same half hour at the same instant both read the slot free, because
both read before either wrote; narrowing that window makes the bug rarer, which
is the worst property a bug of this kind can have. The database is the only
participant that sees both requests.

`BookingService` is written around the refusal rather than around a check: the
event and the booking go in **one flush**, so the constraint's rejection takes
the event with it, and the loser gets `BookingSlotTakenException`. By then
Doctrine has closed the EntityManager, which is why the controller answers with a
**redirect** — a fresh request rebuilds the slot list from what is true now.

### Things that bite

**A slot is a wall clock, not an instant.** `BookingSlotGenerator` builds each
slot from local midnight plus an offset in the owner's zone. The obvious version
— take the previous slot and add the slot length — is wrong twice a year: in
spring two adjacent local times collapse onto one instant and the page offers the
same appointment twice, and in autumn an hour repeats and the day silently gains
or loses slots. Both are covered by `BookingSlotGeneratorTest`, which uses
Europe/Berlin because its transitions are at 02:00 and a 09:00–17:00 fixture
would never touch them.

**A cancelled or moved event frees its slot with nothing to invalidate.**
`BookingAvailabilityReader` asks the occurrence table on every request, so
calling a meeting off brings its hour back on the next page load and dragging one
to Thursday moves the hole with it. There is no cache here on purpose.

**The destination calendar is always checked for busy-ness**, ticked or not —
`BookingPage::calendarsToCheck()` enforces it. A page whose destination was not
in its own busy set would double-book itself on the second request.

**The public POST is rate limited and the GET is not.** The POST creates rows and
sends mail, which is the definition of a spam vector, and the token does not help
because the abuser holds the same URL. The GET is deliberately unbounded: a limit
there would let one stranger take a published page off the internet by refreshing
it. See the essay in `config/packages/rate_limiter.yaml`.

**The public pages have their own layout and it must stay that way.**
`templates/sharing/_layout.html.twig` does not extend the app layout, because
that one renders `csrf_token('ajax')` into a meta tag — which starts a session,
on every fetch of a public URL, forever. There is consequently no CSRF token on
the booking form; `App\Controller\Sharing\BookingController` argues why that is
the right trade.

**A form POST must redirect.** Turbo is on those pages — the layout loads the
application bundle for its stylesheet — and Turbo refuses to render a 200
answered to a form post, leaving the browser sitting on the form it just
submitted. The successful booking redirects to `/book/{token}/booked`. A browser
spec found this; `BookingEndpointTest` is what keeps it found.

**A booked event is `EventSource::Booking`**, not `Manual` and not an
`ExtractionKind`. It is the only kind of event a person outside the install can
cause to appear, which is a question somebody will ask the first time a page is
abused, and a query can only answer it if it was written down at the time. The
booker's own details live on `CalendarBooking` rather than on the event — and
deliberately not as `participants`, because pushing an attendee list to a
provider is how the provider decides to mail a stranger a meeting request.

## Documentation

Four files and a directory, each with one audience, and the split is load-bearing —
`README.md` never explains internals and this file never explains what the product is.

| Where | Audience | Contains |
|---|---|---|
| `README.md` | Someone deciding whether to run it | What it is, what it can do, how to install it |
| `CONTRIBUTING.md` | Someone changing it | Setup, tests, architecture notes, the command reference, the roadmap |
| `CHANGELOG.md` | Someone upgrading | What changed per release, and what it costs them |
| `CODESTYLE.md` | Someone writing in it | The conventions, and why each exists |
| `docs/` | Someone using or operating it | The handbook: every feature, installing on each platform, registering the Google and Microsoft applications, and how the parts work underneath |

`docs/` is published twice, and both are generated on every push to `main`:

| Where | Built by | What it is for |
|---|---|---|
| [The site](https://karatektus.github.io/pl_mail/) | `bin/build-site.php`, `.github/workflows/pages.yml` | A landing page and the handbook, for somebody who has never seen plMail. The landing page **is** `README.md`; the handbook **is** `docs/` |
| [The wiki](https://github.com/karatektus/pl_mail/wiki) | `bin/mirror-wiki.php`, `.github/workflows/wiki.yml` | The same handbook, where somebody already inside GitHub looks for it |

**Both are outputs and neither is a source.** An edit made in the wiki's browser editor
survives until the next push and is then overwritten — every generated page says so in
its footer — and the site has no editor at all. Authoring lives in the repository so that
a change and the paragraph describing it are in one commit and one review; documentation
that is not versioned with the code drifts from it, and the drift is invisible until
somebody follows an instruction that stopped being true.

Build the site locally, exactly as CI does:

```bash
composer site && php -S 127.0.0.1:8080 -t build/site
```

Its two dropdowns are generated rather than configured. The themes come from
`App\Domain\Enum\Theme\Theme::swatch()`, the same source the app's own appearance
picker reads, so adding a theme to plMail adds it to the site. The language picker lists
a locale as available when `docs/<locale>/` exists and as "not translated yet" when it
does not — **so translating the handbook is creating that directory and nothing else.**
Nothing needs registering, and the enforcement test treats a translated page like any
other.

### Translating the handbook

A translation is `docs/<locale>/` with the same paths as the English tree — `docs/de/features/mail.md`
translates `docs/features/mail.md`. Any subset works: the site renders a language from the **English**
page list and falls back to the English page for anything not yet translated, saying so in a banner.
So the first page translated is useful immediately, and deleting a bad translation is always a safe fix.

Every translated file opens with a marker naming what it was made from:

```markdown
<!-- translated-from: features/mail.md sha1:0401c696430a39313d3fa6363bc227e1c41c2d8e -->
```

`DocumentationCoverageTest` re-hashes the English file and fails when the two disagree. That is the
one check here that is about truth rather than inventory, and it gets at it sideways: nobody can test
whether a German paragraph still describes the code, but a translation made from a page that has
since changed is a claim about the past, and that is checkable. A stale translation is worse than a
missing one — a missing page falls back and admits it, a stale page is fluent and wrong.

Update a translation with `sha1sum docs/features/mail.md` after re-reading it.

**What is never translated:** code blocks, commands, file paths, route paths, environment variable
names, class and method names, HTTP headers, RFC names, and the labels of buttons and settings as
they appear in the interface — those are quoted so a reader can find them on screen, and the screen
is only translated where plMail itself is. The `## Things that bite` heading has a fixed translation
per language, listed in the test, because the test looks for it.

**Register: the German handbook duzt.** "du", "dich", "dir", "dein" — never "Sie" or "Ihr", and
lowercase "du" rather than the capitalised form. Imperatives take the informal ending: *Öffne die
Einstellungen*, not *Öffnen Sie die Einstellungen*. plMail is something a person runs for themselves
on their own machine, and a handbook that sounds like enterprise procurement documentation is
describing a different product.

Two things hide the register and are worth checking for after a draft: passive voice reached for to
avoid addressing the reader at all, and "man" standing in where "du" reads better. Mixing the two
forms is worse than either consistently, so a page converted halfway is a page not yet converted.

**German glossary**, so a handbook translated by several people does not invent several words for one thing:

| English | German |
|---|---|
| mailbox / account | Postfach / Konto |
| thread, conversation | Konversation |
| label | Label |
| snooze | zurückstellen |
| draft | Entwurf |
| attachment | Anhang |
| filter, rule | Filter, Regel |
| calendar event | Termin |
| occurrence | Termininstanz |
| recurring event, series | Serientermin, Serie |
| invitation | Einladung |
| reminder, alert | Erinnerung |
| connected calendar | verbundener Kalender |
| share link | Freigabelink |
| booking page | Buchungsseite |
| busy / free | Belegt / Frei |
| push | Push |
| sweep | Durchlauf |
| handbook | Handbuch |
| Things that bite | Fallstricke |

### Keeping it true is part of the change, not a follow-up

A change that alters what a user does, what an operator sets, or what a provider must be
configured with, updates `docs/` **in the same commit**. This is not an aspiration;
`tests/Documentation/DocumentationCoverageTest.php` fails the build on the part of it a
machine can check:

- every `app:` command that is not an `app:test:` fixture appears in the table below;
- every variable assigned in `.env` appears in `docs/install/configuration.md`, which is
  the one page an operator is entitled to treat as complete;
- every relative link in `docs/` resolves;
- every page is linked from `docs/README.md`, and every page the index promises exists;
- every page carries a `## Things that bite` section.

What it cannot check is whether a paragraph is still *true*. That remains a matter of
doing the work, and the checks above exist so the reviewer's attention is spent on it
rather than on spotting a missing row.

Render the wiki locally without pushing anything:

```bash
php bin/mirror-wiki.php --check
```

## Console commands

| Command | Description |
|---|---|
| `app:setup` | Create the first admin user (interactive) |
| `app:mail:sync [account-id]` | Dispatch an account-level sync for one or all active accounts |
| `app:mail:fetch-missing [account-id]` | Fetch the mail an IMAP folder holds and plMail does not, such as a message the sync tried five times and passed over. Plans each folder's import again from the top; the import starts at the next sync and fetches only what is missing |
| `app:mail:recount [account-id]` | Count the badges, tab numbers and list totals of one account, or every account, again from its mail, and each conversation's labels, unread count and last activity with them. The database keeps them as mail changes, so nothing runs this on a schedule: it is the repair for a number that disagrees with its list, and a recount that changes nothing says the numbers were right |
| `app:mail:fold-counts` | Fold the counter changes written since the last run into the stored badge and list counts. Runs every minute; the badges add up what is not folded yet as well, so it keeps the reads cheap and is not what makes the numbers right |
| `app:mail:send-draft [message-id]` | Send a draft message (picker if no ID given) |
| `app:mail:test-connection` | Probe an account's IMAP/SMTP settings |
| `app:mail:import-mbox <account> <paths...> [--dry-run]` | Import Thunderbird mbox archives (or any mbox files) into an account's Inbox/Sent/Drafts, skipping duplicates; Trash is never imported |
| `app:contacts:harvest [account-id]` | Harvest contact addresses from synced messages |
| `app:sender-pictures:backfill [user-id]` | Queue sender picture lookups for the people who wrote to one user, or every user, in the last 90 days. Only queues; what may be asked is decided on the maintenance worker, as for arriving mail |
| `app:sender-pictures:refresh [--limit=N]` | Re-check stale sender pictures, forget senders not seen for six months and delete the files nothing uses. Runs daily |
| `app:calendar:sync [calendar-id] [--stale]` | Dispatch a two-way sync for connected calendars; `--stale` is the sweep the scheduler runs |
| `app:contacts:sync [address-book-id] [--stale]` | Dispatch a two-way sync for mirrored CardDAV address books; `--stale` is the sweep the scheduler runs |
| `app:calendar:push [calendar-id] [--force] [--stop]` | Register and renew Google/Microsoft calendar push channels, so changes arrive instead of being polled for |
| `app:calendar:alerts [--dry-run]` | Deliver the event reminders that have come due, and prune the records of ones long past. Runs every minute; `--dry-run` lists what is due without sending or recording anything |
| `app:tasks:sync [list-id] [--stale]` | Dispatch a two-way sync for connected task lists; `--stale` is the sweep the scheduler runs |
| `app:tasks:alerts [--dry-run]` | Deliver the task reminders that have come due, and prune the records of ones long past. Runs every minute; `--dry-run` lists what is due without sending or recording anything |
| `app:mail:wake-snoozed` | Return snoozed conversations whose time has come. Runs every minute |
| `app:mail:unpin-ended` | Take the pin off conversations whose pin has run out. Runs every 15 minutes |
| `app:search:index-pending [--seconds=N]` | Index the messages still waiting for search, newest first, for at most N seconds (20 by default). Runs every minute; after an update that rebuilds the index it works through the backlog, and otherwise finds nothing waiting. `app:backfill html-body-text` does the whole backlog at once |
| `app:mail:release-held` | Show mail that has been held for the assistant longer than **Wait at most** allows. Runs every minute and finds nothing on an ordinary day — the live worker releases held mail itself. It is the backstop for that worker being down, and it warns when it has to act |
| `app:calendar:materialise [--dry-run]` | Redraw the occurrences of recurring events whose horizon no longer reaches far enough. Runs nightly; without it a long-untouched series eventually runs out of dates |
| `app:backfill [task]` | Run a one-off backfill over stored data; with no argument it lists the tasks, newest first, and asks. Admin → Backfills runs the same tasks on the maintenance worker. The tasks that re-read mail (`events`, `insights`) cover the last 24 hours unless `--since` says otherwise (`7d`, `2026-09-01`, `all`). `events` re-runs calendar extraction, `proposals` re-reads mail for dates written in prose, `safe-html-table-links` restores links that were wrapped around a table and came out empty, `safe-html-conditional-comments` removes Outlook's `<![endif]-->` from messages that show it as text, `safe-html-absolute-position` takes `position: absolute` out of messages stored before plMail dropped it, so a banner no longer covers the text below it, `safe-html-unknown-elements` gives back the content of messages whose letter sat inside an element the allow-list does not name, such as a `<message>` wrapper, and which were stored blank or with text missing, `safe-html-media-query` takes a mail's narrow-screen rules off its desktop layout where its stylesheet wrote `@media(` without a space, `safe-html-wide-screen-media` gives a mail built for the phone first the desktop layout its `min-width` media query switches on, `repeated-headers` takes out the header block some IMAP servers repeated at the top of a message body, `message-dates` dates IMAP and POP3 mail again whose Date header was missing or unusual, from its Received header or the server's arrival time, `gmailify-placement` puts IMAP mail a Gmail account also collects back where its IMAP folder has it, `gmail-charset` fetches Gmail mail in Japanese, Chinese and Korean charsets again and replaces text that was stored garbled, `graph-inline-images` fetches the embedded images Microsoft 365 mail was stored without, `spam-in-archive` moves mail a "Mark as spam" filter archived on the server into Spam and Junk |
| `app:imap:listen` | Hold IMAP IDLE on every IDLE-enabled folder, in one process, and queue the syncs each change asks for. Started and restarted by `app:work` as `imap-listener` |
| `app:imap:test [--account=ID] [--append]` | Test an IMAP connection and folder listing; `--append` also puts a test message in the Sent folder |
| `app:jmap:listen` | Hold a JMAP push stream open for every JMAP account and queue the syncs each change asks for. Started and restarted by `app:work` as `jmap-listener` |
| `app:push:renew` | Renew Gmail watches and Graph subscriptions nearing expiry |
| `app:push:cancel-subscription` | Cancel a Graph subscription by id, for one Microsoft still delivers and plMail no longer recognises |
| `app:push:generate-vapid-keys` | Generate a VAPID keypair for Web Push |
| `app:graph:diagnose` | Probe Microsoft Graph access for one account and report what works |
| `app:gmail:quota-probe [account] [--mode=all] [--count=30]` | Without an account, list the Gmail accounts and ask which. Fetch a fixed number of stored Gmail messages one way per minute (batched as an import does, or singly in each format), holding the account's import meanwhile, so the cost Google charges for each can be read off the Cloud console's quota chart. Stores and changes nothing |
| `app:gmail:skipped [account] [--list=N] [--forget]` | Show the Gmail messages an import looked at and did not store. Without an account, one line per Gmail account: stored, skipped, Gmail's own total. With one, the skipped messages grouped by kind (chat, draft, sent from another address, delivered to another address, unfetchable, refused by the database), by Gmail label and by address, and with `--list` the messages themselves. Reads only what was recorded when each message was looked at; asks Gmail nothing. `--forget` deletes the record for the account so the next listing asks for those messages again |
| `app:attachments:reclassify` | Recompute inline/attachment classification for stored parts |
| `app:prune:blobs [--days=N] [--dry-run]` | Expire staged JMAP uploads, delete files orphaned by deleted rows and the thumbnails of attachments that no longer exist. Only looks in the per-account directories of `uploads`, `attachments` and `raw` under `APP_STORAGE_DIR`, and in `attachments/thumbs`; everything else on those volumes belongs to someone else |
| `app:user:promote <email> [--revoke]` | Grant or revoke `ROLE_ADMIN` |
| `app:user:2fa-disable <email> [--force]` | Turn off 2FA for someone locked out — see "Two-factor authentication" |
| `app:user:password <email> [--password=…] [--no-change-required]` | Set a new password for a user who can no longer sign in. Prompted for, hidden and twice, unless `--password` is given. A one-time password unless `--no-change-required`: the person chooses their own straight after signing in, because the operator knows this one. Locks the person's encryption keys, which hang off the old password; their recovery phrase or a known device opens them again. Console-only for the same reason as `app:user:2fa-disable`: an administrator who could do it from a browser would be a second way into that person's mailbox |
| `app:sso:allow-password-login` | Show the password form again after an administrator made single sign-on the only way in (Admin → SSO, **Single sign-on only**). The way back when the identity provider is down: with the setting on, the login page shows no form and the server refuses a password, so nothing in a browser can undo it. Console-only for that reason. Clears what Admin → SSO saved; an `OIDC_DISABLE_PASSWORD_LOGIN` in the environment has to be changed there |
| `app:user:oidc-unlink <email>` | Forget the single sign-on identity an account is linked to, so its next sign-in through the provider links it again by address. For somebody deleted and re-added at the provider, who comes back with a new subject and is refused as a second person claiming the account. Console-only like the two above: an unlinked account is one the next identity with its address can claim |
| `app:monitoring:prune [--days=N] [--push-days=N]` | Prune old log entries, push deliveries and dead process heartbeats |
| `app:jmap:prune-changes [--days=N]` | Prune JMAP change-log rows older than the retention window (60 days by default), keeping the newest row per account and object type so no state token goes backwards. Runs nightly at 05:20. A client away longer than the window gets `cannotCalculateChanges` and resyncs |
| `app:mailbox:prune-activity [--days=N]` | Remove shared mailboxes' activity log lines older than the retention period (365 days by default, #1010). Runs nightly at 05:30 |
| `app:jobs:reap [--stale-seconds=N] [--dry-run]` | Fail background jobs that have stopped reporting progress, so the topbar indicator stops showing work whose worker died. Runs every 5 minutes; a job counts as abandoned after 15 minutes without a chunk |
| `app:backup [dir] [--skip-secrets] [--skip-storage]` | Write a restorable snapshot: `pg_dump`, the stored files, and the generated secrets. Says explicitly when `APP_ENCRYPTION_KEY` is *not* in it |
| `app:reset` | Truncate synced data — useful during development |
| `app:reset --full [--rotate-secrets]` | Back to first-run state: every table, every user, the stored files. `--rotate-secrets` also discards the generated secrets and requires restarting the whole stack — see "Secrets and the encryption key" |
| `app:secrets:init` | Generate the per-install secrets that need PHP, and verify the encryption key against stored credentials |
| `app:upgrade:run [--status]` | Run the one-time repairs this installation has not run yet, and record that it did. Scheduled every ten minutes, so normally nobody types it — what it guards is the gap between an update landing and a repair happening, and asking costs one indexed lookup per task. Run it by hand after restoring an old backup, or with `--status` to read the ledger when a task has used up its three attempts and you want to see what it says |
| `app:work [--only=…] [--without=…]` | Run every background process in one container, one process each: the Mercure hub, the two push listeners, the queue consumers and the scheduler. It is the worker container's command. `--only` and `--without` take process names, comma-separated, for an installation that gives a busy queue a container of its own, or the demo, which runs without the push listeners. `imap-supervisor`, the process the listeners replaced, still names both |
| `app:messenger:consume-isolated <transport> [--time-limit=N] [--memory-limit=…]` | What `worker-ingest` runs: `messenger:consume` for one queue, with every message handled in a process of its own. Several run at once, one per account at a time, and one that runs past six minutes is killed, so one provider that stops answering cannot hold up the other accounts. How many run at once is set on Admin → Performance |
| `app:messenger:handle-one <transport>` | Handle one queued message read from stdin, the way a worker would. Started by `app:messenger:consume-isolated` for each message; not meant to be run by hand |
| `app:updates:check` | Ask the update channel (Admin → Updates) whether a newer build is published, and tell the administrators the first time it is. Scheduled hourly at :37, so normally nobody types it; run it to check now. Exits 0 when the registry cannot be reached, because an installation behind a firewall is not a fault: the page records why and keeps the last answer |
| `app:db:wait [--attempts=N]` | Wait for the database to answer, once a second, 60 times by default. The entrypoint runs it before `app:db:migrate`. A miss is retried without a log entry, because a database a few seconds behind the app is what this waits for; only one that never answers is logged, as CRITICAL with the last error, and the command exits 1 |
| `app:db:migrate` | Run pending migrations under a lock, so several containers booting together cannot collide. This is what the entrypoint calls; run it by hand only when a boot was interrupted |
| `app:ai:embed-mailbox --email=… \| --all` | Queue a pass that embeds an existing mailbox for semantic search. Needed once after switching the feature on, and again after changing the search model. Runs on the maintenance worker a chunk at a time, takes hours on a large mailbox, and is safe to interrupt and safe to repeat — it skips whatever is already embedded under the current model, so changing the model is how a re-embed is asked for. This is the whole-mailbox job: it claims a state row, resumes where it stopped and can be paused from Admin → AI |
| `app:ai:index-new-mail [--limit=N] [--email=…]` | Queue a bounded catch-up over mail that arrived and has not been indexed for semantic search. Runs nightly at 03:20, newest mail first, at most `--limit` messages per mailbox (500 by default). It is the BACKSTOP: mail is normally indexed in the warm minutes after somebody searches, because search and the indexer share the same small embedding model. Deliberately bounded — an unbounded version would be `app:ai:embed-mailbox` with no state row and no pause button, so a mailbox that is genuinely far behind wants that command instead |
| `app:ai:classify-backlog [--limit=N] [--email=…] [--any-age]` | Queue a bounded pass of old mail for the assistant to sort: the newest mail it has never been asked about, at most `--limit` per mailbox (200 by default), and none older than **Sort imported mail up to** in Admin → AI (30 days by default). Runs every quarter of an hour, and posts nothing while an account of that person is still importing, while the last pass is still queued, or while somebody is using the composer. This is how a mailbox imported before today gets sorted without the import waiting on a model. `--any-age` is the way past the age limit, by hand: it queues older mail too, up to `--limit`, and the scheduled run never passes it |
| `app:ai:categorise-check` | Ask the configured model to sort ten messages whose right answers are known, and print the score. For judging a change to the categorisation prompt — from Admin → AI or in `PromptRules` — which can otherwise only be judged by reading it, and for finding out whether the model an installation actually runs is up to the job. Not a phpunit test on purpose: it needs a live host, and a fake would be a test of the fake. The fixtures are shaped exactly as `ClassifyMailHandler::describe()` shapes a real message, bulk-header line and all, because a benchmark against a different input format measures a prompt nobody sends |
| `app:ai:prune-metrics [--days=N]` | Prune recorded model-call timings older than the retention window (30 days by default). Runs nightly at 05:10. The table holds counts and durations only — no prompt, no completion, no message id — so pruning it forgets how fast the box was last month and nothing else. Its own command rather than a fourth window on `app:monitoring:prune`: this is the retention of a feature, empty on installations that never switched the AI on and a hundred thousand rows after an afternoon's backfill |
| `app:demo:reap [--dry-run]` | Delete demo visitors whose time is up, and everything they own. Only does anything when `APP_DEMO_MODE` is on; runs every 10 minutes there. See "Demo mode" |
| `app:device:pair <email>` | Issue a short-lived pairing code so a device can enrol itself — the way in when a client cannot complete a browser sign-in. See "Two-factor authentication" |
| `app:branding:export-paints` | Print the logo paint table — every icon × every paint → the colour of each part — as JSON, for the Android build, which generates its launcher icons from a committed copy. Byte-identical to `tests/Domain/Enum/Theme/fixtures/logo-paints.json` until a recipe in `LogoMotif` changes, and `LogoMotifTest` fails until both copies are regenerated from it. Build tooling: nothing runs it on a schedule |

These run on a schedule already — see `App\Infrastructure\Scheduler\MaintenanceSchedule`
for the cadences (polling sync every 15 min, push renewal and monitoring pruning
nightly, the blob sweep weekly). They are dispatched by the `scheduler` process in
the worker container, which consumes the `scheduler_default` transport; without it
running, none of them fire. `php bin/console debug:scheduler` shows the next run of
each.

## Roadmap

The roadmap is the issue tracker: open issues labelled `accepted`, by
[milestone](https://github.com/karatektus/pl_mail/milestones), and the backlog with none. It used
to be a checklist here, which three finished items sat unticked in for months; the items still open
moved to issues #126–#130.
