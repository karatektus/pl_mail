**Filters can test any header.** A new **Advanced** part at the end of the condition list holds
**Mailing list is**, **Header contains** and **Header matches**: name a header such as
`Delivered-To` or `X-Original-To` and test that it is there, that it contains some text, or that it
fits a pattern — the way to tell apart mail sent to different aliases of one address. JMAP
`Email/query` now accepts RFC 8621's `header` condition as well, and `headerPattern` as a plMail
extension. No schema change.
[#903](https://github.com/karatektus/pl_mail/issues/903), requested by @diegothewolf.
