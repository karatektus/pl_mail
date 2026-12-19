<!-- highlight -->
**How large a message can be is now the sending account's to say, and the window tells you before
Send does.** plMail asks each account once a week, in the background, what it accepts: the `SIZE`
its SMTP server announces, Gmail's and Outlook's own SMTP servers for those accounts, the upload
limit of a JMAP server, and Microsoft's 4 MB for Outlook over Graph. Close to the limit, the compose
window shows "About 30 of 35 MB"; over it, **Send** says by how much and, for Outlook over Graph,
points at **Send over SMTP**. A mail server's own refusal for size now shows as **Not sent: too
large for this account**. The fixed 25 MB per file is gone: a file can be up to 150 MB, and Gmail
sends through its upload endpoint, a third smaller on the wire. No schema change.
[#1205](https://github.com/karatektus/pl_mail/issues/1205).

**Migration:** PHP in the image now takes uploads of up to `151M` (`post_max_size` `160M`). A
reverse proxy in front of plMail has to let request bodies that large through; nginx's
`client_max_body_size` defaults to `1m`, so set it to `160m` or more.
