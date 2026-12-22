**Every dependency is up to date, and PHP carries the December 2026 security fixes.** The image now
runs PHP 8.4.29, which closes the vulnerabilities PHP published on 17 December, and a build with an
older PHP is refused. Symfony moves to 8.2, and the libraries behind encryption, S/MIME, PDF signing
and the recipient field to their current versions. pgvector in the bundled Postgres image is 0.8.7.
Two-factor sign-in takes the fixes of its library: the code now has to be entered within five
minutes of the password, or the sign-in starts over. No schema change.
[#1241](https://github.com/karatektus/pl_mail/issues/1241).
