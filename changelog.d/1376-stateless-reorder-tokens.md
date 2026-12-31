**Reordering and unlocking still work on a page left open across a restart.** Dragging accounts,
inbox tabs, unified inboxes, filter rules or task lists into a new order, unlocking the keyring, the
live filter count, the admin AI warm-up and an integration's browser sign-in were refused after the
server restarted, until the page was reloaded. Their tokens are now checked like the page's other
ones. No schema change. [#1376](https://github.com/karatektus/pl_mail/issues/1376).
