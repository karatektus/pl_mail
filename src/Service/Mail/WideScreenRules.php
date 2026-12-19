<?php

declare(strict_types=1);

namespace App\Service\Mail;

use Dom\Element;
use Dom\HTMLDocument;
use SplObjectStorage;
use Throwable;

/**
 * Keeps a mail's wide-screen rules for the browser to apply, on the elements
 * they are for.
 *
 * Some templates are built for the phone first: the plain rules lay the mail
 * out in one column, and the desktop layout is switched on inside a
 * minimum-width media query, `@media only screen and (min-width:640px)`. The
 * inliner writes plain rules onto the elements and leaves media queries out,
 * since it cannot know the screen, so such a mail showed its phone layout on
 * a desktop as well: two columns meant to sit side by side came out stacked.
 * Writing those rules on as plain rules would fix the desktop and break the
 * phone, which then got a 600px layout on a 390px screen.
 *
 * So the decision is left where Gmail leaves it, to the browser that shows
 * the mail. Before the stylesheet is inlined, every element such a rule
 * matches gets the rule's declarations in `data-plmail-wide`, as
 * `640{display:table-cell;width:300px}`, the width in CSS pixels. The
 * sanitizer keeps that attribute, and WideScreenLayout turns it back into a
 * media query when the message is shown, so it applies where the frame is that
 * wide and nowhere else. The stylesheet itself never reaches the stored body.
 *
 * Only what is needed for a layout: a query that asks for a screen (or any
 * medium) of at least some width, and nothing else. A maximum width, print,
 * a colour scheme or `not` is still left out, as before. Colours and
 * backgrounds are left out too: the dark reading pane recolours a mail's
 * inline styles, and a colour it cannot see would not be recoloured.
 */
final class WideScreenRules
{
    public const string ATTRIBUTE = 'data-plmail-wide';

    /** What `em` and `rem` come to in a media query: the browser's default font size. */
    private const int PX_PER_EM = 16;

    private const string MIN_WIDTH_CONDITION = '/^\(\s*min-width\s*:\s*(\d+(?:\.\d+)?)\s*(px|r?em)\s*\)$/i';

    /** A property that is about colour, or could load something, is never carried. */
    private const string LEFT_OUT_PROPERTY = '/color|background|shadow|border|outline|filter|fill|stroke|image|content|position|font-face|cursor/i';

    /**
     * The body with `data-plmail-wide` on every element a wide-screen rule
     * matches, or the body as it was when its stylesheets have none.
     */
    public static function mark(string $html): string
    {
        $blocks = [];

        if (0 === preg_match_all('/<style\b[^>]*>(.*?)<\/style\s*>/is', $html, $styles)) {
            return $html;
        }

        foreach ($styles[1] as $css) {
            foreach (self::wideScreenBlocks((string) preg_replace('/\/\*.*?\*\//s', '', $css)) as $block) {
                $blocks[] = $block;
            }
        }

        if ([] === $blocks) {
            return $html;
        }

        try {
            $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        } catch (Throwable) {
            return $html;
        }

        /** @var SplObjectStorage<Element, array<int, array<string, string>>> $wide */
        $wide = new SplObjectStorage();

        foreach ($blocks as [$px, $rules]) {
            foreach ($rules as [$selector, $declarations]) {
                try {
                    $elements = $document->querySelectorAll($selector);
                } catch (Throwable) {
                    continue;
                }

                foreach ($elements as $element) {
                    $own    = self::declarations((string) $element->getAttribute('style'));
                    $byWidth = $wide->offsetExists($element) ? $wide[$element] : [];

                    foreach ($declarations as $property => [$value, $important]) {
                        // The element's own style outranks a rule, unless the
                        // rule says !important and the style does not.
                        if (isset($own[$property]) && (!$important || $own[$property][1])) {
                            continue;
                        }

                        unset($byWidth[$px][$property]);
                        $byWidth[$px][$property] = $value;
                    }

                    $wide[$element] = $byWidth;
                }
            }
        }

        if (0 === $wide->count()) {
            return $html;
        }

        foreach ($wide as $element) {
            $byWidth = $wide[$element];
            ksort($byWidth);
            $value = '';

            foreach ($byWidth as $px => $properties) {
                if ([] === $properties) {
                    continue;
                }

                $value .= $px . '{' . implode(';', array_map(
                    static fn (string $property, string $v): string => $property . ':' . $v,
                    array_keys($properties),
                    $properties,
                )) . '}';
            }

            if ('' !== $value) {
                $element->setAttribute(self::ATTRIBUTE, $value);
            }
        }

        return $document->saveHtml();
    }

    /**
     * Each `@media` block whose query asks for a minimum width and nothing
     * else, with that width and its rules.
     *
     * @return list<array{int, list<array{string, array<string, array{string, bool}>}>}>
     */
    private static function wideScreenBlocks(string $css): array
    {
        $blocks = [];
        $offset = 0;

        while (1 === preg_match('/@media\b/i', $css, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $match[0][1];
            $open  = strpos($css, '{', $start);

            if (false === $open) {
                break;
            }

            $close = self::matchingBrace($css, $open);

            if (null === $close) {
                break;
            }

            $px = self::minimumWidth(substr($css, $start + 6, $open - $start - 6));

            if (null !== $px) {
                $rules = self::rules(substr($css, $open + 1, $close - $open - 1));

                if ([] !== $rules) {
                    $blocks[] = [$px, $rules];
                }
            }

            $offset = $close + 1;
        }

        return $blocks;
    }

    private static function matchingBrace(string $css, int $open): ?int
    {
        $depth  = 0;
        $length = strlen($css);

        for ($i = $open; $i < $length; ++$i) {
            if ('{' === $css[$i]) {
                ++$depth;
            } elseif ('}' === $css[$i] && 0 === --$depth) {
                return $i;
            }
        }

        return null;
    }

    /**
     * The width in CSS pixels a query list asks for, when every query in it
     * asks for a screen (or any medium) of at least some width and nothing
     * else; null for any other list. With more than one query the narrowest
     * is taken, since the list holds wherever one of them does.
     */
    private static function minimumWidth(string $prelude): ?int
    {
        $widths = [];

        foreach (explode(',', $prelude) as $query) {
            $parts = preg_split('/\s+and\s+/i', trim($query)) ?: [];
            $type  = strtolower(trim((string) preg_replace('/^only\s+/i', '', $parts[0] ?? '')));

            if (in_array($type, ['screen', 'all'], true)) {
                array_shift($parts);
            } elseif (!str_starts_with($type, '(')) {
                return null;
            }

            $width = null;

            foreach ($parts as $condition) {
                if (1 !== preg_match(self::MIN_WIDTH_CONDITION, trim($condition), $m)) {
                    return null;
                }

                $px    = 'px' === strtolower($m[2]) ? (float) $m[1] : (float) $m[1] * self::PX_PER_EM;
                $width = max($width ?? 0, (int) ceil($px));
            }

            if (null === $width) {
                return null;
            }

            $widths[] = $width;
        }

        return min($widths);
    }

    /**
     * The plain rules inside a block. A nested at-rule is skipped whole.
     *
     * @return list<array{string, array<string, array{string, bool}>}>
     */
    private static function rules(string $css): array
    {
        $rules = [];

        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $selector, $body]) {
            $selector = trim($selector);

            if ('' === $selector || str_starts_with($selector, '@')) {
                continue;
            }

            $declarations = array_filter(
                self::declarations($body),
                static fn (string $property): bool => 1 !== preg_match(self::LEFT_OUT_PROPERTY, $property),
                ARRAY_FILTER_USE_KEY,
            );

            if ([] !== $declarations) {
                $rules[] = [$selector, $declarations];
            }
        }

        return $rules;
    }

    /**
     * @return array<string, array{string, bool}> property => [value, important]
     */
    private static function declarations(string $css): array
    {
        $declarations = [];

        foreach (explode(';', $css) as $declaration) {
            $colon = strpos($declaration, ':');

            if (false === $colon) {
                continue;
            }

            $property = strtolower(trim(substr($declaration, 0, $colon)));
            $value    = trim(substr($declaration, $colon + 1));
            $important = 1 === preg_match('/!\s*important\s*$/i', $value);
            $value     = trim((string) preg_replace('/!\s*important\s*$/i', '', $value));

            if (1 !== preg_match('/^-?[a-z][a-z-]*$/', $property) || !WideScreenLayout::isSafeValue($value)) {
                continue;
            }

            $declarations[$property] = [$value, $important];
        }

        return $declarations;
    }
}
