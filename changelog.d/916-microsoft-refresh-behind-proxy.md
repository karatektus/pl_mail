**Microsoft accounts no longer stop refreshing behind a reverse proxy.** The worker sent
`http://localhost` as the redirect address with every token refresh, and Microsoft refused it with
AADSTS50011 although signing in had worked. Workers and console commands now build addresses from
the public address chosen during setup, unless `DEFAULT_URI` is set.
[#916](https://github.com/karatektus/pl_mail/issues/916).
