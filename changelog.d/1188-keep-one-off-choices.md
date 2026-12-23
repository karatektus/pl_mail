**Show images is a small link above the message now, beside Show as sent, and works the same way.**
The bar with the blocked pictures' count is gone, and so are the lines under the message. The arrow
beside the link opens a menu with **Always show images from** the sender or its domain, or **Stop
always showing images**. When you scroll down, both links move beside the message's date.

**Both are kept for the message they were pressed on.** A message whose images you showed opens with
them next time, until you press **Block images**; one you turned to **Show as sent** on a dark
reading pane keeps opening on white until **Show dark**. **Block images** and **Show dark** are kept
too, also for a sender you always show. Per message, not per sender: the **Always** choices are still
how a sender is kept. Spam still never loads images on its own.

**In a shared mailbox these choices are each member's own**, and members can use them: the
**Always show images** buttons answered a member with an error before.

**Migration:** the upgrade adds an empty table, `message_display_choice`.
[#1188](https://github.com/karatektus/pl_mail/issues/1188)
