**Organisation sign-ins.** Under Admin → Team → Organisation sign-ins, an administrator stores a
Microsoft 365 app registration or a Google Workspace service account once. plMail will reach that
organisation's shared mailboxes with it, so the people who use them need no Microsoft or Google
account. **Test** checks the credentials against a mailbox address. Secrets are stored encrypted,
and the config backup carries them. Adding the mailboxes themselves follows in
[#1084](https://github.com/karatektus/pl_mail/issues/1084) and
[#1085](https://github.com/karatektus/pl_mail/issues/1085).
[#1083](https://github.com/karatektus/pl_mail/issues/1083), part of
[#599](https://github.com/karatektus/pl_mail/issues/599).
