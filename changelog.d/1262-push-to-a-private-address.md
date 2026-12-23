**An install on a private address no longer asks Microsoft and Google for push every hour.** They can
never call back an address like `https://mail.lan` or `https://10.0.0.5`, but plMail offered it for
every calendar at each run and logged every refusal. Such an address now counts as not set up, and
one Microsoft says it cannot resolve is left alone for a day. No schema change.
([#1262](https://github.com/karatektus/pl_mail/issues/1262))
