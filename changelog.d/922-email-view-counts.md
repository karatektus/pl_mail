**With conversation view off, switching inbox tabs on a large mailbox is fast again.** The tab
strip's counts and the email list found the Inbox, and left out the bin, through a test that
Postgres ran once for every email the reader has: about 0.35 s per count on a mailbox of 436,000
messages, run several times per click. They now look up the Inbox and Trash labels first and read
only the mail filed under them, which takes under a millisecond on the same mailbox. Conversation
view was not affected. [#922](https://github.com/karatektus/pl_mail/issues/922), reported by
@grzywek and @robertobasile84.

**plMail turns Postgres's JIT compiler off for its own database.** A stock Postgres compiled the
list counters on every click, because their cost estimate is high while they return a few rows: on
one install that was 313 ms of a 558 ms count. The update sets `jit = off` on the database plMail
runs in, which needs no change to your compose file and covers a database server you run yourself.
If plMail's database role does not own the database, the migration leaves the setting alone and says
so in its output; set it yourself with `ALTER DATABASE <name> SET jit = off` to get the same
speed-up. [#922](https://github.com/karatektus/pl_mail/issues/922).
