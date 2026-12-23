**Apps can follow the web's Reply all, and offer a typed catch-all address.** Over JMAP, `Email/get`
answers `replyAllCc`, the people a reply-all copies in, so an app shows Reply all exactly where the
web does. The account's mail capability lists its `catchAllDomains`, so an app's From picker can
let you type an address at one of them. No schema change.
[#1251](https://github.com/karatektus/pl_mail/issues/1251),
[#1173](https://github.com/karatektus/pl_mail/issues/1173).
