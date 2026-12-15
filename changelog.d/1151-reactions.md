<!-- highlight -->
**Gmail reactions show on the message they react to, and you can send them.** A reaction from
Gmail used to arrive as a mail of its own with a big emoji and an "attachment" chip. Now it is a
small chip under the message it answers, with the names of the people who chose that emoji. To send
reactions yourself, switch on **Settings → Reading & writing → Reading → Reactions**. It is off by
default, and while it is off there is no button for it on the web or in the apps. A reaction is
sent as a reply to everybody on the message, in the format Gmail reads; other mail programs show it
as a short mail. Phone apps get it through `urn:plmail:params:jmap:reactions` (`Email/react`, and
`reactions`/`canReact` on `Email/get`). Reactions that arrived before the update are recognised by
an upgrade task, also available as `app:backfill reactions`. Outlook reactions are not read yet.

**Migration:** adds the nullable column `message.reaction`.
[#1151](https://github.com/karatektus/pl_mail/issues/1151).
