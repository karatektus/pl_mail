**Changing the sender to another account keeps a draft's attachments in the phone app.** JMAP
`Blob/copy` (RFC 8620 §6.3) copies attachments and uploads from one of your accounts into another
on the server, so a draft moved to another account takes its files along without the phone
downloading and uploading them again. No schema change.
[#940](https://github.com/karatektus/pl_mail/issues/940).
