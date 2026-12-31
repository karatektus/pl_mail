**A console command imports mbox archives.** `app:mail:import-mbox <account> <paths...>` reads mbox
files, or a directory of them such as a Thunderbird profile's folders, into the account's Inbox,
Sent and Drafts. A message whose Message-ID the account already holds is skipped, so the command
can be run again after an interruption; Trash is never imported, and `--dry-run` counts what would
happen without writing anything. No schema change.
[#1372](https://github.com/karatektus/pl_mail/issues/1372).
