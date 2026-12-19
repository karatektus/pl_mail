<!-- highlight -->
**Choose how long a sent mail can be undone.** Settings → Reading & writing → Compose → Undo send
offers Off, 5, 10, 20 or 30 seconds; ten stays the default, so nothing changes unless you pick
another. Undo is offered for two seconds less than the hold, as before, and Off sends at once with
no Undo. Reactions are held for the same time. The setting is in the settings search, travels in a
configuration backup, and reaches the apps as `undoSendSeconds` in JMAP Preferences. No schema
change. ([#1228](https://github.com/karatektus/pl_mail/issues/1228)).
