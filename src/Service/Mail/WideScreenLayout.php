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
 * The declarations come from the sender, who can also write the attribute into
 * the mail themselves, so carries() is asked again here for each one. They
 * are written `!important`, because the plain rules they override were
 * inlined and an inline style outranks any stylesheet rule without it; the
 * element's own style, which a rule could not override, was left out when the
 * attribute was written.
 */
final class WideScreenLayout
{
    /** A property that is about colour, places the element elsewhere, or could load something. */
    private const string LEFT_OUT_PROPERTY = '/color|background|shadow|border|outline|filter|fill|stroke|image|^content$|position|font-face|cursor/';

    /** What could end the rule or the element, load a resource, or follow the frame's height. */
    private const string LEFT_OUT_VALUE = '~[<>{}@\\\\;]|/\*|(?:url|src|image|image-set|cross-fade|element|expression)\s*\(|javascript:|[\d.](?:[sld]?v(?:h|b|min|max))\b~i';

    public static function apply(string $html): string
    {
        if (!str_contains($html, WideScreenRules::ATTRIBUTE . '="')) {
            return $html;
        }

        $css   = '';
        $count = 0;

        $marked = preg_replace_callback(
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

        return null === $marked || '' === $css ? $html : '<style>' . $css . '</style>' . $marked;
    }

    /**
     * Whether a declaration is one for a layout, and may be written into the
     * stylesheet beside a mail.
     *
     * Everything that keeps an inline style harmless looks at `style` alone,
     * so what those take out has to be refused here: `position`, which on the
     * print page draws over plMail (EscapingStyleAttributeSanitizer); heights
     * in viewport units, which mean nothing in a frame as tall as its content
     * (dropViewportUnits() in the frame script); colours, which the dark
     * reading pane could not see; and anything that loads a resource.
     */
    public static function carries(string $property, string $value): bool
    {
        return 1 === preg_match('/^-?[a-z][a-z-]*$/', $property)
            && 1 !== preg_match(self::LEFT_OUT_PROPERTY, $property)
            && '' !== $value
            && 1 !== preg_match(self::LEFT_OUT_VALUE, $value);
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

                if (self::carries($property, $value)) {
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
