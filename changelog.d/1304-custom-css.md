<!-- highlight -->
**CSS of your own.** **Settings → General → Custom CSS** takes CSS for the things no setting covers.
It applies to you alone, on every page but the one you edit it on, so that page is always the way
back. **Copy for AI** copies what an AI needs to write it: plMail's structure, your theme and the
CSS you have, and nothing of what your mail says. `@import` and `url()` are refused.
[#1304](https://github.com/karatektus/pl_mail/issues/1304).

**Administrators choose what new accounts look like.** **Admin → Default look → Use my look** copies
your theme, background, message list settings and custom CSS to every account made from then on.
Accounts that exist keep theirs, and **Reset to defaults** gives them the new default.
[#1304](https://github.com/karatektus/pl_mail/issues/1304).

**Migration:** one nullable column on `user` and one small table, `default_look`. It takes no time.
