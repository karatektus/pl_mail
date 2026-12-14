<!-- highlight -->
**A Microsoft account can send over Outlook's SMTP server instead of Microsoft Graph.** Microsoft
currently accepts mail that a personal outlook.com account sends through Graph, files it in Sent
Items and never delivers it, without a bounce; webmail and SMTP still deliver. The new **Send over
SMTP** switch on the account's row under Settings → Accounts sends that account's mail through
`smtp-mail.outlook.com` instead, signed in with the account's existing Microsoft sign-in. Graph stays
the default. Turning the switch on asks Microsoft once for permission to send over SMTP. Adding a
Microsoft account now ends with a warning that says so, and suggests a test mail.
[#1067](https://github.com/karatektus/pl_mail/issues/1067), reported in
[#1045](https://github.com/karatektus/pl_mail/issues/1045) by @cipriantudoran.

**Migration:** to offer the switch, add the delegated permission `SMTP.Send` (Office 365 Exchange
Online) to the Microsoft app registration. Nothing changes for an account until its owner switches
it on.
