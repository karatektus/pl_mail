**A link opens the share editor of one of your mailboxes.** `/settings/accounts?share={id}` opens
Settings → Accounts with that mailbox's Share dialog already open, and the dialog's own address,
opened in a tab, now lands there too instead of on a bare fragment. The phone app links to it. The
Session also tells apps whether each of your own mailboxes is shared, so they can still offer a way
to end those shares while the policy Share own mailboxes is off. No schema change.
[#1105](https://github.com/karatektus/pl_mail/issues/1105), part of [#594](https://github.com/karatektus/pl_mail/issues/594).
