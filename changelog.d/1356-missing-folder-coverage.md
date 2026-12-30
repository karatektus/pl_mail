**Mail deleted in another client leaves plMail again within minutes after a folder was deleted
there.** A folder the server no longer listed still counted as one plMail had to look in before it
believed a message was gone, and because such a folder is no longer synced, it never got looked
in. Until plMail removed the folder a day later, nothing deleted anywhere else in the account was
removed from plMail. Folders the server no longer lists are now left out of that check, and the
server is still asked about each message before it is removed. No schema change.
[#1356](https://github.com/karatektus/pl_mail/issues/1356), reported by @benooye.
