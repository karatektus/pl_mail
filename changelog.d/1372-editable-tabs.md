**The built-in tabs can be renamed, described and removed, and the assistant sorts mail into them by
their descriptions.** Every tab is now a row of the reader's: Primary and the five Gmail tabs are
seeded for each reader, can be renamed or switched off like before, and can be deleted (Primary
stays). Each tab, built-in or the reader's own, takes a short description of what belongs in it.
When the assistant classifies a message it is shown the reader's enabled tabs with their
descriptions and answers with one of them; a filter or a drag still outranks its answer, and the
header rules still decide when they are sure. `app:ai:classify-backlog --reask` asks again for mail
that was already classified, so existing mail can be re-sorted after the descriptions change. JMAP's
`InboxTab/get` reports a renamed built-in's name.
[#1372](https://github.com/karatektus/pl_mail/issues/1372).

**Migration:** adds `inbox_category.description`, `provider_key` and `is_primary` and
`message.ai_category_tab_id` and `ai_tab_decides`, and seeds Primary and the five Gmail tabs as rows
for every reader. A reader's own tab with the same name as one of those is adopted rather than
duplicated. No mail moves until something classifies it again.
