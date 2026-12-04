**A dark theme reads mail on a dark sheet too.** The reading pane used to stay white in every theme.
Now a dark theme adapts each message the way the phone apps do: a message with no colours of its
own is drawn in the theme's text on the theme's sheet, and a designed one has its colours inverted
and its pictures turned back. **Show as sent** above
an adapted message shows it as it was sent. Settings → Appearance → Theme → **Dark reading pane**
turns it off for anyone who prefers mail as sent; it is on by default and changes nothing in a
light theme. Phone apps can read the new `darkReading` appearance property over JMAP.
[#230](https://github.com/karatektus/pl_mail/issues/230), asked for by @Erreur32.
