**Print opens the print dialog again.** Since v0.1.16, Print in a message's menu opened the message
in a new tab and then did nothing: the page's own security policy refused the script that opens the
dialog. The policy now allows that one script, and still no other. No schema change.

**A printed table keeps its words whole.** A narrow column on the print page could break in the
middle of a word, so a heading read "Commi" over "t". A column is now at least as wide as its
longest word, and a table too wide for the paper is scaled down to fit. No schema change.
