**Send no longer says a reply "has no text" when the text is right there above the quote.** The
folded quote under a reply was a box the cursor could get into, in front of its "show quoted text"
button, most easily after deleting the quote or the empty line above it, and whatever was typed or
pasted there went into the box. Send leaves the quote out when it checks for text, so it left those
lines out too. The folded quote is now one block the cursor cannot enter, with a line above it to
write in that stays however much is deleted. Backspace and Delete next to it no longer take it by
accident. Its "show quoted text" chip now looks like the recipient chips, and to remove the quote on
purpose, use the **×** in it (Ctrl+Z brings it back), or unfold it and delete what is in it. No
schema change. [#1210](https://github.com/karatektus/pl_mail/issues/1210).
