<!-- highlight -->
**The Android app can sign in through the browser.** Its first screen offers **Sign in with your
browser**: the app opens this server's sign-in in a browser tab, you sign in as you do on the web —
password, two-factor, single sign-on — and confirm the device. The app then gets an app password of
its own, as after scanning a pairing QR code, with your keys when that browser had them open. No
second screen and nothing to copy. The pairing code goes back to the app bound to a secret only that
app holds, so another app catching the link cannot use it. No schema change.
[#950](https://github.com/karatektus/pl_mail/issues/950).
