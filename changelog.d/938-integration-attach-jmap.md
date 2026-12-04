**Attach a file from Nextcloud, Paperless or any other connection in the phone app.** The web
composer's "Attach from…" is reachable over JMAP (`Integration/browse` and `Integration/fetch`):
the app browses a connection's folders, and the server fetches the chosen file into the account,
so it is never downloaded to the phone first. `Integration/get` now also lists connections that
can only be attached from, marked with `canAttach` and `canUpload`. No schema change.
[#938](https://github.com/karatektus/pl_mail/issues/938).
