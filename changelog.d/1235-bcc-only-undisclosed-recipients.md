**Mail sent to Bcc only gets a To line.** With To and Cc left empty and everybody in Bcc, the mail
went out with no To header at all, which spam filters count against a mail. It now goes out with
`To: undisclosed-recipients:;`, as other mail programs send it, over SMTP and the Google and
Microsoft send APIs alike, and the copy in Sent shows the same. No schema change.
[#1235](https://github.com/karatektus/pl_mail/issues/1235), by @jeroenkool74.
