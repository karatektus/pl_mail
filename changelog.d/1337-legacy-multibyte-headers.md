**Unencoded legacy CJK headers now decode using the body's declared charset.** Older Chinese,
Japanese and Korean mail clients sometimes place raw GB2312/GBK/GB18030, Big5, Shift_JIS, EUC-JP or
EUC-KR bytes straight into `Subject` and `From` headers without RFC 2047 encoding; previously those
came out as Latin-1 mojibake. Single-byte, undeclared, UTF-8 and RFC 2047 headers are untouched. No
schema change. [#1337](https://github.com/karatektus/pl_mail/issues/1337), by @geyonder.
