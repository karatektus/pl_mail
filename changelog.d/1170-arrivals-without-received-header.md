**Arrivals-only push notifications now work for mail with folded or missing Received headers.**
A message a provider delivered without a `Received:` header, or with its date folded across lines,
had no arrival recorded, so a JMAP push subscription with `arrivalsOnly` stayed silent for it. A folded
header is now unfolded before its date is read, and the arrival is recorded for any message a sync
stores, whichever headers it carries. No schema change.
[#1170](https://github.com/karatektus/pl_mail/issues/1170), by @montywei.
