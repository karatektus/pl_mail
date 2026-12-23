**An event with a time but no time zone is shown at that time.** A 09:00 appointment that an app, an
`.ics` file or a CalDAV server gave no zone was read as UTC, so it stood at 10:00 or 11:00 in Berlin,
rang then too, and went back to the server as a UTC time. It is 09:00 on your calendar's clock now,
stays 09:00 through summer time and when you change your time zone, and is synced without a zone as
it came. Events that name Outlook's own zones ("W. Europe Standard Time") show their zone. The
update reads calendars with such events again in full, once.
[#1133](https://github.com/karatektus/pl_mail/issues/1133).
