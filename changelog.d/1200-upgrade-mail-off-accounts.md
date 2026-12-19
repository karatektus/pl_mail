**An account kept only for its calendar no longer holds back the upgrade past v0.5.0.** The upgrade
waited for every copy in a synced folder to have its size, and counted the folders of accounts with
Mail switched off too. Those are never synced, so it waited for good and refused to start. It now
counts only accounts whose mail is on. No schema change.
[#1200](https://github.com/karatektus/pl_mail/issues/1200).
