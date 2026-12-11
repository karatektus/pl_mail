**Microsoft 365 shared mailboxes without anybody's sign-in.** On a person's page under Admin →
Users, **From an organisation sign-in** now also adds a Microsoft 365 mailbox through an app-only
app registration. plMail reaches it under `/users/{address}` in Microsoft Graph instead of a
person's `/me`, and reads its inbox before saving. Calendars and contacts follow the app's
permissions. Microsoft To Do and Send over SMTP are not offered, since both belong to a person. No
schema change.
[#1085](https://github.com/karatektus/pl_mail/issues/1085), part of
[#599](https://github.com/karatektus/pl_mail/issues/599).
