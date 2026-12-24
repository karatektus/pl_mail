**A user no longer ends up with two default "Personal" calendars.** When two requests or commands
set up a user's calendars at the same moment, each could create its own default calendar, and its
own calendar for the same mail account. The second now waits and uses the first one's. Calendars
that exist twice already are left as they are, because either may hold events. Opening tasks for the
first time in two places at once no longer fails with an error either. No schema change.
[#1273](https://github.com/karatektus/pl_mail/issues/1273).
