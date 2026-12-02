**A task changed on the phone or by a sync shows in the open tasks pane straight away.** The pane
only redrew itself after a change made in that tab, so a task finished in a phone app, or brought in
from Microsoft To Do or a CalDAV server, stayed on screen until the pane was opened again. Every
change to a task or a list now tells the user's open tabs, and the pane reloads, keeping its place
in the list. It waits while the task dialog is open or something is being typed into the pane, and
does not reload for a change the same tab just made. No schema change, no deployment change.
[#884](https://github.com/karatektus/pl_mail/issues/884).
