**A second account with your Gmail address no longer takes the Gmail account's mail.** plMail guessed
from the addresses which accounts Gmail collects mail for. An iCloud account whose Apple ID is the
Gmail address was taken for one, and the whole Gmail mailbox was filed under it. Now you say so: each
account asks whether Gmail also receives its mail, when you add or edit it and under
**Settings → Aliases**, and it starts on No. It replaces the switch on the Gmail account, which
covered every other account at once. On No, mail that is in both mailboxes is listed twice instead of
being left out. Two buttons under **Settings → Aliases** put right what is there already, as
background jobs: **Merge now** for mail listed twice, **Move to Gmail** for Gmail's mail under the
wrong account. That page also names each account's service, so two accounts at one address can be
told apart. [#842](https://github.com/karatektus/pl_mail/issues/842), reported by @benwmerritt.

**Deleting mail in Gmail no longer removes a POP3, JMAP or Outlook account's own copy.** When Gmail
collected such an account's mail, plMail linked the two copies and then took the account's for one
Gmail had made. Only IMAP copies were kept. Found while fixing
[#842](https://github.com/karatektus/pl_mail/issues/842).

**Migration:** adds `account.gmail_collected_by_id`. Accounts whose mail a Gmail account already
files stay linked to it, unless that Gmail account's switch was off. Where several Gmail accounts
collect for one account, or two collect for each other, only the link with more mail is kept; a
Gmail account that had collected nothing yet is not linked. Set those under **Settings → Aliases**,
or their new mail is listed twice. One with the Gmail account's own
address and no mail on its own server is not linked. No mail is moved by the update; **Move to
Gmail** does that. A Gmail account whose switch was off now stores mail it collects for other
addresses, instead of leaving it out. A configuration backup made before the update restores accounts
unlinked.
