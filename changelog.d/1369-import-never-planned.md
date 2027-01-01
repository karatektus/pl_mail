**An IMAP account no longer says "Importing" for good over a folder its server will not describe.**
When a server refused to examine a folder, or did not say what its next message number would be, the
import asked again every minute without end. After five tries the folder is now left to the ordinary
sync, which reads all of it. No schema change.
[#1369](https://github.com/karatektus/pl_mail/issues/1369).
