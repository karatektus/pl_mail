**New events and new contacts can be kept out of plMail's own storage.** Settings → Calendars has
**Only save to synced calendars**, and Settings → Contacts **Only save to synced address books**.
Both are off unless you turn them on. While on, plMail's own calendars or address book are no longer
offered, and nothing new is saved there: not from the editor, an import, an address in a mail,
events found in mail, a booking page, the apps or a CalDAV client. If your default calendar does not
sync, you choose which one replaces it. Without a synced place that accepts changes, plMail says
what to connect instead of saving locally. What is already stored locally stays, and can still be
edited and exported. No schema change. [#912](https://github.com/karatektus/pl_mail/issues/912).
