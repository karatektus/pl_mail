<?php

declare(strict_types=1);

namespace App\Service\Mail;

/**
 * A mail's wide-screen rules, applied where the frame is wide enough.
 *
 * WideScreenRules leaves each element the declarations it gets from a
 * minimum-width media query, in `data-plmail-wide`. This numbers those
 * elements and puts a `<style>` in front of the body with one media query per
 * element and width, so the browser switches the desktop layout on in a wide
 * reading pane and leaves the phone layout on a phone, as the sender meant.
 *
 * The declarations come from the sender, so nothing is copied that the reader
 * would not accept on an element's own `style`: a property name, a value with
 * no URL, no escape and nothing that could end the rule or the element. They
 * are written `!important`, because the plain rules they override were
 * inlined and an inline style outranks any stylesheet rule without it; the
 * element's own style, which a rule could not override, was left out when the
 * attribute was written.
 */
final class WideScreenLayout
{
    public static function apply(string $html): string
    {
        if (!str_contains($html, WideScreenRules::ATTRIBUTE . '="')) {
            return $html;
        }

        $css   = '';
        $count = 0;

        $html = (string) preg_replace_callback(
            '/\b' . WideScreenRules::ATTRIBUTE . '="([^"]*)"/',
            static function (array $match) use (&$css, &$count): string {
                $rules = self::rules(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $count);

                if ('' === $rules) {
                    return $match[0];
                }

                $css .= $rules;

                return $match[0] . ' data-plmail-w="' . $count++ . '"';
            },
            $html,
        );

        return '' === $css ? $html : '<style>' . $css . '</style>' . $html;
    }

    /** Whether a value may be written into the frame's stylesheet. */
    public static function isSafeValue(string $value): bool
    {
        return '' !== $value
            && 1 !== preg_match('/[<>{}@\\\\;]|url\s*\(|expression|image-set|javascript:/i', $value);
    }

    private static function rules(string $attribute, int $index): string
    {
        $css = '';

        preg_match_all('/(\d+)\{([^{}]*)\}/', $attribute, $blocks, PREG_SET_ORDER);

        foreach ($blocks as [, $px, $body]) {
            $declarations = [];

            foreach (explode(';', $body) as $declaration) {
                $colon = strpos($declaration, ':');

                if (false === $colon) {
                    continue;
                }

                $property = strtolower(trim(substr($declaration, 0, $colon)));
                $value    = trim(substr($declaration, $colon + 1));

                if (1 === preg_match('/^-?[a-z][a-z-]*$/', $property) && self::isSafeValue($value)) {
                    $declarations[] = $property . ':' . $value . ' !important';
                }
            }

            if ([] !== $declarations) {
                $css .= '@media (min-width:' . (int) $px . 'px){[data-plmail-w="' . $index . '"]{' . implode(';', $declarations) . '}}';
            }
        }

        return $css;
    }
}
