**Custom logos are no longer looked for in their pre-v0.4.4 place.** v0.4.4 moved uploaded logos
from `var/custom-logos/` to `var/uploads/custom-logos/` and moved any left behind the first time
they were needed; that one-off move is gone.

**Migration:** an install upgrading from v0.4.3 or earlier straight to this release loses a custom
logo still in `var/custom-logos/`: upload it again under Settings → Appearance, or upgrade to
v0.5.0 first and open the web app once. [#605](https://github.com/karatektus/pl_mail/issues/605)
