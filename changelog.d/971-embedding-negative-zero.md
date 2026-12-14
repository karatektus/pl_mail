**Search by meaning indexes mail again when the embedding model returns a negative zero.** A vector
component of `-0` was written to the database as a bare `-`, which PostgreSQL refuses, so the
message was never indexed, and a backfill chunk holding one stored nothing and reported that the
host had answered nothing. A tiny component such as `1.0e-10` was stored a billion times too
large. Both are written correctly now. No schema change.
[#971](https://github.com/karatektus/pl_mail/issues/971), reported with the fix by @DiegoTheWolf.
