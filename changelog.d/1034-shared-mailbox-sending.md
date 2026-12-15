**Shared mailboxes sign and encrypt with their own key.** Mail sent as a shared mailbox is signed
with the mailbox's key and encrypted to it as well as to the recipients, so every holder can read
the sent copy. Its Autocrypt header and attached key are the mailbox's too, and the recipients'
keys are the ones the mailbox keeps. A member without a copy of the key is told so, and their own
key is never used in its place. Somebody whose only mailboxes are shared with them can now open
the composer at all. See [Sending](docs/features/encryption.md#sending).
[#1034](https://github.com/karatektus/pl_mail/issues/1034), part of
[#983](https://github.com/karatektus/pl_mail/issues/983).
