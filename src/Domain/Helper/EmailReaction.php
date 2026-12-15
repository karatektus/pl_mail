<?php

declare(strict_types=1);

namespace App\Domain\Helper;

/**
 * Gmail's email reactions (#1151): one emoji, sent as a reply, in a body part
 * of its own type.
 *
 * The format is Google's, published at
 * developers.google.com/workspace/gmail/reactions/format: a part of type
 * `text/vnd.google.email-reaction+json` holding `{"emoji": "…", "version": 1}`,
 * beside a plain and an HTML part that say the same thing to every client that
 * does not know it, and an `In-Reply-To` naming the one message reacted to.
 * Gmail reads exactly that and nothing looser, and so does this: a reaction
 * this accepted and Gmail did not would be one the sender's own client showed
 * as mail while plMail drew it as a chip.
 *
 * The rules are Google's too: `version` the integer 1, not "1" and not 2, and
 * `emoji` exactly one emoji — one grapheme that is an emoji, which is how a
 * flag, a keycap, a skin tone and a family joined by ZWJs each count as one,
 * and how "A", "" and a broken ZWJ sequence (two people with nothing joining
 * them) do not. Anything else is not a reaction, and the mail stays mail.
 *
 * Not RFC 9078 (`Content-Disposition: reaction`). It is the standard, and
 * almost nothing sends it; it can be read here later without changing what is
 * sent. Not Outlook's either, which is not mail at all but properties on the
 * reacted-to message inside Exchange.
 */
final class EmailReaction
{
    /** The part's media type, lowercase as the parser hands types over. */
    public const string MIME_TYPE = 'text/vnd.google.email-reaction+json';

    /** The subtype, for building the part: TextPart takes the half after `text/`. */
    public const string MIME_SUBTYPE = 'vnd.google.email-reaction+json';

    /** The only version there is. */
    private const int VERSION = 1;

    /**
     * The longest emoji stored. The longest real one — a family of four with
     * a skin tone on each — is well under this in UTF-8; the column is sized
     * to it, and anything longer is not one emoji whatever it claims.
     */
    public const int MAX_BYTES = 64;

    /**
     * One emoji, or null when the part is not a valid reaction.
     *
     * In Google's order: the JSON, then the version, then the emoji. Bytes
     * that are not UTF-8 are refused with the JSON — the part's charset is
     * UTF-8 when it is base64, and JSON is UTF-8 by definition.
     */
    public static function emojiOf(string $json): ?string
    {
        try {
            $decoded = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (false === is_array($decoded)) {
            return null;
        }

        // Strictly the integer: Google refuses "1", and a reaction Gmail
        // drops is one this should not draw either.
        if (self::VERSION !== ($decoded['version'] ?? null)) {
            return null;
        }

        $emoji = $decoded['emoji'] ?? null;

        if (false === is_string($emoji) || false === self::isEmoji($emoji)) {
            return null;
        }

        return $emoji;
    }

    /**
     * Whether this is exactly one emoji.
     *
     * One grapheme cluster (`\X`), which is the Unicode answer to "one
     * character as a person sees it", and that cluster starting with something
     * that makes it an emoji: an Extended_Pictographic code point, a pair of
     * regional indicators (a flag), or a keycap. The ZWJ sequences, skin tones
     * and variation selectors are inside the cluster and need no rule of
     * their own; a "sequence" whose joiner joins nothing breaks into two
     * clusters and is refused by the first check.
     *
     * Not a check against one version of the emoji list. Gmail checks against
     * UTS #51 version 15 or later, and a list kept here would refuse every
     * emoji newer than it — the newest are exactly the ones people pick.
     */
    public static function isEmoji(string $candidate): bool
    {
        if ('' === $candidate || strlen($candidate) > self::MAX_BYTES || false === mb_check_encoding($candidate, 'UTF-8')) {
            return false;
        }

        if (1 !== preg_match('/^\X$/u', $candidate)) {
            return false;
        }

        return 1 === preg_match(
            '/^(?:\p{Extended_Pictographic}|\p{Regional_Indicator}{2}|[#*0-9]\x{FE0F}?\x{20E3})/u',
            $candidate,
        );
    }

    /** The part's body for an emoji already known to be one. */
    public static function json(string $emoji): string
    {
        return json_encode(['emoji' => $emoji, 'version' => self::VERSION], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
