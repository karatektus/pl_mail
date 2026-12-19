**Assignment, presence and organisation templates over JMAP.** On a shared mailbox, the apps can
give a conversation to someone (`Thread.assigneeId`) and report who has it open
(`Thread/set presence`, `Thread.presence`). They can show who wrote a draft (`Email` `writers`), and
the session lists the people on the mailbox. `Template/get` includes the organisation's templates,
read-only, even when the person's own templates are switched off. No schema change.
[#1070](https://github.com/karatektus/pl_mail/issues/1070), step 3 of
[#598](https://github.com/karatektus/pl_mail/issues/598).
