**Show images and Show as sent are kept for the message they were pressed on.** A message whose
images you showed opens with them next time, with **Block them again** under the body; one you
turned to **Show as sent** on a dark reading pane keeps opening on white until **Show dark** is
pressed on it. Per message, not per sender: the **Always** choices are still how a sender is kept.
Spam still never loads images on its own.

**Migration:** the upgrade adds two columns to `message`, `images_shown` and `shown_as_sent`, both
false. Postgres adds them without rewriting the table. [#1188](https://github.com/karatektus/pl_mail/issues/1188)
