**Shared mailboxes reach JMAP clients.** With team features on, each mailbox shared with someone is
an account of its own in their JMAP session (`isPersonal: false`). The new
`urn:plmail:params:jmap:shared-mailbox` capability lists their rights, the owner and the addresses
they may write from. Every mail method checks the right it needs, as the web does. A share that is
taken away answers `accountNotFound`. Sending records the member as the writer, so on-behalf mail
carries them in `Sender:`. Push reaches every member who has not hidden the mailbox. No schema
change. [#1068](https://github.com/karatektus/pl_mail/issues/1068), step 1 of
[#598](https://github.com/karatektus/pl_mail/issues/598).
