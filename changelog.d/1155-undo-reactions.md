**A reaction can be taken back for a few seconds, as in Gmail.** It is held for the same ten
seconds as a written mail, and the toast after reacting has an Undo. An app takes it back with
`Email/unreact`; `Email/react` now answers how long Undo may be offered (`undoWindow`). JMAP method
errors now carry their `description`, so the apps can show why a reaction was refused.
[#1155](https://github.com/karatektus/pl_mail/issues/1155).
