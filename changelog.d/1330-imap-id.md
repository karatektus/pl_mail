**IMAP accounts on NetEase 163, 126 and other Coremail servers can now open their folders.** Those
servers accept `LOGIN` and advertise `ID` (`X-CM-EXT-1`), then reject `SELECT` with `Unsafe Login`
unless the client identifies itself first. `ImapConnection` now sends an RFC 2971 `ID` command after
login whenever the server advertises `ID` or `X-CM-EXT-1`, ignoring a refused `ID` response while
keeping the connection usable. No schema change.
[#1330](https://github.com/karatektus/pl_mail/issues/1330), by @geyonder.
