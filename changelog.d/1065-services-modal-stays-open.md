**The account services modal stays open after a switch.** Switching receiving, sending, calendar,
contacts or tasks in **Settings → Accounts** closed the modal at once, so changing two of them
meant opening it again for each. It now stays open and shows the new state, including the "Remove
synced mail" action that appears while mail is off, and closes only through **Done**, Esc or a
click outside. Removing synced mail keeps it open too. No schema change.
[#1065](https://github.com/karatektus/pl_mail/issues/1065).
