**IMAP accounts on NetEase 163, 126 and other Coremail servers can now open their folders.** Those
servers accept the login, then refuse to open any folder with `Unsafe Login` until the client has
identified itself. plMail now sends the standard IMAP `ID` command (RFC 2971) after logging in
whenever a server offers it, and carries on as before when a server declines it. No schema change.
[#1330](https://github.com/karatektus/pl_mail/issues/1330), by @geyonder.
