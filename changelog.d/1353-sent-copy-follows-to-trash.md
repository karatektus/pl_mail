**A reply you send and then delete with its conversation leaves Sent on the server too.** On an
IMAP account, plMail only learns where its copy in Sent is on the next sync of that folder. A
conversation deleted before then went to Trash without that reply, which stayed in Sent on the
server, in every other mail program and on the next device to sync the account. The Sent copy now
follows the conversation into Trash as soon as the sync finds it, and so does the second copy some
providers file of everything they send. No schema change.
[#1353](https://github.com/karatektus/pl_mail/issues/1353), reported by @NicoKarasch.
