**Administrators can decide which features people may use.** With team features on, Admin → Team →
Policies sets a value for everyone and lets a group or one person have their own: whether people may
add their own mailboxes (yes, only at chosen domains, or no), whether through Google or Microsoft
sign-in, how many, and switches for the AI assistant, rules, own templates, labels, encryption,
integrations, calendar/contacts/tasks and editing the signature. Among several groups the most
permissive value wins; a value for the person wins over their groups. "Explain for" and each
person's edit form show what every policy comes to and where it comes from. A switched-off feature
is refused by the server as well, on the web and over JMAP, and its settings pages and buttons are
gone. While team features are off no policy applies. The config backup carries the policies. See
[Policies](docs/features/admin.md#policies). [#596](https://github.com/karatektus/pl_mail/issues/596).

**For app developers:** a method of a feature switched off for the signed-in person answers
`forbidden`; `Mailbox/set` refuses creating, renaming and deleting labels per object while labels
are off, and `Identity/set` refuses a signature while editing it is off.

**Migration:** adds the empty table `policy_setting`.
