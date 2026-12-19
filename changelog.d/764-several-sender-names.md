<!-- highlight -->
**One address, several sender names.** Under each address in **Settings → Aliases**, **Add name**
gives it another name to send under, and the From menu lists the address once per name: "A" one day
and "Arnaud" the next, without renaming anything. A draft remembers the name it was written under,
and apps see each name as an identity of their own. See
[The name an address sends under](docs/features/accounts.md#the-name-an-address-sends-under).
[#764](https://github.com/karatektus/pl_mail/issues/764).

**Migration:** adds the column `email_alias.other_names`, empty for every existing address.
