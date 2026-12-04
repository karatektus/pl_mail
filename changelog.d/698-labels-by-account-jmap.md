**The phone app can list labels under each account, as the web does.** The JMAP Session tells an
app whether labels are listed by account (`labelsByAccount` in `urn:plmail:params:jmap:listview`),
and `Mailbox/set` renames a label for one account alone with `"plmail:renameScope": "account"`,
splitting it off or joining the label that already has the name, like the pencil under an account.
No schema change. [#698](https://github.com/karatektus/pl_mail/issues/698).
