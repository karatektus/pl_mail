<?php

declare(strict_types=1);

namespace App\Domain\Helper;

/**
 * RFC 2047 header decoding that does not eat the characters it cannot name.
 */
final class MimeHeaderHelper
{
    /**
     * Decodes encoded words, leaving the rest of the header byte for byte.
     *
     * iconv_mime_decode() must not be pointed at a whole header value: headers
     * are specified as ASCII, so it silently drops every raw 8-bit byte it
     * meets — "Jörg Müller" comes back as "Jrg Mller". Servers send raw UTF-8
     * headers anyway, and webklex/php-imap has usually decoded the encoded
     * words before we ever see them, so that stripping ran over every synced
     * subject and sender name and took every umlaut with it.
     *
     * Decoding only the encoded-word runs keeps both shapes intact, including
     * a header that mixes them.
     */
    public static function decode(string $value): string
    {
        $recovered = false;

        return self::decodeHeader($value, $recovered);
    }

    /**
     * The header decoded here, but only when that decode had to join encoded
     * words that split a UTF-8 character between them (#1138); null otherwise.
     *
     * For the one header MessageParser takes from the MIME library rather
     * than from decode(): the subject. The library decodes each word on its
     * own, as RFC 2047 says it may, and a sender that folded a Korean subject
     * in the middle of a syllable came out garbled. Null rather than the
     * decoded value when nothing was split, so every subject this does not
     * need to rescue stays exactly as the library read it — a change to how
     * every subject is decoded would be a much bigger change than this fix.
     */
    public static function recoverSplitUtf8(string $value): ?string
    {
        if (false === str_contains($value, '?=') || 1 !== preg_match('/\?=\s+=\?/', $value)) {
            return null;
        }

        $recovered = false;
        $decoded   = self::decodeHeader($value, $recovered);

        return $recovered ? $decoded : null;
    }

    private static function decodeHeader(string $value, bool &$recovered): string
    {
        // Raw 8-bit bytes are normalised BEFORE the encoded words. An encoded
        // word is ASCII by construction (RFC 2047 §2), so the guard cannot
        // reach inside one, and each word decoded below leaves CharsetHelper
        // valid on its own. This used to be the only order that worked, while
        // ensureUtf8() read a whole invalid string as cp1252: run last, it met
        // a correctly decoded "Jörg" beside a raw 0xFC and turned the half that
        // was right into mojibake. It repairs byte by byte now, but the guard
        // still belongs first, where the raw bytes are all it can see.
        //
        // It is also before the early return below, deliberately: the header
        // that needs this most has no encoded word in it. Non-conforming raw
        // 8-bit headers are routine from older German mail systems and from
        // mailing list software, they declare no charset anywhere, and webklex
        // passes them through untouched — so "Gr\xFC\xDFe von J\xF6rg" used to
        // reach $subject as invalid UTF-8 and be rejected by Postgres,
        // losing the message rather than mangling it.
        $value = CharsetHelper::ensureUtf8($value);

        if (false === str_contains($value, '=?')) {
            return $value;
        }

        // Adjacent encoded words are decoded as one run: RFC 2047 §6.2 makes
        // the whitespace between them a separator rather than content, so the
        // pieces are joined with nothing between them.
        $decoded = preg_replace_callback(
            '/=\?[^?]+\?[BbQq]\?[^?]*\?=(?:\s+=\?[^?]+\?[BbQq]\?[^?]*\?=)*/',
            static function (array $match) use (&$recovered): string {
                return self::run($match[0], $recovered);
            },
            $value,
        );

        // No second guard on the way out, and that is checked rather than
        // assumed: every path through run() ends in CharsetHelper, which
        // cannot return invalid UTF-8; in a joined run whose bytes were
        // checked to be valid UTF-8 (joinSplitUtf8Words); or returns the
        // encoded word as it found it — which is ASCII, and so already safe.
        return null === $decoded ? $value : $decoded;
    }

    /**
     * A parameter value split into RFC 2231 continuations, put back together.
     *
     * A long filename is written as `filename*0="…"; filename*1="…"; …`, and
     * the Gmail API's part `filename` is not always the joined value: it can
     * be everything from the first piece's value to the end of the header,
     * separators and all (#674):
     *
     *     Regulamin Promocji „Pakiet CANAL+ za 45 zl";
     *         filename*1=" swiadczony przez CANAL+ …";
     *         filename*2="€.pdf
     *
     * That reached the attachment chip as is, and the database refused it for
     * its length. Pieces are put in the order their numbers give, which RFC
     * 2231 §3 does not promise the header keeps.
     *
     * A piece written `name*N*=` is percent-encoded, in the charset the first
     * piece names (`UTF-8''…`); those are decoded and the whole converted. A
     * value that has no continuation in it comes back unchanged, so this is
     * safe to run over every filename.
     *
     * Before decode(), not after: an encoded word can be split across two
     * pieces, and only the joined value has it whole.
     */
    public static function joinContinuations(string $value): string
    {
        $pieces = preg_split(
            '/"?\s*;\s*[A-Za-z0-9!#$&+.^_`|~-]+\*(\d+)(\*?)\s*=\s*"?/',
            $value,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );

        if (false === $pieces || count($pieces) < 4) {
            return $value;
        }

        $first   = ltrim((string) array_shift($pieces), '"');
        $ordered = [0 => ['value' => $first, 'extended' => false]];
        $anyExtended = false;

        foreach (array_chunk($pieces, 3) as $chunk) {
            if (3 !== count($chunk)) {
                return $value;
            }

            [$number, $star, $piece] = $chunk;
            $ordered[(int) $number]  = ['value' => $piece, 'extended' => '*' === $star];
            $anyExtended             = $anyExtended || '*' === $star;
        }

        ksort($ordered);

        // The quote that closed the last piece is the end of the header, not
        // part of the name.
        $lastKey = array_key_last($ordered);
        $ordered[$lastKey]['value'] = rtrim($ordered[$lastKey]['value'], '"');

        // Only an extended first piece carries a charset, and only if one of
        // the pieces is extended can the first have been: a plain quoted name
        // that happens to contain two apostrophes is left alone.
        $charset = null;

        if (true === $anyExtended && 1 === preg_match("/^([A-Za-z0-9!#$%&+^_`{}~.-]*)'[^']*'(.*)$/s", $first, $m)) {
            $charset                = '' !== $m[1] ? $m[1] : null;
            $ordered[0]['value']    = $m[2];
            $ordered[0]['extended'] = true;
        }

        $bytes = '';

        foreach ($ordered as $piece) {
            $bytes .= true === $piece['extended'] ? rawurldecode($piece['value']) : $piece['value'];
        }

        return null === $charset ? $bytes : CharsetHelper::toUtf8($bytes, $charset);
    }

    /**
     * One or more adjacent encoded words, decoded and concatenated.
     *
     * Each word is decoded individually rather than by handing the run to
     * iconv_mime_decode(), because only the individual payload can be checked
     * against the charset the word claims. Senders mislabel these exactly as
     * they mislabel bodies — `=?ISO-8859-1?Q?` around UTF-8 bytes — and iconv
     * has no choice but to believe the label, which is what turned a subject
     * into "GrÃ¼ÃŸe". CharsetHelper::toUtf8() does have that choice.
     *
     * Anything that does not decode cleanly is left as it was found. A word
     * whose base64 is truncated, or whose charset nothing recognises, is not
     * worth guessing at, and the encoded form is at least readable ASCII.
     */
    private static function run(string $run, bool &$recovered): string
    {
        if (1 > preg_match_all('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', $run, $words, PREG_SET_ORDER)) {
            return $run;
        }

        $joined = self::joinSplitUtf8Words($words);

        if (null !== $joined) {
            $recovered = true;

            return $joined;
        }

        $out = '';

        foreach ($words as $word) {
            [$whole, $charset, $encoding, $payload] = $word;

            $bytes = self::wordBytes($encoding, $payload);

            if (false === $bytes) {
                $out .= $whole;

                continue;
            }

            $out .= CharsetHelper::toUtf8($bytes, $charset);
        }

        return $out;
    }

    /**
     * RFC 2047 requires whole characters in each word. Some senders instead
     * split at a byte boundary. Only recover a same-charset run whose joined
     * bytes are valid UTF-8 and whose individual words prove a split.
     *
     * Every condition is there to leave alone what was right before: words
     * that are each valid are decoded one by one as always, so text that only
     * happens to be adjacent is never run together differently; a run that
     * mixes charsets is not UTF-8 to join; and bytes that are invalid even
     * joined are a broken word, which the per-word path already handles.
     *
     * @param list<array{string, string, string, string}> $words
     */
    private static function joinSplitUtf8Words(array $words): ?string
    {
        if (2 > count($words)) {
            return null;
        }

        $joined = '';
        $split  = false;

        foreach ($words as [, $charset, $encoding, $payload]) {
            if (false === in_array(strtolower($charset), ['utf-8', 'utf8'], true)) {
                return null;
            }

            $bytes = self::wordBytes($encoding, $payload);

            if (false === $bytes) {
                return null;
            }

            $split   = $split || false === mb_check_encoding($bytes, 'UTF-8');
            $joined .= $bytes;
        }

        return $split && mb_check_encoding($joined, 'UTF-8') ? $joined : null;
    }

    private static function wordBytes(string $encoding, string $payload): string|false
    {
        // RFC 2047 §4.2: underscore is a space, everywhere in a Q word.
        return 'b' === strtolower($encoding)
            ? base64_decode($payload, true)
            : quoted_printable_decode(str_replace('_', ' ', $payload));
    }
}
