**The Snoozed row appears in the sidebar as soon as you snooze something, without a reload.** The
sidebar kept its numbers up to date, but which rows it has was decided only when the page loaded, so
snoozing the first conversation left no way to reach it until you reloaded, and the row stayed
after the last one woke. The same held for a label made on the phone or found by a sync, and for a
mailbox shared with you. Every open tab now notices when a row comes or goes and redraws the
sidebar. A tab that was in the background while mail changed brings its counts up to date when you
come back to it, instead of waiting for the next change. Snoozing a single email from the email
list now brings the Snoozed row too. No schema change.
[#1142](https://github.com/karatektus/pl_mail/issues/1142).

**An open snoozed conversation says when it comes back.** A line under the subject reads "Snoozed
until" with the day and time, and offers **Change** and **Unsnooze**; the snooze button in the
toolbar is shown pressed. [#1142](https://github.com/karatektus/pl_mail/issues/1142).
