<?php

declare(strict_types=1);

namespace App\Service\Mail;

/**
 * A mail's width-responsive rules, applied where the frame's width matches.
 *
 * WideScreenRules leaves each element the declarations it gets from a
 * minimum-width query in `data-plmail-wide` and from a maximum-width query in
 * `data-plmail-narrow`. This numbers those elements and puts a `<style>` in
 * front of the body with one media query per element and width, so mobile-first
 * templates gain their desktop layout in a wide reading pane and desktop-first
 * templates collapse to their mobile layout on a phone or narrow pane.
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
        $hasWide   = str_contains($html, WideScreenRules::ATTRIBUTE . '="');
        $hasNarrow = str_contains($html, WideScreenRules::NARROW_ATTRIBUTE . '="');

        if (!$hasWide && !$hasNarrow) {
            return $html;
        }

        $css    = '';
        $marked = $html;

        if ($hasWide) {
            $marked = self::applyAttribute($marked, WideScreenRules::ATTRIBUTE, 'data-plmail-w', 'min-width', $css);
        }

        if ($hasNarrow) {
            $marked = self::applyAttribute($marked, WideScreenRules::NARROW_ATTRIBUTE, 'data-plmail-n', 'max-width', $css);
        }

        return '' === $css ? $html : '<style>' . $css . '</style>' . $marked;
    }

    private static function applyAttribute(string $html, string $sourceAttribute, string $markerAttribute, string $feature, string &$css): string
    {
        $count = 0;

        $marked = preg_replace_callback(
            '/\b' . $sourceAttribute . '="([^"]*)"/',
            static function (array $match) use ($markerAttribute, $feature, &$css, &$count): string {
                $rules = self::rules(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $count, $markerAttribute, $feature);

                if ('' === $rules) {
                    return $match[0];
                }

                $css .= $rules;

                return $match[0] . ' ' . $markerAttribute . '="' . $count++ . '"';
            },
            $html,
        );

        return null === $marked ? $html : $marked;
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

    private static function rules(string $attribute, int $index, string $markerAttribute, string $feature): string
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
                $css .= '@media (' . $feature . ':' . (int) $px . 'px){[' . $markerAttribute . '="' . $index . '"]{' . implode(';', $declarations) . '}}';
            }
        }

        return $css;
    }
}
