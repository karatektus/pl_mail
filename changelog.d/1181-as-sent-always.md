**A sender's mail can stay as it was sent on a dark reading pane.** Once **Show as sent** is
pressed, the row above the message offers **Always show** the sender, or everyone at its domain,
**as sent**; their mail then opens on white from the start, with **Stop showing as sent** beside the
line that says so. The list is under Settings → Reading & writing → Reading → **Shown as sent**,
where addresses, patterns and domains can also be typed in. It is kept apart from the image
allowlist: trusting a sender's images does not show it as sent, nor the other way round.

**Migration:** the upgrade renames `trusted_image_sender` to `sender_exception` and gives every
entry a purpose, `images` or `as_sent`; every existing entry becomes an `images` one, so nobody's
allowlist changes. [#1181](https://github.com/karatektus/pl_mail/issues/1181)
