**The phone app shows each calendar, task list and address book once.** Over JMAP, all of a user's
calendars, lists and books were published under "the first mail account", and which account was
first depended on the order the database returned them in. The Android app kept what each account
had told it, so a user with three mail accounts saw every calendar three times. Each calendar, list
and book is now published under the account it belongs to: a mail account's under that account, a
connection's (CalDAV, CardDAV) under an account of its own for that connection, and plMail's own
under one account named "plMail". An event moved to a calendar of another account now reaches
other clients as a move; before, a move between calendars dropped out of what JMAP clients were
told had changed. Needs the matching Android update to show calendars from every account
([pl_mail_android#158](https://github.com/karatektus/pl_mail_android/issues/158)); a plMail that
mirrors calendars or contacts from another plMail over JMAP now reads all of that server's accounts.
No schema change. [#923](https://github.com/karatektus/pl_mail/issues/923).
