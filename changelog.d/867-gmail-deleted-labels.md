**A label deleted in Gmail is taken off the mail in plMail too.** plMail kept the Gmail id of a
label deleted there, so filing mail under it from plMail sent Gmail an id it no longer knew, and
the mail Gmail had unfiled stayed under the label here. At the next sync the label now loses that
id and comes off that account's mail, as Gmail did; the empty label stays for you to delete, and
filing mail under it makes it in Gmail again. No schema change.
