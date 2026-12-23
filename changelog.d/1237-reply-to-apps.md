**The apps can use the default Reply-To too.** JMAP identities carry it as `replyTo`, writable with
`replyToInherited` the way `bcc` is, and a draft written in an app keeps its Reply-To. See
[Building a client](docs/CLIENT_DEVELOPMENT.md#identities-reply-to).
[#1237](https://github.com/karatektus/pl_mail/issues/1237).
