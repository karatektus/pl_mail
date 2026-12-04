**Save an attachment to Paperless, Nextcloud or any other connection from the phone app.** The
web's "Save to…" is reachable over JMAP (`urn:plmail:params:jmap:integrations`, `Integration/get`
and `Integration/upload`): the app names a connection and an attachment, and the server uploads
it, so the file never travels through the phone. Every provider that can take an upload works. No
schema change. [#936](https://github.com/karatektus/pl_mail/issues/936).
