**Japanese mail from Gmail is readable again.** Gmail sends a mail written in ISO-2022-JP or
Shift_JIS already converted, but still labelled with its old character set, and plMail converted it
a second time: the text was stored as question marks and half-width katakana. Some Chinese and
Korean mail was affected the same way. The text is now stored as Gmail sends it. Mail already
received is repaired by the new task `gmail-charset` under Admin → Backfills, which fetches those
messages from Gmail again. No schema change.
[#1234](https://github.com/karatektus/pl_mail/issues/1234).
