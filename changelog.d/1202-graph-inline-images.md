**An image inside the text of a Microsoft 365 mail shows, also when it is the only attachment.**
Microsoft reports such a mail as having no attachments, so plMail did not ask for any and the image
stayed a blank rectangle. It now asks whenever the text embeds an image. Mail already received is
repaired by the new task `graph-inline-images` under Admin → Backfills. No schema change.
[#1202](https://github.com/karatektus/pl_mail/issues/1202).
