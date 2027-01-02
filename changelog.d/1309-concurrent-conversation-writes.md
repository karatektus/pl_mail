**A conversation changed from two places at once keeps the right labels, unread state and
counts.** When a filter or a sync changed a conversation while somebody was working on it, the
second change could fail with `duplicate key value violates unique constraint
"thread_count_state_pkey"`, which made a Gmail import skip the message, or leave a badge one off
until the next recount. Older races of the same kind were fixed with it: a reply arriving while
its conversation was being deleted could leave the conversation in the bin with new mail in it,
missing from the Inbox; a conversation marked read while a reply arrived could stay read; and
two labels changing at once could take a label off a conversation that still had it. Changes to
one conversation now take turns, and the database works out the conversation's labels, unread
count and last activity from its emails itself. Changes to different conversations no longer
wait for each other on the account's badge counts.
[#1309](https://github.com/karatektus/pl_mail/issues/1309), reported by @tmdrtmdr.

**Migration:** adds the `mail_count_delta` table and the `mail_count_now` view, replaces the
counter and bin triggers, and adds `app:mail:fold-counts`, which the scheduler runs every
minute. Nothing is counted again while it runs. Values that were already wrong are put right the
next time their conversation changes, or for every account at once with `app:mail:recount`.
