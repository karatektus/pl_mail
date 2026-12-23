**HTML mail built for the phone first shows its desktop layout on a wide screen, and stays as it was on
the phone.** Some newsletter templates lay out for the phone and switch their desktop layout on with
a minimum-width screen rule (`@media screen and (min-width:640px)`). plMail left every such rule out,
so the reading pane showed the phone layout on a desktop as well: side-by-side columns stacked and
buttons were pushed to one side. Those rules are now kept on the elements they are for and applied
by the browser where the reading pane is that wide, as in other web mail. The backfill task
`safe-html-wide-screen-media` cleans the mail already received the same way. No schema change.
[#1191](https://github.com/karatektus/pl_mail/issues/1191).
