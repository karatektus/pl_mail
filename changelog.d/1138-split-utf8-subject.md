**Mail subjects keep characters split across encoded words.** Some senders fold a long
subject in the middle of a UTF-8 character. Newly parsed messages now show the original
text when the adjacent pieces form valid UTF-8 together. No schema change. [#1138](https://github.com/karatektus/pl_mail/issues/1138).
