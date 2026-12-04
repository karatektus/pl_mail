**Senders whose images you always show are the same in the phone app.** The trusted image senders
and the "Always show images" switch are reachable over JMAP (`urn:plmail:params:jmap:remoteimages`,
`TrustedImageSender/get` and `/set`), so trusting a sender on the phone loads its images in the
browser too, and the other way round. No schema change.
[#934](https://github.com/karatektus/pl_mail/issues/934).
