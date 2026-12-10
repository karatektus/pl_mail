**Encrypted mail in a shared mailbox opens for its members.** It opens with the mailbox's key, in
each member's browser. Somebody still waiting for their copy is told so. Signatures are checked
against the mailbox's sender keys, and keeping one from the banner needs the Organize right.
Whoever manages the mailbox can keep its decrypted mail on the server, and any holder's browser
then catches up on it. Drafts are sealed to the mailbox's key, so another holder can finish them.
See [Shared mailboxes](docs/features/encryption.md#reading).
[#1033](https://github.com/karatektus/pl_mail/issues/1033), part of
[#983](https://github.com/karatektus/pl_mail/issues/983).
