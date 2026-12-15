**The stopgaps from before mail was kept once per email are gone.** Since v0.4.1 an email with
copies in several folders is one message, and a copy another client moves is recognised where it
lands. The older repairs that probed the server for moved mail and collected duplicates left
behind by moves have been removed, and so have the message columns they worked on.

**Migration:** the upgrade drops `message.mailbox_id`, `message.imap_uid` and
`message.copies_confirmed_at`, and refuses to run on an install that still holds mail stored before
v0.4.1 that is not sized or merged yet: copies in synced folders with no recorded size, or messages
stored twice that the merge job would fold. The container then stops with a message saying how
many of each there are. Go back to the previous release, let every synced folder sync once, and
upgrade again. An install that has run v0.4.1 or later for a while has done this already.
[#434](https://github.com/karatektus/pl_mail/issues/434)
