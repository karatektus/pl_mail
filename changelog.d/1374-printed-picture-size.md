**Printing a newsletter no longer leaves large blank gaps.** The print view had the same fault as
the reading pane in [#1362](https://github.com/karatektus/pl_mail/issues/1362): it ignored a
picture's declared height, so each 1x1 spacer printed as a blank square as wide as the mail. It now
draws pictures in the size their sender declared, with the same rule as the reading pane, before the
print dialog opens. No schema change. [#1374](https://github.com/karatektus/pl_mail/issues/1374)
