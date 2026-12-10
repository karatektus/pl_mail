**Apps can read and write encrypted mail in a shared mailbox.** The shared account's keys
capability says whether the mailbox has a key of its own and whether the member holds a copy. The
session now also names the purpose for opening a receiving key, which was missing. The client guide
describes how to open a mailbox key copy from `Keyring/get`. No schema change.
[#1077](https://github.com/karatektus/pl_mail/issues/1077), part of
[#598](https://github.com/karatektus/pl_mail/issues/598).
