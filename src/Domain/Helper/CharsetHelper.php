<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use ValueError;

/**
 * Gets bytes off the wire and into a UTF-8 column without losing the message.
 *
 * Every text column in this database is UTF-8, and Postgres does not coerce:
 * a single 0xFC in a subject or a body does not arrive mangled, it fails the
 * INSERT — `invalid byte sequence for encoding "UTF8"` — and takes whatever
 * else was in that unit of work with it. So the failure mode this class exists
 * for is not mojibake, it is mail that silently never appeared.
 *
 * Mail is full of 8-bit bytes that are not UTF-8: a part declaring
 * `charset=ISO-8859-1`, a header that never bothered with RFC 2047 at all, a
 * filename copied out of a Windows client. Each of those is a different route
 * to the same rejected INSERT, and each ends here.
 */
final class CharsetHelper
{
    /**
     * The encoding anything 8-bit is read as when nothing usable was declared
     * — deliberately windows-1252, and never iso-8859-1.
     *
     * The two agree on every byte except 0x80–0x9F, which latin-1 defines as
     * C1 control characters that nothing sends on purpose and cp1252 fills
     * with the punctuation Windows mail clients actually emit: curly quotes,
     * en and em dashes, the ellipsis. Mail carrying bytes in that range is
     * therefore cp1252 whatever its label says, so reading it as cp1252 is
     * right for the mislabelled case and byte-identical for the honest one.
     * Choosing true latin-1 is only ever worse: it turns a quotation mark
     * into an invisible control character.
     */
    private const string FALLBACK = 'windows-1252';

    /**
     * Charset labels that are not taken at their word, for the reason above.
     *
     * us-ascii is in here on the same principle. A part that declares ASCII
     * and carries 8-bit bytes is lying, and read literally mbstring replaces
     * every one of those bytes with '?' — so the label costs data it did not
     * have to. Read as cp1252 it is unchanged for genuine ASCII, which is
     * what the declaration promised anyway.
     *
     * @var list<string>
     */
    private const array READ_AS_FALLBACK = [
        'iso-8859-1', 'iso8859-1', 'iso_8859-1', 'iso-ir-100', 'latin1', 'latin-1', 'l1', 'cp819', '8859-1',
        'us-ascii', 'ascii', 'ansi_x3.4-1968', 'iso646-us',
    ];

    /**
     * The Hebrew and Arabic labels that name a direction, and the charset their
     * bytes are in.
     *
     * RFC 1556 adds `-I` (logical order) and `-E` (explicit direction marks) to
     * ISO-8859-6 and ISO-8859-8. The suffix says how the text is laid out, not
     * how it is encoded: the bytes are the base charset's, one for one. Outlook
     * and Microsoft 365 send Hebrew mail as ISO-8859-8-I, in the body and in the
     * encoded words of the headers, and neither mbstring nor iconv knows the
     * name. mbstring throws, so toUtf8() fell back to windows-1252: a body
     * MessageParser hands over came out as "ùìåí", and a sender's name decoded
     * by MimeHeaderHelper (Gmail, Outlook.com) as "éùøàì". Under webklex, which
     * handed the label to iconv, the body was lost altogether (#714).
     *
     * Headers of IMAP mail are decoded by zbateson, not here. Its alias table
     * knows ISO-8859-8-I, the label Outlook sends, but not the other three, so
     * an ISO-8859-8-E, -6-I or -6-E subject still comes out as Latin-1. None
     * has been seen in a real message; if one is, the fix is in MessageParser,
     * which would decode those headers through MimeHeaderHelper instead.
     *
     * The base name is right for the order too. Converting never reorders a
     * byte: text written in logical order comes out as Unicode in logical
     * order, which is the order Unicode text is in. Every IANA spelling is
     * listed, because a label is looked up whole.
     *
     * @var array<string, string>
     */
    private const array DIRECTIONAL_LABELS = [
        'iso-8859-6-i' => 'iso-8859-6',
        'iso_8859-6-i' => 'iso-8859-6',
        'csiso88596i'  => 'iso-8859-6',
        'iso-8859-6-e' => 'iso-8859-6',
        'iso_8859-6-e' => 'iso-8859-6',
        'csiso88596e'  => 'iso-8859-6',
        'iso-8859-8-i' => 'iso-8859-8',
        'iso_8859-8-i' => 'iso-8859-8',
        'csiso88598i'  => 'iso-8859-8',
        'iso-8859-8-e' => 'iso-8859-8',
        'iso_8859-8-e' => 'iso-8859-8',
        'csiso88598e'  => 'iso-8859-8',
    ];

    /**
     * Multi-byte CJK charset labels that legacy mail clients sometimes place
     * directly in raw 8-bit headers without RFC 2047 encoding, mapped to the
     * superset converter name mbstring accepts.
     *
     * Older Tencent/QQ and Coremail systems routinely declare `gb2312` on the
     * body while emitting GBK/GB18030 bytes in both body and headers, so the
     * Chinese labels map to `GB18030`.
     *
     * @var array<string, string>
     */
    private const array LEGACY_MULTIBYTE_CHARSETS = [
        'gb2312'         => 'GB18030',
        'gbk'            => 'GB18030',
        'gb18030'        => 'GB18030',
        'euc-cn'         => 'GB18030',
        'x-gbk'          => 'GB18030',
        'cp936'          => 'GB18030',
        'big5'           => 'BIG-5',
        'cp950'          => 'BIG-5',
        'shift_jis'      => 'SJIS-win',
        'sjis'           => 'SJIS-win',
        'x-sjis'         => 'SJIS-win',
        'windows-31j'    => 'SJIS-win',
        'cp932'          => 'SJIS-win',
        'euc-jp'         => 'EUC-JP',
        'euc-kr'         => 'EUC-KR',
        'cp949'          => 'UHC',
        'ks_c_5601-1987' => 'UHC',
    ];

    /**
     * Canonical mbstring name if `$charset` is a known legacy multi-byte CJK
     * charset; null for everything else (including undeclared, UTF-8, and all
     * single-byte charsets).
     */
    public static function legacyMultibyteCharset(?string $charset): ?string
    {
        $normalized = strtolower(trim((string) $charset, " \t\n\r\0\x0B\"'"));

        return self::LEGACY_MULTIBYTE_CHARSETS[$normalized] ?? null;
    }

    /**
     * Decode an unencoded raw 8-bit header value using the message body's
     * declared legacy multi-byte charset, or return null to keep normal handling.
     *
     * Deliberately strict so Western, UTF-8 and RFC 2047 headers are never
     * altered:
     *  - the body must explicitly declare a charset in LEGACY_MULTIBYTE_CHARSETS;
     *  - the raw header must contain no RFC 2047 encoded word (`=?`);
     *  - the raw bytes must contain 8-bit data that is NOT valid UTF-8;
     *  - the raw bytes must strictly validate in the target multi-byte charset.
     */
    public static function decodeLegacyMultibyteHeader(string $bytes, ?string $bodyCharset): ?string
    {
        $target = self::legacyMultibyteCharset($bodyCharset);

        if (null === $target || '' === $bytes || str_contains($bytes, '=?')) {
            return null;
        }

        if (1 !== preg_match('/[\x80-\xFF]/', $bytes) || true === mb_check_encoding($bytes, 'UTF-8')) {
            return null;
        }

        if (false === mb_check_encoding($bytes, $target)) {
            return null;
        }

        try {
            $converted = mb_convert_encoding($bytes, 'UTF-8', $target);
        } catch (ValueError) {
            return null;
        }

        return self::ensureUtf8((string) $converted);
    }

    /**
     * A declared charset under the name the converters know it by.
     *
     * A directional Hebrew or Arabic label becomes the charset it is written
     * in (see DIRECTIONAL_LABELS); any other label comes back exactly as it was
     * given, so a caller that passes it on changes nothing else.
     */
    private static function convertibleLabel(string $charset): string
    {
        return self::DIRECTIONAL_LABELS[strtolower(trim($charset, " \t\n\r\0\x0B\"'"))] ?? $charset;
    }

    /**
     * Pull the charset parameter out of a Content-Type header value.
     *
     * Returns null rather than a default when there is none: "undeclared" and
     * "declared as X" are different situations and toUtf8() treats them
     * differently.
     */
    public static function charsetFromContentType(?string $contentType): ?string
    {
        if (null === $contentType) {
            return null;
        }

        // The quotes are optional in RFC 2045 and both spellings turn up.
        if (1 !== preg_match('/;\s*charset\s*=\s*"?([^";\s]+)"?/i', $contentType, $match)) {
            return null;
        }

        $charset = trim($match[1]);

        return '' !== $charset ? $charset : null;
    }

    /**
     * Charset labels that mean "one byte, one character".
     *
     * Matched by prefix, which is enough: every family here names its variants
     * with a numeric suffix. See isUtf8Despite() for what this is used for.
     *
     * @var list<string>
     */
    private const array SINGLE_BYTE_PREFIXES = [
        'iso-8859', 'iso8859', 'iso_8859',
        'windows-125', 'windows125', 'cp125', 'cp819',
        'latin', 'l1',
        'us-ascii', 'ascii', 'ansi_x3.4-1968', 'iso646-us', 'iso-ir-100',
        'koi8', 'macintosh', 'mac-',
    ];

    /**
     * Whether bytes are UTF-8 in spite of a declaration that says otherwise.
     *
     * Senders get this wrong often: a client composes in UTF-8 and stamps the
     * part `charset=ISO-8859-1` anyway. Honouring that turns every umlaut into
     * "Ã¼" — the message is not lost, but it is unreadable, and re-syncing
     * cannot repair it because the bytes on the server were always fine.
     *
     * This is not a guess about undeclared bytes, which is why it is allowed
     * where guessing is not. A single-byte charset assigns a character to all
     * 256 values, so text in one carries no notion of a sequence — and a valid
     * multi-byte UTF-8 sequence appearing by chance would have to spell one of
     * the mojibake pairs ("Ã¼", "Ã¶", "â€™") that only exist because of this
     * very bug. The bytes therefore contradict the label, and the label loses.
     *
     * Restricted to single-byte labels on purpose. A part claiming Shift_JIS
     * or UTF-16 is making a claim about sequences too, and that argument is
     * one of interpretation rather than contradiction.
     */
    public static function isUtf8Despite(string $bytes, ?string $charset): bool
    {
        $charset = strtolower(trim((string) $charset, " \t\n\r\0\x0B\"'"));

        if ('' === $charset) {
            return false;
        }

        $singleByte = false;

        foreach (self::SINGLE_BYTE_PREFIXES as $prefix) {
            if (true === str_starts_with($charset, $prefix)) {
                $singleByte = true;
                break;
            }
        }

        if (false === $singleByte) {
            return false;
        }

        // Pure ASCII proves nothing: it is valid UTF-8 and every single-byte
        // charset agrees with it byte for byte, so there is no contradiction
        // to act on and conversion is a no-op either way.
        if (1 !== preg_match('/[\x80-\xFF]/', $bytes)) {
            return false;
        }

        return mb_check_encoding($bytes, 'UTF-8');
    }

    /**
     * Convert a part's bytes to UTF-8 using the charset it declared.
     *
     * The declaration is honoured rather than second-guessed, with one
     * exception: bytes that are demonstrably UTF-8 under a single-byte label,
     * where the declaration is not ambiguous but wrong — see isUtf8Despite().
     *
     * What is also not honoured is a label mbstring cannot use: an unknown
     * charset name makes mb_convert_encoding() throw a ValueError, and a bogus
     * label is no reason to lose a message, so it degrades to the same
     * treatment as no label at all.
     */
    public static function toUtf8(string $bytes, ?string $charset): string
    {
        if (true === self::isUtf8Despite($bytes, $charset)) {
            return $bytes;
        }

        $charset = self::convertibleLabel(strtolower(trim((string) $charset, " \t\n\r\0\x0B\"'")));

        if ('' === $charset) {
            return self::ensureUtf8($bytes);
        }

        if (true === in_array($charset, self::READ_AS_FALLBACK, true)) {
            $charset = self::FALLBACK;
        }

        // Overwhelmingly the common case, and converting UTF-8 to itself is
        // work for nothing — but a part that says UTF-8 is not always telling
        // the truth either, so it still goes past the guard.
        if ('utf-8' === $charset || 'utf8' === $charset) {
            return self::ensureUtf8($bytes);
        }

        try {
            $converted = mb_convert_encoding($bytes, 'UTF-8', $charset);
        } catch (ValueError) {
            return self::ensureUtf8($bytes);
        }

        return self::ensureUtf8((string) $converted);
    }

    /** Every `<meta>` tag, which is the only place an HTML parser looks. */
    private const string HTML_META_TAG = '/<meta\b[^>]*>/i';

    /**
     * A charset value inside such a tag, in both spellings the pre-scan reads:
     * `<meta charset=X>` and `<meta http-equiv=Content-Type
     * content="text/html; charset=X">`. The optional quote is captured so it
     * can be put back — in the second spelling there is none, because the
     * quotes belong to the content attribute around it.
     */
    private const string HTML_CHARSET_VALUE = '/charset\s*=\s*(["\']?)[A-Za-z0-9_.:+-]+\1/i';

    /**
     * Correct an HTML document's own charset declaration to the encoding its
     * bytes are actually in by the time we hold them.
     *
     * A stored mail body has already been converted: the MIME layer read the
     * part's declared charset, toUtf8() had its say about whether to believe
     * it, and what survives is UTF-8. The `<meta charset=iso-8859-1>` the
     * sender wrote inside the document did not travel with that conversion,
     * and is now a statement about bytes that no longer exist.
     *
     * It still gets believed. An HTML parser follows the spec's encoding
     * sniffing algorithm, which pre-scans the first 1024 bytes for exactly
     * that tag and prefers it over any default — so handing the document
     * straight to one decodes UTF-8 as latin-1 and turns "über" into "Ã¼ber",
     * the same damage as a mislabelled MIME part and one layer further down.
     * Re-tagging is what the HTML specification asks of anything that
     * transcodes a document, for this precise reason.
     *
     * Note how this differs from isUtf8Despite(), which weighs bytes against a
     * label and refuses the multi-byte cases as too close to call. There is
     * nothing to weigh here: a valid UTF-8 string is UTF-8, so every
     * declaration to the contrary is stale rather than merely doubtful, and a
     * `shift_jis` one is as wrong as a latin-1 one. The guard is only that the
     * string is valid UTF-8 at all — when it is not, the declaration may be
     * the last true thing about it and is left alone.
     */
    public static function retagHtmlAsUtf8(string $html): string
    {
        if (false === mb_check_encoding($html, 'UTF-8')) {
            return $html;
        }

        return (string) preg_replace_callback(
            self::HTML_META_TAG,
            static fn(array $tag): string => (string) preg_replace(
                self::HTML_CHARSET_VALUE,
                'charset=${1}utf-8${1}',
                $tag[0],
            ),
            $html,
        );
    }

    /**
     * One valid UTF-8 sequence, or failing that one byte, which is captured.
     *
     * RFC 3629's table, so overlong forms and surrogates are not valid and
     * fall through to the single byte. No `u` modifier: this has to match
     * bytes, which is what makes the invalid ones reachable at all.
     */
    private const string UTF8_SEQUENCE_OR_BYTE = '/[\x00-\x7F]+'
        . '|[\xC2-\xDF][\x80-\xBF]'
        . '|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
        . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}'
        . '|(.)/s';

    /**
     * The last thing between a string and a UTF-8 column.
     *
     * Valid UTF-8 is returned untouched, which is nearly everything and costs
     * one scan. In anything else, only the bytes that are not valid UTF-8 are
     * read as cp1252, the only 8-bit encoding a value with no declaration is
     * likely to be, and every sequence that is valid stays as it is. That
     * conversion cannot fail and cannot drop anything: mbstring gives all 256
     * byte values a mapping, filling the five positions the standard leaves
     * undefined with their C1 control characters. So the return is
     * unconditionally storable, which is the entire contract.
     *
     * Byte by byte, and not the whole string, because the strings that reach
     * here are usually mostly right. A UTF-8 body with one "€" out of an older
     * database in it was read entirely as cp1252 to rescue that one byte, and
     * every correct umlaut beside it came out as "Ã¼". For a string that is
     * cp1252 throughout the two readings agree, since a cp1252 byte above 0x7F
     * cannot start a valid UTF-8 sequence without spelling mojibake itself.
     *
     * NUL is dropped. It is valid UTF-8, so nothing above would touch it, and
     * Postgres refuses it in text all the same ("invalid byte sequence for
     * encoding UTF8: 0x00"), which would make the contract a lie. No mail
     * means anything by one.
     */
    public static function ensureUtf8(string $value): string
    {
        if (true === str_contains($value, "\0")) {
            $value = str_replace("\0", '', $value);
        }

        if (true === mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $repaired = preg_replace_callback(
            self::UTF8_SEQUENCE_OR_BYTE,
            static fn (array $match): string => isset($match[1])
                ? (string) mb_convert_encoding($match[1], 'UTF-8', self::FALLBACK)
                : $match[0],
            $value,
        );

        // PCRE gives up, rather than fails, on a subject past its limits. The
        // whole-string reading is worse but still storable, and storable is
        // the contract.
        return $repaired ?? (string) mb_convert_encoding($value, 'UTF-8', self::FALLBACK);
    }
}
