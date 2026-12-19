**A Gmail account keeps syncing after tens of thousands of messages are deleted or moved at once.**
After a mass action in Gmail, such as a category trashed and Trash emptied, the next sync read the
whole history of changes into memory before applying any of it. On a large mailbox it ran out of
memory, was stopped, and started again from the same point at every sync, so the account received
no new mail until it was removed and connected again. The history is now applied a page at a time,
and each page is remembered once it is done, so a sync that is interrupted carries on where it
stopped. Accounts stuck this way recover at their next sync. No schema change.
[#1185](https://github.com/karatektus/pl_mail/issues/1185).
