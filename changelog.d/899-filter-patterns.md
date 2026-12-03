**Filters can match with `*`.** Three new conditions take a pattern in which `*` stands for any run
of characters: **From matches** (`invoice-*@example.com`), **Sender's domain matches**
(`*.example.com`, every subdomain) and **Subject matches** (`Order * shipped`). A pattern is held
against the whole value and ignores case. Over JMAP they are `fromAddressPattern`,
`fromDomainPattern` and `subjectPattern`. No schema change.
[#899](https://github.com/karatektus/pl_mail/issues/899), requested by @diegothewolf.
