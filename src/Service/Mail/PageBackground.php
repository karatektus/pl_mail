<?php

declare(strict_types=1);

namespace App\Service\Mail;

/**
 * The colour a mail gives its own page, read off the original HTML.
 *
 * A newsletter is designed on a page colour — white, almost always — with its
 * boxes laid out on that page. The colour is set on `<body>`: by an inline
 * style, by a `body {}` rule in its stylesheet, or by the old `bgcolor`
 * attribute. MailBodySanitizer parses a body as the CONTENT of a `<body>`, so
 * the element and whatever was set on it never reach bodyHtmlSafe, and the
 * mail is drawn on the reading sheet instead. On a theme whose sheet is tinted
 * that is a grey page with white boxes on it, which is not the mail anybody
 * sent.
 *
 * Read at render time from bodyHtml rather than kept at ingest, for the reason
 * RemoteContentBlocker gives: an ingest-time fix would leave every message
 * already stored as it is. Reading the raw body is safe here only because of
 * what leaves this class — one colour that passes isColour(), or nothing. No
 * markup, no URL and no declaration the sender wrote reach the page.
 *
 * Deliberately only a colour. A background IMAGE would be a remote reference
 * outside RemoteContentBlocker's view, and a page colour is what makes a mail
 * look like itself.
 */
final readonly class PageBackground
{
    /**
     * Keywords that are valid as a colour but say "no colour of its own", and
     * the CSS-wide ones, which mean nothing outside a cascade.
     *
     * @var list<string>
     */
    private const array NOT_A_COLOUR = [
        'transparent', 'currentcolor', 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'none',
    ];

    /**
     * The head of a body this long is where `<style>` and `<body>` are. A
     * stylesheet after the first 200 KB is a rarity, and scanning two megabytes
     * on every render is not.
     */
    private const int SCAN_BYTES = 200_000;

    public function of(?string $html): ?string
    {
        if (null === $html || '' === $html) {
            return null;
        }

        $html = substr($html, 0, self::SCAN_BYTES);
        $tag  = 1 === preg_match('/<body\b([^>]*)>/i', $html, $body) ? $body[1] : '';

        // In the order a browser lets them win: the element's own style, then
        // the stylesheet, then the presentational attribute.
        return self::fromDeclarations(self::attribute($tag, 'style') ?? '')
            ?? self::fromStyleSheets($html)
            ?? self::colour(self::attribute($tag, 'bgcolor') ?? '');
    }

    /**
     * The last `body` rule outside any at-rule wins, as it does in the cascade.
     * Rules inside `@media` are skipped on purpose: a mail's own dark-mode
     * colours live there, and the reading sheet is light.
     */
    private static function fromStyleSheets(string $html): ?string
    {
        if (0 === preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $html, $sheets)) {
            return null;
        }

        $found = null;

        foreach ($sheets[1] as $css) {
            foreach (self::topLevelRules($css) as [$selectors, $declarations]) {
                $names = array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $selectors));

                if (false === in_array('body', $names, true)) {
                    continue;
                }

                $found = self::fromDeclarations($declarations) ?? $found;
            }
        }

        return $found;
    }

    /**
     * Rules at the top level of a stylesheet, as [selectors, declarations].
     *
     * An at-rule is skipped whole, nested braces and all; a regex cannot tell a
     * rule inside `@media { … }` from one outside it, and that is exactly the
     * distinction that matters here.
     *
     * @return list<array{string, string}>
     */
    private static function topLevelRules(string $css): array
    {
        $css    = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        $rules  = [];
        $length = strlen($css);
        $start  = 0;

        for ($position = 0; $position < $length; $position++) {
            if ('{' !== $css[$position]) {
                continue;
            }

            $selectors = trim(substr($css, $start, $position - $start));
            $depth     = 1;
            $open      = $position;

            while ($depth > 0 && ++$position < $length) {
                $depth += match ($css[$position]) {
                    '{'     => 1,
                    '}'     => -1,
                    default => 0,
                };
            }

            if (false === str_starts_with($selectors, '@')) {
                $rules[] = [$selectors, substr($css, $open + 1, $position - $open - 1)];
            }

            $start = $position + 1;
        }

        return $rules;
    }

    /** The colour a declaration list sets as background; the last one wins. */
    private static function fromDeclarations(string $declarations): ?string
    {
        $found = null;

        foreach (explode(';', $declarations) as $declaration) {
            $parts = explode(':', $declaration, 2);

            if (2 !== count($parts)) {
                continue;
            }

            $property = strtolower(trim($parts[0]));
            $value    = trim((string) preg_replace('/!\s*important\s*$/i', '', $parts[1]));

            $colour = match ($property) {
                'background-color' => self::colour($value),
                'background'       => self::colourInShorthand($value),
                default            => null,
            };

            $found = $colour ?? $found;
        }

        return $found;
    }

    /**
     * The colour in a `background` shorthand. Only a hex or a colour function
     * there, or a value that is one keyword and nothing else: in the shorthand
     * `center` and `no-repeat` are words too, and guessing which word is the
     * colour is how a page turns `repeat`.
     */
    private static function colourInShorthand(string $value): ?string
    {
        if (null !== $colour = self::colour($value)) {
            return $colour;
        }

        if (1 === preg_match('/(#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?)\([^()]*\))/i', $value, $match)) {
            return self::colour($match[1]);
        }

        return null;
    }

    /**
     * The value when it is a colour and nothing else, lowercased; null for
     * anything that is not, so nothing but a colour leaves this class.
     */
    private static function colour(string $value): ?string
    {
        $value = strtolower(trim($value));

        if (1 === preg_match('/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value)) {
            return $value;
        }

        if (1 === preg_match('/^(?:rgba?|hsla?)\(\s*[0-9.%,\s\/deg-]+\)$/', $value)) {
            return $value;
        }

        if (1 === preg_match('/^[a-z]{3,20}$/', $value) && false === in_array($value, self::NOT_A_COLOUR, true)) {
            return $value;
        }

        return null;
    }

    /**
     * One attribute of the body tag, read attribute by attribute.
     *
     * Walked in order, each value consumed whole, rather than searched for
     * `style=`: a search also found `data-style="…"`, and `style=` written
     * inside another attribute's quoted value, and took either for the body's
     * own. As in a browser, the first of two same-named attributes wins.
     */
    private static function attribute(string $tag, string $name): ?string
    {
        preg_match_all(
            '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/',
            $tag,
            $attributes,
            PREG_SET_ORDER,
        );

        foreach ($attributes as $attribute) {
            if (0 !== strcasecmp($attribute[1], $name)) {
                continue;
            }

            $value = ($attribute[2] ?? '') . ($attribute[3] ?? '') . ($attribute[4] ?? '');

            return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return null;
    }
}
