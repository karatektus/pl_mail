**Mail from one of your Gmail accounts to another reaches the second one's inbox again, even when
its Google address changed.** A Gmail account matched received mail only by the address it was
connected as. When that Google account's primary address changed later (a custom domain added, a
Workspace domain renamed), mail delivered to the new address named nobody. If another of your
connected accounts had sent it, plMail took that account's Sent copy for the same message and left
it there, so it never showed up in the recipient's inbox. The same happened to mail Bcc'd between
your own accounts. An account's own addresses are now all the addresses Gmail lists for it, not only
the first one, and a copy another of your accounts sent is no longer mistaken for a received one.
Reconnecting such an account no longer fails with "the authorised mailbox is not this account":
when the sign-in reports a different address, plMail asks Gmail which mailbox the new grant opens,
and goes ahead if it is this account's.
[#823](https://github.com/karatektus/pl_mail/issues/823), reported by @dzonder.

**Migration:** no schema change. Messages set aside before the update stay set aside until asked
for again: `bin/console app:gmail:skipped <account> --forget` clears the record for that account,
and the next sync fetches them under the new rule.
