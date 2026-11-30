**A folder emptied by moving its mail to another folder is no longer refused on every sweep.**
Moving most of a large folder elsewhere from another client tripped the guard against mass
disappearances, although every message was still in the folder it moved to. The folder was refused
at every sweep, it went on showing the moved mail, and mail moved or deleted in any other folder of
that account was no longer noticed either. Only messages with no other copy count towards the guard
now. No schema change. [#845](https://github.com/karatektus/pl_mail/issues/845).
