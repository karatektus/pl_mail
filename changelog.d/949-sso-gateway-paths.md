**The guide to running behind a reverse proxy covers SSO gateways.** With Pangolin, Authentik or
Authelia in front of the whole host, the Android app, calendar apps and provider push only ever
reached the gateway's login page.
[Behind a reverse proxy](docs/install/reverse-proxy.md#behind-an-sso-gateway) now lists the paths
to let through, what already protects each of them, and the settings for Pangolin, Authentik and
Authelia. Documentation only. [#949](https://github.com/karatektus/pl_mail/issues/949).
