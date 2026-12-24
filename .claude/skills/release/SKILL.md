---
name: release
description: Release plMail vX.Y.Z — collect the changelog, pick the What's new highlights, open the release PR into main, and once it is green and prod runs it, merge, tag, close the milestone and check the GitHub Release. Use when the user says a milestone is done, asks for the release PR, the highlights, or to tag/ship a version.
---

# Releasing plMail

The rules behind this live in `CONTRIBUTING.md` → "Releasing" and "Release notes"; this is the
order to do them in, with as few waits as possible. **There is exactly one CI wait in a release:
the required checks of the `Release vX.Y.Z` PR into `main`.** Everything before it merges without
waiting for CI; nothing after it re-runs the suites.

Once the user has said to go ahead with the release, do every step below without asking again,
except those marked **ask**.

## 0. Set up

Never write a dollar sign followed by a digit in this file: the skill loader replaces those
with the skill's arguments, which is how an awk line in step 3 once arrived mangled.

```bash
git fetch origin
V=v0.5.0                                  # the release
M=milestone/$V
git worktree add -B release/$V ../release-$V origin/$M   # or a fresh branch in your own worktree
```

Work in your own worktree, never the shared checkout. Check `gh pr list --base $M` for PRs still
open against the milestone and say which are left out.

## 1. Pick the highlights (**ask** only if the user has not named them)

- Highlights are **features only** (issues labelled `enhancement`), never bug fixes. A handful, not
  more: three to six.
- List the current markers: `grep -l -- '<!-- highlight' changelog.d/*.md`. Fragments that are part
  of a bigger highlight lose their marker (e.g. workspace follow-ups under the workspaces entry);
  technical ones (JMAP capabilities) lose it too.
- **App updates are one combined, non-technical highlight**, written as a new fragment
  (`changelog.d/android-app-….md`): the app was updated, what it now does, where to get it. No
  JMAP, URNs or issue lists in it. Its picture is the four app icons (below) unless the user
  wants another.
- **Every highlight has a picture.** A plain `<!-- highlight -->` only exists for a highlight whose
  picture was retired after ten releases (step 3), never for a new one. Before the changelog PR,
  check `grep -n -A1 '^<!-- highlight' CHANGELOG.md` on the new section: every marker names a
  `screenshot=`. Missing ones are taken in `tests/e2e/whats-new-screenshots.spec.ts` (one test per
  name, in a `describe` for the release, against the demo mailbox) and run on this worktree's stack:

  ```bash
  bin/agent-test --no-stan tests/Service/System/WhatsNew/ChangelogReaderTest.php   # starts the stack, prints the port
  E2E_SCREENSHOTS=1 E2E_BASE_URL=http://127.0.0.1:<port> \
    E2E_COMPOSE="docker compose -p <project> -f compose.test.yaml" \
    npx playwright test whats-new-screenshots.spec.ts --project=chromium --workers=1 -g "<release describe>"
  ```

  Look at every picture before committing it: no toasts, no hover bars, no open inputs.
- A picture is `<!-- highlight screenshot=name -->` plus `public/whats-new/name.png` (about
  1000 px wide, light background like the others). Name it by feature, not by release.

The four app icons, from the app repo's icon screenshot tests (mail, calendar, tasks, contacts;
the right half of each test picture is the rounded-square icon):

```bash
for n in mail calendar tasks contacts; do
  git -C ../pl_mail_android show origin/main:app/src/test/screenshots/icon-$n.png > "$TMP/$n.png"
done
```

Compose them as a 2×2 grid (mail, calendar / tasks, contacts) with Pillow in a scratch venv: crop
`(w/2+22, 22, w-22, h-22)`, resize to 220 px, give each a rounded-rectangle alpha mask of radius
0.27, 48 px gaps, 56 px padding, the app names (plMail, plCal, plTasks, plContacts) under each in
Helvetica Neue Medium 32 px, grey `#968e84`, on a **transparent** background, so it sits on the
dialog in light and dark alike. The app entry says it is paid on Google Play and free on GitHub,
with both links. Look at the result before committing it.

## 2. Write the section

```bash
bin/changelog-release.sh $V            # dated today; a second argument sets the date
```

Then, in `CHANGELOG.md`:

- Add a **short intro paragraph** under `## $V — date`: what a user gets, in plain words, the
  highlights first, one closing sentence for the fixes. See v0.4.4/v0.4.5 for the tone.
- **Order the highlights** by what matters most (the script puts them by file name). Move whole
  entries, marker line included.

## 3. Retire old pictures, and check locally instead of on CI

A picture is kept for its release and the ten after it. Run the changelog tests locally and fix
what they name until they pass:

```bash
bin/agent-test --no-stan tests/Service/System/WhatsNew/ChangelogReaderTest.php tests/Controller/WhatsNewTest.php
```

For each picture it names: `git rm public/whats-new/<name>.png` and turn its marker into plain
`<!-- highlight -->`. Do all pictures of that release in one go (`grep -nE '^## v|screenshot=' CHANGELOG.md` shows
which release each picture belongs to) rather than one test run per picture. Leave the screenshot spec alone.

## 4. Changelog PR into the milestone — merge it straight away

One commit (`Release $V: collect the changelog, pick the highlights`), then:

```bash
gh pr create --base $M --label chore --title "Changelog for $V: collect the fragments, pick the highlights" --body …
gh pr merge <url> --squash
```

Do not wait for its CI: the release PR runs the full suite on the result.

Also close issues whose PR merged into the milestone but which are still open
(`gh issue list --milestone $V --state open`, compare with the fragments).

## 5. Release PR into main — the one CI wait

```bash
gh pr create --base main --head $M --label deployment --label chore --title "Release $V" --body …
```

`deployment` is required for any PR into `main`. Body, as in #739/#953: what the section holds and
which pictures were retired; the highlights; "also in this release"; **migrations to note**;
anything **breaking**; "the tag waits until this PR's checks are green and prod has run the commit
it makes on `main`". End with the Claude Code line.

Then bind the PR (`mcp__ccd_pr__get_status`) and stop: do not poll CI, do not start a manual
`e2e.yml` run. Later pushes to the milestone branch (docs, last fixes) land in this PR and re-run
it; that is expected. If something else merged into `main` after its checks ran, update the branch.

## 6. Merge when green

When the app reports the checks green: `gh pr merge <n> --squash --subject "Release $V (#<n>)"`.
Note the commit it makes on `main` (`git fetch && git rev-parse origin/main`).

## 7. Prod gate (**ask**, once)

`main` publishes `main` and `sha-<commit>`. The tag may only go on a commit the user's production
install has run. Ask once: "Is `sha-<short>` running on prod?" — unless the user already said so for
that commit. Never tag without it: a tag reaches TrueNAS installs within a day and cannot be
recalled.

## 8. Tag, close, check — no further asking

```bash
git tag -a $V <main-commit> -m "$V" && git push origin $V
```

- Move the milestone's open issues and PRs to the next milestone (create it if missing), and only
  then close it. Run the loop under bash: zsh does not split `$nums`, the edit fails on the whole
  list at once, and the milestone closes with its issues still in it.

  ```bash
  bash <<'SH'
  mapfile -t nums < <(gh issue list --milestone v0.5.0 --state open --limit 100 --json number -q '.[].number')
  for i in "${nums[@]}"; do gh issue edit "$i" --milestone v0.5.1 >/dev/null; done
  gh api repos/karatektus/pl_mail/milestones/<n> -q .open_issues   # 0 before closing
  SH
  gh api -X PATCH repos/karatektus/pl_mail/milestones/<n> -f state=closed
  ```

  Open PRs against the milestone branch: `gh pr edit <n> --milestone <next>`.
- The tag's `docker.yml` run builds the image and then the `release` job publishes the GitHub
  Release from the changelog. Watch it in the background (`gh run watch` with
  `run_in_background`), not in the foreground, and check the Releases page shows the section.
  If the `release` job fails on the heading, fix it on `main` and run the
  `bin/release-notes.sh … | gh release create` line from CONTRIBUTING.md.
- **Merge the release into every later milestone branch that already exists**, also when that branch
  has had this one merged into it before: the changelog PR of step 4 comes after those merges, and
  without it the next release announces every entry again (v0.5.1 into v0.6.0, #1165). Merge the
  released milestone branch, not `main`: `main` is one squashed commit and conflicts with all of
  it. Then record `main`, whose tree must be the same. Its branch is deleted after the merge, so
  take the head of the release PR:

  ```bash
  git fetch origin "refs/pull/<release PR>/head" && H=$(git rev-parse FETCH_HEAD)
  git switch -c "merge-$V-release" --no-track origin/milestone/<later>
  git diff --quiet "$H" origin/main && git merge --no-ff "$H" && git merge -s ours origin/main
  ```

  Check that the fragments left in `changelog.d/` are the later milestone's own and that
  `## $V` is in `CHANGELOG.md`. Open a PR (`chore`) for it, but do not press merge: the repository
  only squashes, and a squash loses the very ancestry this is for. Once the user agrees (**ask**),
  `git push origin HEAD:milestone/<later>` fast-forwards the branch, and GitHub marks the PR merged.
- Create the next milestone branch from `main` only when the user asks: it publishes an image tag
  of its own.

## Done means

Release PR merged, tag pushed, GitHub Release up with the section, milestone closed with its
leftovers moved. Report the PR, the tag, the release URL and anything left out of the release.
