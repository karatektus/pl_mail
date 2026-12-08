<!-- highlight -->
**Administrators can set up mailboxes for people.** With team features on, each person's page in
Admin → Users has a Mailboxes card: Add mailbox sets one up for them with the usual account form.
It shows up for them without any setup, nobody sees its stored password, and they cannot remove it,
only hide it; they keep its nickname, colour, sender name and signature. Its server settings are
theirs to change only where the new policy "Change server settings of managed mailboxes" is on (off
by default). A managed mailbox does not count against Maximum mailboxes and is not refused by Add own
mailboxes. With team features off it is an ordinary mailbox. See
[Mailboxes for a person](docs/features/admin.md#mailboxes-for-a-person).
[#988](https://github.com/karatektus/pl_mail/issues/988).

**A mailbox can be hidden.** The eye on a managed mailbox's row in Settings → Accounts puts it away:
it keeps syncing, and leaves the sidebar, the lists and their counts, search, the senders in Compose
and new-mail notifications. The same eye shows it again. The config backup carries both flags. See
[Managed and hidden mailboxes](docs/features/accounts.md#managed-and-hidden-mailboxes).

**An account's row in Settings → Accounts has room for its name again.** The row had grown a
button per setting. It now shows the colour as the dot in front of the name (press it to change the
colour), the badges in full, one line of detail, and three controls: the services switch, hide/show
where it applies, and a ⋯ menu with the rest — make primary, nickname, sync interval, edit, folders,
reconnect, the provider switches and remove. See
[The account list](docs/features/accounts.md#the-account-list).

**For app developers:** `urn:plmail:params:jmap:account` now also carries `managed` and `hidden`.
An app offers no way to remove a managed account, and leaves a hidden one out of what it lists and
notifies about.

**Migration:** adds the columns `managed` and `hidden` to `account`, both false.
