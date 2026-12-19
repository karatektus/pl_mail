**Shared mailboxes, first step: reading.** With team features on, **Admin → Team → Mailboxes** lists
every mailbox an administrator set up, and **Access** shares one with people or groups: Mail (Read or
Organize), Sending (none, on behalf, send as), Manage and Always visible, adding up across a
person's own row and their groups. A shared mailbox appears for its members under **Shared
mailboxes** in the sidebar, as an inbox of its own with its folders, and stays out of their unified
inbox. In this step members can read it — lists, folders, conversations, attachments and the
original — while everything that changes mail stays with the owner until the next steps. Team
features off pauses every share. The config backup carries them. See
[Mailboxes](docs/features/admin.md#mailboxes) and [Shared mailboxes](docs/features/mail.md#shared-mailboxes).
[#991](https://github.com/karatektus/pl_mail/issues/991), part of [#597](https://github.com/karatektus/pl_mail/issues/597).

**Migration:** adds the table `account_access`, empty.
