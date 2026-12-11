**Every route and JMAP method is now tested against access it shouldn't give.**
`tests/Security/AccessSweep` calls each one as people with no right to a mailbox's things: a
stranger, an administrator, and a member with Read only. They must be refused. Lists, searches,
counts and exports must show the stranger and the administrator nothing of the mailbox. No mail was
reachable by anyone it shouldn't be. Three answers came in the wrong order and are fixed: a thread
summary and a message translation said "switched off" before checking whose the conversation was,
and adding an address to a contact checked the address before whose contact it was.
[#1091](https://github.com/karatektus/pl_mail/issues/1091).
