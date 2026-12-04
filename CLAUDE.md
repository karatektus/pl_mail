# Notes for coding agents

CONTRIBUTING.md and CODESTYLE.md are the rules; read both before the first change. This file only
holds what agents got wrong here before.

## Where work starts

- **Branch from the highest milestone branch**, unless the maintainer names another base (a
  long-running feature branch, say). Find it with
  `git fetch origin && git branch -r --list 'origin/milestone/*' | sort -V | tail -1`.
  The pull request goes back into that same branch; `base-branch` refuses `main` without the
  `deployment` label.
- **Work in a worktree of your own.** The main checkout is shared with other sessions and often
  sits on someone else's branch with uncommitted changes. Never switch branches, stash, or
  `commit -a` there.
- **Open the issue first, then write its number** into code, docs and the changelog fragment.
  Writing `#123` before issue 123 exists only comes out right by luck.

## What every pull request carries

- `Closes #N` for an `accepted` issue, or the `bug` / `chore` label instead.
- A changelog fragment in `changelog.d/<issue>-<words>.md` for anything a user would notice (see
  the README there).
- Docs in English **and** German. Editing an English page under `docs/` means updating its German
  page and the `<!-- translated-from: <page> sha1:<hash> -->` line at its top; the test in
  `tests/Documentation` fails otherwise.
- Translation keys in every catalogue under `translations/` (`CatalogueParityTest`).

## Running the tests

```bash
bin/agent-test tests/Path/To/SomeTest.php src/Path/To/Changed.php
```

starts this checkout's own test stack and runs PHPUnit and PHPStan on those paths. `--no-stan`,
`--stan-only`, and `--down` to remove the stack before deleting the worktree. Run the tests the
change touches; the full browser suite runs on CI. For a browser spec, the script prints the
stack's port: see CONTRIBUTING.md → Tests for `E2E_BASE_URL` and `E2E_COMPOSE`.

## Merging

Neither "merge when green" nor auto-merge waits for anything a branch does not require: check that
the checks you mean to wait for have finished before you merge.
