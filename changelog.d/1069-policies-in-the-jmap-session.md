**The JMAP session reports what an administrator allows.** The new `urn:plmail:params:jmap:policies`
capability lists each feature switch and the rules for adding mailboxes, after the person's groups
are added up. The apps can then hide what the server would refuse. No schema change.
[#1069](https://github.com/karatektus/pl_mail/issues/1069), step 2 of
[#598](https://github.com/karatektus/pl_mail/issues/598).
