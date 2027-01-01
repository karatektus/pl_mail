**An IMAP account no longer says "Importing" for good over a folder its server will not describe.**
When a server refused to examine a folder, or did not say what its next message number would be, the
import asked again every minute without end. After five tries the folder is now imported from where
the sync has got to, and a folder the sync has not read yet is left to it whole. No schema change.
[#1369](https://github.com/karatektus/pl_mail/issues/1369).
