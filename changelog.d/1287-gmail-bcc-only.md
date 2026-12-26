**A mail with only Bcc recipients sends from a Google account again.** Since 0.6.0 such a mail was
written with `To: undisclosed-recipients:;`, and Gmail's send API refuses any empty group in To with
"Invalid To header", so the send failed. The API now gets the mail without that line, and Gmail
writes the same `To: undisclosed-recipients:;` itself, so the recipients see what
[#1235](https://github.com/karatektus/pl_mail/issues/1235) asked for.
Mail that goes out over SMTP, Microsoft Graph or JMAP, and a signed or encrypted mail from a Google
account, keep the line as before. No schema change.
[#1287](https://github.com/karatektus/pl_mail/issues/1287), by @jeroenkool74.
