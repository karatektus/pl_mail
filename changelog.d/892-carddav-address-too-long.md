**A contact with an overlong address field no longer stops its whole address book syncing.** A
card whose street, city, region, postcode or country was longer than the 255 characters the column
holds failed its insert, and because the pull's contacts are written in one flush, the book's sync
died on that card and retried it until the queue gave up — one malformed address hid every other
contact's changes. The parts are now capped at the column's length, as every other field on the
card already was.
[#892](https://github.com/karatektus/pl_mail/issues/892)
