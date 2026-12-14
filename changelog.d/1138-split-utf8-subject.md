**Mail subjects keep characters split across encoded words.** Some senders fold a long subject in
the middle of a UTF-8 character, so each piece is invalid on its own and a Korean subject came out
garbled. Newly received mail now shows the original text when the pieces form valid UTF-8
together; mail already received keeps its subject. No schema change.
[#1138](https://github.com/karatektus/pl_mail/issues/1138), by @lawcroach-afk.
