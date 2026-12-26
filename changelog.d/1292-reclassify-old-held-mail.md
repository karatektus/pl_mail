**Sort recent mail again works for mail that waited for the assistant more than 24 days ago.** The
job stopped with a database error on a message that had been kept out of the tabs that long ago to
wait for the assistant, and the rest of its batch was not sorted either. Mail sorted again now shows
no queue time in Admin → Performance, and no longer counts there as shown before the assistant
answered when the first answer came in time. No schema change.
[#1292](https://github.com/karatektus/pl_mail/issues/1292).
