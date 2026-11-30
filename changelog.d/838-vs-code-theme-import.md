**Use your VS Code colour theme in plMail.** Open Settings → Appearance and choose **Import
theme** to apply the colours from a VS Code theme file to the interface. With **Dark reading
pane** on **Follow theme**, a dark palette is the sheet mail is read on too; with **Always light**,
or with a light palette, mail opens on the light sheet. Your palette travels with your appearance
export, and picking a built-in theme brings back its colours.
[#838](https://github.com/karatektus/pl_mail/issues/838)

**Migration:** adds the nullable `user.appearance_palette` column; existing accounts need no
backfill. No deployment change.
