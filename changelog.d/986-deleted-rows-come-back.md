**Conversations deleted quickly one after another no longer flash back into the list.** A list
refresh that had already left when the next delete started came back with the row still in it and
was drawn over the delete. Such an answer is dropped now, and the list is read again once the
delete has landed. No schema change. [#986](https://github.com/karatektus/pl_mail/issues/986),
reported by @wbilger.
