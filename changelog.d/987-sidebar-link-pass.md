**Pages no longer freeze for seconds with many labels and folders in the sidebar.** Each sidebar
link that appeared started a pass over every link, so the work grew with the square of the rows:
with 74 labels and several accounts' folders a page load held the tab for about seven seconds.
It runs once for all of them now. No schema change.
[#987](https://github.com/karatektus/pl_mail/issues/987), reported with the fix by @wbilger.
