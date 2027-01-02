**Switching tabs and folders in a large mailbox no longer waits for the badges to be counted.**
Every badge in the sidebar, every number on the tab strip, the total above each list and the
folder counts the phone apps ask for were counted from all of a person's mail on every view —
on a mailbox of 436,628 messages, up to a second for each of several counts per click. plMail
now keeps those numbers and changes them when the mail changes, so a click costs only the list
it opens. The "new" dots, a collapsed label tree and Drafts are still counted as before, over far
less mail. JMAP's `unreadThreads` now counts conversations holding unread mail anywhere, as
RFC 8621 reads it and as the web's badges count, instead of only those whose unread mail carries
that label. [#961](https://github.com/karatektus/pl_mail/issues/961)

**Migration:** adds the `mail_count` table and the triggers that keep it, and counts every
account's mail once while it runs — about six seconds for 130,000 conversations and 440,000
messages on a test machine. `app:mail:recount` counts one account or all of them again, for a
number that disagrees with its list.
