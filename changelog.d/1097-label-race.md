**A Gmail sync no longer fails when another process gives the same message the same label at the
same moment.** Labels are written by several processes at once: Gmail re-reads, the IMAP side of a
Gmailified account, and the web app or a JMAP client. If two of them added the same label to one
message or conversation, the second write hit the database's primary key. The whole Gmail batch
then failed and was retried, and a batch of one message could be written off as unstorable. Adding
a label that is already there is now a no-op. No schema change.
[#1097](https://github.com/karatektus/pl_mail/issues/1097).
