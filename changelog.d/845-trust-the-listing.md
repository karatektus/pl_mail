**A folder emptied or moved from another client is followed, however large it was.** When most of an
IMAP folder disappeared at once, plMail took it for a server fault and refused the folder's listing
at every sweep, for good: the folder kept showing mail that had been moved or deleted elsewhere, and
deletions stopped being noticed in the whole account. Large changes are now believed like small
ones, in every folder, the bin and spam included. Mail is still only deleted here once every folder
has been looked in and the server has confirmed each message is gone, and a listing shorter than the
folder says it is counts as no answer. **Schema:** two columns on `mailbox`, three removed.
[#845](https://github.com/karatektus/pl_mail/issues/845), reported by @robertobasile84;
[#756](https://github.com/karatektus/pl_mail/issues/756).

**Mail on an IMAP server that plMail is missing is fetched by itself.** plMail never looked again at
a message below the point it had read a folder to, so anything it had dropped or failed to store
stayed missing while the server still had it. Each folder's regular full listing now notices and
fetches it. Older messages can appear after this update for that reason.
[#845](https://github.com/karatektus/pl_mail/issues/845).
