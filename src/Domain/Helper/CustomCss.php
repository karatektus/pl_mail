<?php

declare(strict_types=1);

namespace App\Domain\Helper;

/**
 * The CSS somebody adds to plMail's own (#1304), as it is accepted.
 *
 * It is not sanitised: CSS that hides or moves things is what the field is
 * for, and it applies to nobody but the person who saved it. The one thing
 * refused is loading: `url()` and `@import` would let a pasted snippet make
 * the browser ask for an address, on this server or another. The page's
 * Content-Security-Policy already blocks other hosts; refusing it here says so
 * at the moment of saving instead of failing silently. `data:` loads nothing,
 * so it stays allowed.
 */
final class CustomCss
{
    /** Bytes. It is read with the user on every request, so it is kept small. */
    public const int MAX_LENGTH = 65536;

    /** Trimmed, with one kind of line ending; null for nothing. */
    public static function normalise(string $css): ?string
    {
        $css = trim(str_replace(["\r\n", "\r"], "\n", $css));

        return '' === $css ? null : $css;
    }

    /** The translation key of what is wrong with it, or null when it is fine. */
    public static function problem(?string $css): ?string
    {
        if (null === $css) {
            return null;
        }

        if (self::MAX_LENGTH < strlen($css)) {
            return 'settings.custom_css.error.too_long';
        }

        if (false === mb_check_encoding($css, 'UTF-8') || true === str_contains($css, "\0")) {
            return 'settings.custom_css.error.not_text';
        }

        // Read as a browser reads it: `u\72l(` is `url(`. Comments are read
        // too rather than taken out: where one starts depends on strings and
        // unquoted addresses, and a mistake there would hide what follows.
        // Refusing the word in a comment costs nothing.
        $plain = preg_replace_callback(
            '/\\\\(?:([0-9a-fA-F]{1,6})\s?|(.))/su',
            static fn (array $escape): string => $escape[2] ?? (mb_chr((int) hexdec($escape[1]), 'UTF-8') ?: ' '),
            $css,
        );

        // Anything but a clear "no match", an error included, is a refusal.
        if (null === $plain || 0 !== preg_match(
            '/@import\b|\b(?:image-set|src)\(|\burl\(\s*+(?!["\']?\s*+data:)/i',
            $plain,
        )) {
            return 'settings.custom_css.error.loads';
        }

        return null;
    }
}
