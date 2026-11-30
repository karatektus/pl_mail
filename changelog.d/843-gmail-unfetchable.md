**A Gmail import no longer gives up on mail because Google refused the request.** Any answer plMail
did not know, a rejected sign-in token (401) included, counted as "this message is gone", and the
message was never asked for again while the import reported itself complete. Only 404 and 410 count
as gone now. A rejected token is replaced and the mail asked for again; a sign-in that stays refused
fails the job without recording anything; any other answer is asked for five times over two and a
half hours first. A message with a broken character in it is stored instead of skipped.
`app:gmail:skipped` shows what Google answered. Mail skipped before the update stays skipped: if
`app:gmail:skipped <account>` lists messages Gmail "could not return", run it with `--forget` to
have the mailbox listed and that mail asked for again. Adds one nullable column. Reported by @benwmerritt
in [#843](https://github.com/karatektus/pl_mail/issues/843).
