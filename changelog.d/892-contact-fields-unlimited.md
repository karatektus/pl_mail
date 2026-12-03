**A contact with a long field no longer stops its whole address book syncing.** A card whose street,
city, name, job title, phone number or other text was longer than plMail's column for it (255
characters for most) failed its insert, and because a pull's contacts are written in one flush, the
book's sync died on that card and retried it until the queue gave up. These fields have no length
limit any more, so the card imports as it is. Cutting the value to fit was not an option: plMail
would have sent the shortened value back to the server the next time the contact was edited.
[#892](https://github.com/karatektus/pl_mail/issues/892), reported by @ccarpo.
