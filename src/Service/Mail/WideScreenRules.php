<?php

declare(strict_types=1);

namespace App\Service\Mail;

use Dom\Element;
use Dom\HTMLDocument;
use SplObjectStorage;
use Throwable;

/**
 * Keeps a mail's width-responsive layout rules for the browser to apply, on
 * the elements they are for.
 *
 * Mobile-first templates lay the mail out in one column with plain rules and
 * switch the desktop layout on inside a minimum-width media query, such as
 * `@media only screen and (min-width:640px)`. Desktop-first templates do the
 * opposite: they inline a ~600px desktop layout and collapse it for phones
 * inside a maximum-width media query, such as `@media (max-width:600px)`.
 *
 * The inliner writes plain rules onto the elements and leaves media queries
 * out, since it cannot know the viewport. Writing either set onto elements as
 * plain rules would break the opposite screen size.
 *
 * So the decision is left where Gmail leaves it, to the browser that shows
 * the mail. Before the stylesheet is inlined, every element a width query
 * matches gets its declarations in `data-plmail-wide` (for min-width) or
 * `data-plmail-narrow` (for max-width), as `640{display:table-cell;width:300px}`
 * in CSS pixels. The sanitizer keeps both attributes, and WideScreenLayout
 * turns them back into media queries when the message is shown, so each rule
 * applies only at the frame width it asks for. The stylesheet itself never
 * reaches the stored body.
 *
 * Only what is needed for a layout: a query that asks for a screen (or any
 * medium) of at least or at most some width, and nothing else. Print, a
 * colour scheme, `not`, or mixed min/max queries stay out. Colours and
 * backgrounds are left out too: the dark reading pane recolours a mail's
 * inline styles, and a colour it cannot see would not be recoloured.
 */
final class WideScreenRules
{
    public const string ATTRIBUTE = 'data-plmail-wide';

    public const string NARROW_ATTRIBUTE = 'data-plmail-narrow';

    /** What `em` and `rem` come to in a media query: the browser's default font size. */
    private const int PX_PER_EM = 16;

    private const string MIN_WIDTH_CONDITION = '/^\(\s*(?:min-width\s*:\s*|width\s*>=\s*)(\d+(?:\.\d+)?)\s*(px|r?em)\s*\)$/i';

    private const string MAX_WIDTH_CONDITION = '/^\(\s*(?:max-(?:device-)?width\s*:\s*|width\s*(<=|<)\s*)(\d+(?:\.\d+)?)\s*(px|r?em)\s*\)$/i';

    private const string ORIENTATION_CONDITION = '/^\(\s*orientation\s*:\s*(portrait|landscape)\s*\)$/i';

    /**
     * The body with `data-plmail-wide` and/or `data-plmail-narrow` on every
     * element a width-responsive layout rule matches, or the body as it was
     * when its stylesheets have none.
     */
    public static function mark(string $html): string
    {
        $blocks = [];

        if (0 === preg_match_all('/<style\b[^>]*>(.*?)<\/style\s*>/is', $html, $styles)) {
            return $html;
        }

        foreach ($styles[1] as $css) {
            foreach (self::widthBlocks((string) preg_replace('/\/\*.*?\*\//s', '', $css)) as $block) {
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

        /** @var SplObjectStorage<Element, array<int, array<string, array{string, bool}>>> $wide */
        $wide = new SplObjectStorage();
        /** @var SplObjectStorage<Element, array<int, array<string, array{string, bool}>>> $narrow */
        $narrow = new SplObjectStorage();

        foreach ($blocks as [$kind, $px, $rules]) {
            $bucket = 'min' === $kind ? $wide : $narrow;

            foreach ($rules as [$selector, $declarations]) {
                try {
                    $elements = $document->querySelectorAll($selector);
                } catch (Throwable) {
                    continue;
                }

                foreach ($elements as $element) {
                    $own     = self::declarations((string) $element->getAttribute('style'));
                    $byWidth = $bucket->offsetExists($element) ? $bucket[$element] : [];

                    foreach ($declarations as $property => [$value, $important]) {
                        // The element's own style outranks a rule, unless the
                        // rule says !important and the style does not.
                        if (isset($own[$property]) && (!$important || $own[$property][1])) {
                            continue;
                        }

                        // A later rule wins, but not over an !important one.
                        if (!$important && true === ($byWidth[$px][$property][1] ?? false)) {
                            continue;
                        }

                        unset($byWidth[$px][$property]);
                        $byWidth[$px][$property] = [$value, $important];
                    }

                    $bucket[$element] = $byWidth;
                }
            }
        }

        if (0 === $wide->count() && 0 === $narrow->count()) {
            return $html;
        }

        self::writeAttributes($wide, self::ATTRIBUTE, ascending: true);
        self::writeAttributes($narrow, self::NARROW_ATTRIBUTE, ascending: false);

        return $document->saveHtml();
    }

    /**
     * Write collected width breakpoints onto their elements. Minimum-width
     * rules sort ascending (wider wins at wider viewports); maximum-width
     * rules sort descending (narrower wins on smaller phones).
     *
     * @param SplObjectStorage<Element, array<int, array<string, array{string, bool}>>> $bucket
     */
    private static function writeAttributes(SplObjectStorage $bucket, string $attribute, bool $ascending): void
    {
        foreach ($bucket as $element) {
            $byWidth = $bucket[$element];
            $ascending ? ksort($byWidth) : krsort($byWidth);
            $value = '';

            foreach ($byWidth as $px => $properties) {
                if ([] === $properties) {
                    continue;
                }

                $value .= $px . '{' . implode(';', array_map(
                    static fn (string $property, array $v): string => $property . ':' . $v[0],
                    array_keys($properties),
                    $properties,
                )) . '}';
            }

            if ('' !== $value) {
                $element->setAttribute($attribute, $value);
            }
        }
    }

    /**
     * Each `@media` block whose query asks purely for a minimum width or
     * purely for a maximum width, with its direction, width, and rules.
     *
     * @return list<array{'min'|'max', int, list<array{string, array<string, array{string, bool}>}>}>
     */
    private static function widthBlocks(string $css): array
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

            $bound = self::widthBound(substr($css, $start + 6, $open - $start - 6));

            if (null !== $bound) {
                $rules = self::rules(substr($css, $open + 1, $close - $open - 1));

                if ([] !== $rules) {
                    $blocks[] = [$bound[0], $bound[1], $rules];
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

        // CSS auto-closes open blocks at the end of a stylesheet; recover an
        // unclosed @media block instead of discarding all of its rules.
        return $depth > 0 ? $length : null;
    }

    /**
     * The width bound in CSS pixels a query list asks for, when every query in
     * it asks for a screen (or any medium) of at least or at most some width
     * (all in the same direction) and nothing else; null for any other list.
     *
     * With more than one comma-separated query: min-width takes the narrowest
     * (holds wherever any branch holds) and max-width takes the widest.
     *
     * @return array{'min'|'max', int}|null
     */
    private static function widthBound(string $prelude): ?array
    {
        $kind         = null;
        $widths       = [];
        $orientations = [];

        foreach (explode(',', $prelude) as $query) {
            $trimmedQuery = trim($query);

            if ('' === $trimmedQuery) {
                continue;
            }

            if (1 === preg_match('/^not\b/i', $trimmedQuery)) {
                return null;
            }

            $parts = preg_split('/\s+and\s+/i', $trimmedQuery) ?: [];
            $type  = strtolower(trim((string) preg_replace('/^only\s+/i', '', $parts[0] ?? '')));

            if (in_array($type, ['screen', 'all'], true)) {
                array_shift($parts);
            } elseif (!str_starts_with($type, '(')) {
                // Non-screen media types (e.g. `print`, `yahoo`) never match a
                // screen iframe; ignore them in a comma-separated OR list so
                // companion screen branches still apply.
                continue;
            }

            $queryKind   = null;
            $width       = null;
            $orientation = null;

            foreach ($parts as $condition) {
                $trimmed = trim($condition);

                if (1 === preg_match(self::MIN_WIDTH_CONDITION, $trimmed, $m)) {
                    if ('max' === $queryKind) {
                        return null;
                    }

                    $queryKind = 'min';
                    $px        = 'px' === strtolower($m[2]) ? (float) $m[1] : (float) $m[1] * self::PX_PER_EM;
                    $width     = max($width ?? 0, (int) ceil($px));

                    continue;
                }

                if (1 === preg_match(self::MAX_WIDTH_CONDITION, $trimmed, $m)) {
                    if ('min' === $queryKind) {
                        return null;
                    }

                    $queryKind = 'max';
                    $px        = 'px' === strtolower($m[3]) ? (float) $m[2] : (float) $m[2] * self::PX_PER_EM;
                    $boundPx   = '<' === $m[1] ? max(0, (int) ceil($px) - 1) : (int) floor($px);
                    $width     = null === $width ? $boundPx : min($width, $boundPx);

                    continue;
                }

                if (1 === preg_match(self::ORIENTATION_CONDITION, $trimmed, $m)) {
                    $seen = strtolower($m[1]);
                    if (null !== $orientation && $orientation !== $seen) {
                        return null;
                    }

                    $orientation = $seen;

                    continue;
                }

                return null;
            }

            if (null === $queryKind || null === $width) {
                return null;
            }

            if (null !== $kind && $kind !== $queryKind) {
                return null;
            }

            $kind = $queryKind;

            if (null === $orientation) {
                $widths[] = $width;
            } else {
                $orientations[$width][$orientation] = true;
            }
        }

        foreach ($orientations as $width => $seen) {
            if (!isset($seen['portrait'], $seen['landscape'])) {
                return null;
            }

            $widths[] = $width;
        }

        if (null === $kind || [] === $widths) {
            return null;
        }

        return [$kind, 'min' === $kind ? min($widths) : max($widths)];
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

            $declarations = self::declarations($body);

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

            if (!WideScreenLayout::carries($property, $value)) {
                continue;
            }

            $declarations[$property] = [$value, $important];
        }

        return $declarations;
    }
}
