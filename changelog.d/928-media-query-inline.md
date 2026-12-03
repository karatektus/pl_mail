**HTML mail no longer shows its phone layout on a wide screen.** Newsletter templates often write
their screen-size rules without a space (`@media(max-width:620px)`), and such a mail had those rules
applied everywhere: phone-only buttons appeared, side-by-side cards stacked at full width and some
headings ran one letter per line. They now apply to no screen, as in other web mail, and an upgrade
task cleans the mail already received the same way. No schema change.
[#928](https://github.com/karatektus/pl_mail/issues/928).
