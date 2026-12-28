**Old IMAP and POP3 mail without a readable date no longer lands at the top of the inbox, dated
today.** A message with no `Date:` header, such as a sent copy, was dated the moment plMail fetched
it, and so was one whose date was in a shape the parser did not read (`Pacific Daylight Time`, an
offset without its sign); one in C's asctime shape (`Tue Dec  6 07:13:28 2011`) was put in the
current year. Those shapes are read now, and a message that still gives no date is dated by its
topmost `Received:` header, then by when the IMAP server says it arrived, and only then by the
fetch. Mail already stored is dated again by `app:backfill message-dates` (or Admin → Backfills),
which reads only the messages whose date was missing or unusual. No schema change.
[#1320](https://github.com/karatektus/pl_mail/issues/1320), reported by @benooye.
