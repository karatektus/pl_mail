TITLE: A label deleted in Gmail keeps its Gmail id in plMail

### What happened

`GmailLabelSyncer::sync()` adds labels from `labels.list` and renames them (RemoteLabelLinker, #691), but never notices a label that is no longer in the list. A label deleted in Gmail therefore keeps its `gmailLabelId` on its binding for good.

Filing mail under that label from plMail then goes through `ApplyGmailLabelsHandler::ensureRemoteLabel()`, which returns the stored id because it is not null, and sends Gmail an id Gmail has deleted, instead of creating the label again as it does for a label that has no id.

Exchange already handles this: `GraphFolderSyncer` clears `graphFolderId` on any binding whose folder is gone, and keeps the label because mail may still be filed under it locally. Gmail has no such step.

### How to make it happen again

1. Connect a Gmail account that has a label, say `Receipts`, and let it sync.
2. Delete `Receipts` in Gmail's web interface.
3. Let plMail sync again. The `Receipts` binding still carries the old `Label_…` id.
4. Put a conversation under `Receipts` in plMail. The label change goes to Gmail with the deleted id, and the label is not created again in Gmail.

### plMail version

0.4.5, and reproduced in the code on `milestone/v0.5.0` (c9a7c9dd)

### Mail provider

Gmail

### Installed with

Docker Compose

### Logs or screenshots

None needed; the steps above reproduce it.
