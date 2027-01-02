**Connecting another Microsoft account now asks which account to sign in with.** Previously,
plMail redirected to Microsoft without `prompt=select_account`, so adding a second Outlook or
Hotmail account (or reconnecting one) silently reused whichever Microsoft account was already
signed in in the browser. Connecting OneDrive asks the same way, and reconnecting an account
opens the picker on that account. No schema change.
[#1334](https://github.com/karatektus/pl_mail/issues/1334), by @geyonder.
