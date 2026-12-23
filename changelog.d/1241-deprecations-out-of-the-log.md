**The log is no longer filled with deprecation notices.** Since the update to Twig 3.29 every page
with a mail list wrote dozens of `User Deprecated` lines to the container's log, and Doctrine added
its own, enough to bury a real error in a log collector that counts everything on stderr. The calls
they were about are fixed, across templates, queries, mappings and configuration, so an update of
Twig, Doctrine or Symfony does not break on them later. No schema change.
[#1241](https://github.com/karatektus/pl_mail/issues/1241), reported by @worldofgeese.
