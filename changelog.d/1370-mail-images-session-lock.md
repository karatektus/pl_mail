**Archiving no longer waits for the pictures of the open mail in Safari.** Safari sends the sign-in
cookie with the pictures inside a message, and each one held the reader's session until it was
downloaded. A newsletter's pictures loaded one after another, and an archive, or any other click,
waited for the last of them. The pictures no longer touch the session. Pressing Archive again before
the first press was answered archived the conversation twice and opened the next one twice; now it
counts once. No schema change. [#1370](https://github.com/karatektus/pl_mail/issues/1370), by @robertobasile84.
