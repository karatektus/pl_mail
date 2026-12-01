TITLE: Unlink a Gmail label deleted in Gmail

Closes #N

GmailLabelSyncer now clears the `gmailLabelId` of every binding on the account that `labels.list` no longer returns, the same step GraphFolderSyncer takes for an Exchange folder. The label row stays, with whatever is filed under it; filing mail under it from plMail makes the label in Gmail again through the existing `ensureRemoteLabel()` path.

Only a list that contains `INBOX` is trusted to say what is gone: `listLabels()` returns `[]` for a body without `labels`, and an empty answer must not unlink every label on the account.

Not included: deleting the local label itself. Like GraphFolderSyncer, this keeps it, and the user can delete it in plMail (a 404 from `labels.delete` is already accepted).

- `GmailLabelSyncerDeletedLabelTest`: a gone label loses its id and stays; another account's binding to the same label is untouched; a list without INBOX unlinks nothing. Each test fails with the fix reverted.
- Handbook: one paragraph in Accounts → Labels at the provider, en and de (translated-from refreshed).
- `changelog.d/gmail-deleted-labels.md`, to be renamed to `<N>-gmail-deleted-labels.md` once the issue exists.
- PHPStan clean, full PHPUnit suite green locally (10044 tests).
