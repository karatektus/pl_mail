**A message the composer cannot encrypt or sign now says why instead of doing nothing.** When the
encryption step refused a send, for instance because the keys were locked in that browser, the
composer failed while clearing its status line and never showed the reason: Send did nothing and
nothing reached the server. The reason is shown again. No schema change.
[#841](https://github.com/karatektus/pl_mail/issues/841).
