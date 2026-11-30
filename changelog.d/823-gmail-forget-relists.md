**`app:gmail:skipped <account> --forget` brings the forgotten messages back on an account whose
import has finished.** It deleted the record of the skipped messages, but a finished Gmail import
only follows Gmail's history after that and never lists the mailbox again, so nothing asked for
them. `--forget` now has the account's next sync list the mailbox once more, which fetches only
what plMail neither has nor has skipped.
[#823](https://github.com/karatektus/pl_mail/issues/823), reported by @dzonder.
