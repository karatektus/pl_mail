**Closing the composer while it was saving no longer leaves the draft in Drafts twice.** A new
draft learns its id from the answer to its first save. A save that started before that answer
had been read, such as the one the close button makes, created a second draft with the same
content. Saves now wait for the one before them. No schema change.
[#1221](https://github.com/karatektus/pl_mail/issues/1221).
