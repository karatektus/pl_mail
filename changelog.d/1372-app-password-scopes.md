**App passwords can be limited to reading, sending or deleting.** Creating an app password now
asks which of three scopes it carries: `read` (the base), `send` and `delete`. JMAP refuses any
method the password's scopes do not cover, and CalDAV refuses writes and stops advertising write
privileges for a password that does not hold every scope. A stored value plMail does not recognise
grants nothing. The settings page lists each password's scopes.
[#1372](https://github.com/karatektus/pl_mail/issues/1372).

**Migration:** adds a `scopes` jsonb column to `api_token` and gives every existing app password
all three scopes, so clients that sync today keep working unchanged.
