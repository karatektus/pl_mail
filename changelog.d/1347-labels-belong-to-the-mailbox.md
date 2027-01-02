**Every mailbox has its own labels and filters, shared or not.** Sharing a mailbox used to move its
labels and filters from its owner to the mailbox, and a label used on several accounts was split in
two on the way. Now every mailbox owns its labels and filters from the start, so sharing one moves
nothing. A filter for every account is a copy in each mailbox that remembers the filter it came
from, and a mailbox you add later gets its copies when you add it. A label that is on no mail yet
stays yours. [#1347](https://github.com/karatektus/pl_mail/issues/1347), proposed by @tmdrtmdr.

**Labels from several mailboxes are one row.** The Labels section lists every label name once,
across your accounts and the shared mailboxes you put in your inbox, and the row opens and counts the
mail of all of them. **Settings → Labels → Labels in the sidebar** now offers **Together**, **Apart**
(each mailbox's labels with its name) and **By account**. A row's pencil gives it a colour of your
own or hides it from your list without changing the mailboxes' labels, and **Show its labels with
yours** keeps a shared mailbox's labels out of your rows. The apps get the rows as LabelGroup objects. **Label as** a row puts each mailbox's own label on its
mail, making it in a mailbox that has none, and **Move to** a row moves mail to each mailbox's own
folder, asking before it makes a folder on an IMAP or Outlook mail server.

**Migration:** the first run of the one-time repairs after the update (`app:upgrade:run`, every ten
minutes) gives every mailbox its own labels and filters, the way sharing did: a label used on several
accounts is split into one per mailbox, each with its mail, and a filter for every account is copied
onto each mailbox. It cannot be undone. A backup written before the update is restored the same way.

A filter is ticked for the mailboxes it runs on instead of naming one account: it runs as a copy on
each, filing into that mailbox's own label of the same name, and saving, unticking or deleting the
filter keeps the copies in step. The filter list says where each one runs.
