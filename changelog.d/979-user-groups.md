**Administrators can put people in groups, by hand or from single sign-on.** With team features on,
Admin → Team → Groups names groups and who is in them, picking members by searching for them, and
each person's edit form under Users has the same field for their groups. A group can instead follow
a group at the sign-in provider: Admin → SSO gets a **Groups claim** setting (or
`OIDC_GROUPS_CLAIM`), and every sign-in through the provider adds or removes the person to match it.
Groups are what shared mailboxes and policies will be given to later in v0.6.0; while team features
are off they are kept and give nothing. The config backup carries the groups and the two switches in
the Administration headings. See [Groups](docs/features/admin.md#groups).
[#979](https://github.com/karatektus/pl_mail/issues/979).

**Migration:** adds the empty tables `user_group` and `user_group_member` and the column
`oidc_config.groups_claim`, and turns `instance_features.id` into an identity column like every
other table's.
