<?php

declare(strict_types=1);

namespace App\Domain\Theme;

use App\Domain\Helper\ColourHelper;
use Closure;

/**
 * A VS Code colour theme read as a plMail palette.
 *
 * A VS Code theme names some hundreds of editor parts, and themes fill in
 * different subsets of them, so each plMail colour is read from a short chain
 * of keys that mean the same thing, the first one present winning:
 *
 *  - surface      editor.background, else VS Code's own for the theme's type
 *  - page         sideBar.background, then activityBar.background
 *  - sunken       editorWidget.background, then sideBar.background
 *  - line         editorGroup.border, panel.border, sideBar.border
 *  - raised       list.inactiveSelectionBackground, list.hoverBackground
 *  - ink          editor.foreground
 *  - muted, faint foreground, then descriptionForeground
 *  - accent       the first of focusBorder, button.background, the badge, the
 *                 progress bar, textLink.foreground, terminal blue that has a
 *                 colour at all
 *  - status       the editor's error, warning and info colours, then the
 *                 terminal's red, yellow, green and blue
 *
 * An editor is read in a monospace face at arm's length and a mailbox is read
 * in a small proportional one, so the colours are then held to a contrast:
 * body text at 10:1 on the page and surface, every ink and status colour at
 * 4.5:1 on its grounds, field outlines and focus at 3:1. DESIGN.md asks 4.5:1 of
 * text; body text is held higher because the built-in themes all keep theirs
 * at 10.8:1 or more, and because four ordered ink steps, each at 4.5:1, need
 * that room above the surface. A colour that falls short is moved toward the
 * ink (or, for a status colour, only in lightness) until it does not, so it
 * stays recognisably the theme's.
 *
 * Translucent colours are laid over the surface they would sit on, and the
 * editor background over the black or white of the theme's type. The file
 * may be JSONC, as VS Code writes them: comments and trailing commas allowed.
 */
final readonly class VsCodeTheme
{
    private const float FIELD_BORDER_CONTRAST = 3.15;

    // The status wash is 12% in CSS. One percentage point covers the
    // channel rounding the browser does when it paints the two layers.
    private const float ROUNDED_STATUS_WASH = Palette::STATUS_WASH + 0.01;
    private const float ACCENT_WASH = 0.16;

    /** What VS Code paints behind the editor of each type when a theme leaves it out. */
    private const array EDITOR_BACKGROUNDS = [
        'dark'     => '#1e1e1e',
        'hc-black' => '#000000',
        'hcDark'   => '#000000',
        'light'    => '#ffffff',
        'hc-light' => '#ffffff',
        'hcLight'  => '#ffffff',
    ];

    private function __construct(
        public Palette $palette,
        public string  $accent,
    ) {}

    /**
     * The theme in $json, or null if it is not a VS Code colour theme.
     * $fallbackName names one whose file does not, as many don't.
     */
    public static function fromJson(string $json, string $fallbackName = ''): ?self
    {
        $source = self::stripJsonc($json);
        $theme  = null === $source ? null : json_decode($source, true);

        if (false === is_array($theme) || false === is_array($theme['colors'] ?? null) || true === isset($theme['version'])) {
            return null;
        }

        $colours    = array_filter(
            $theme['colors'],
            static fn (mixed $colour, int|string $key): bool => is_string($key) && Oklab::isColour($colour),
            ARRAY_FILTER_USE_BOTH,
        );
        $type       = is_string($theme['type'] ?? null) ? $theme['type'] : null;
        $background = $colours['editor.background'] ?? self::EDITOR_BACKGROUNDS[$type ?? ''] ?? null;

        if ([] === $colours || null === $background) {
            return null;
        }

        $colours['editor.background'] = $background;
        $name = is_string($theme['name'] ?? null) ? trim($theme['name']) : '';

        return self::convert($colours, mb_substr('' === $name ? trim($fallbackName) : $name, 0, 80), $type);
    }

    /** @param array<string, string> $colours */
    private static function convert(array $colours, string $name, ?string $type): self
    {
        $pick = static function (string ...$keys) use ($colours): ?string {
            foreach ($keys as $key) {
                if (true === isset($colours[$key])) {
                    return $colours[$key];
                }
            }

            return null;
        };

        $scheme = match ($type) {
            'dark', 'hc-black', 'hcDark' => true,
            'light', 'hc-light', 'hcLight' => false,
            default => null,
        };
        $surface = Oklab::flatten($colours['editor.background'], false === $scheme ? '#ffffff' : '#000000');
        $dark    = $scheme ?? Palette::isDarkGround($surface);
        $pole    = true === $dark ? '#ffffff' : '#000000';
        $surface = self::readableGround($surface, true === $dark ? '#000000' : '#ffffff', $pole, Palette::INK_CONTRAST);
        $flat    = static fn (?string $colour, ?string $ground = null): ?string => null === $colour
            ? null
            : Oklab::flatten($colour, $ground ?? $surface);

        $page = $flat($pick('sideBar.background', 'activityBar.background'))
            ?? Oklab::mix($surface, true === $dark ? '#000000' : '#ffffff', 0.25);

        if ($page === $surface) {
            $page = Oklab::mix($surface, true === $dark ? '#000000' : '#808080', 0.12);
        }

        $page = self::readableGround($page, $surface, $pole, Palette::INK_CONTRAST);
        $ink = $flat($pick('editor.foreground', 'foreground')) ?? (true === $dark ? '#d4d4d4' : '#333333');
        $ink = Oklab::lift($ink, $pole, [$surface, $page], Palette::INK_CONTRAST);

        $sunken = $flat($pick('editorWidget.background', 'sideBar.background')) ?? $surface;

        if ($sunken === $surface) {
            $sunken = Oklab::mix($surface, $ink, 0.05);
        }

        $raised = $flat($pick('list.inactiveSelectionBackground', 'list.hoverBackground', 'editor.lineHighlightBackground'));

        if (null === $raised || Oklab::contrast($raised, $surface) < 1.05) {
            $raised = Oklab::mix($surface, $ink, 0.08);
        }

        $sunken  = self::readableGround($sunken, $surface, $pole);
        $raised  = self::readableGround($raised, $surface, $pole, quietButton: true);
        $grounds = [$surface, $page, $sunken, $raised];

        // A brighter ink also brightens the hover in a dark theme. Check
        // each candidate against the very hover it would paint.
        for ($step = 0; $step <= 100; ++$step) {
            $candidate = Oklab::mix($ink, $pole, $step / 100);
            $textGrounds = [...$grounds, Palette::quietHover($raised, $candidate)];

            if (true === Oklab::clears($candidate, [$surface, $page], Palette::INK_CONTRAST)
                && true === Oklab::clears($candidate, $textGrounds, Palette::TEXT_CONTRAST)) {
                $ink = $candidate;

                break;
            }
        }

        $muted = Oklab::lift($flat($pick('foreground', 'sideBar.foreground', 'descriptionForeground')) ?? Oklab::mix($ink, $surface, 0.3), $ink, $textGrounds, Palette::TEXT_CONTRAST);
        $faint = Oklab::lift($flat($pick('descriptionForeground', 'editorLineNumber.foreground')) ?? Oklab::mix($ink, $surface, 0.45), $ink, $textGrounds, Palette::TEXT_CONTRAST);

        if (Oklab::contrast($faint, $surface) > Oklab::contrast($muted, $surface)) {
            [$muted, $faint] = [$faint, $muted];
        }

        // Start muted and faint a step apart even when the theme's greys
        // are all bright. A harder ground may then pull them back together.
        $top = Oklab::contrast($ink, $surface);
        $tier = static function (string $colour, float $share) use ($surface, $ink, $textGrounds, $top): string {
            $ceiling = max(Palette::TEXT_CONTRAST, $top * $share);

            for ($step = 0; $step <= 100; ++$step) {
                $candidate = Oklab::mix($colour, $surface, $step / 100);
                $next = Oklab::mix($colour, $surface, ($step + 1) / 100);

                if (Oklab::contrast($candidate, $surface) <= $ceiling || Oklab::contrast($next, $surface) < Palette::TEXT_CONTRAST) {
                    return Oklab::lift($candidate, $ink, $textGrounds, Palette::TEXT_CONTRAST);
                }
            }

            return $colour;
        };

        $muted = $tier($muted, 0.66);
        $faint = $tier($faint, 0.5);

        for ($guard = 0; $guard < 20 && Oklab::contrast($muted, $surface) - Oklab::contrast($faint, $surface) < 1.0; ++$guard) {
            $muted = Oklab::mix($muted, $ink, 0.08);
        }

        // A lighter widget can push muted above the usual soft tier.
        // Mix between the actual inks and let adjacent tiers coincide
        // when rounding to hex would reverse them.
        $quieter = static fn (string $a, string $b): string => Oklab::contrast($a, $surface) <= Oklab::contrast($b, $surface) ? $a : $b;
        $muted   = $quieter(Oklab::lift($muted, $ink, $textGrounds, Palette::TEXT_CONTRAST), $ink);
        $faint   = $quieter($faint, $muted);
        $soft    = $quieter(Oklab::lift(Oklab::mix($ink, $muted, 0.45), $ink, $textGrounds, Palette::TEXT_CONTRAST), $ink);

        if (Oklab::contrast($soft, $surface) < Oklab::contrast($muted, $surface)) {
            $soft = $muted;
        }

        $line = $flat($pick('editorGroup.border', 'panel.border', 'sideBar.border', 'editorWidget.border'));

        if (null === $line || Oklab::contrast($line, $surface) < 1.15) {
            $line = Oklab::mix($surface, $ink, 0.14);
        }

        $field = self::readableGround($flat($pick('input.background')) ?? $sunken, $sunken, $pole);

        foreach ([$ink, $soft, $muted, $faint] as $text) {
            if (Oklab::contrast($text, $field) < Palette::TEXT_CONTRAST) {
                $field = $sunken;

                break;
            }
        }
        $grounds[] = $field;

        $fieldBorder = $flat($pick('input.border', 'dropdown.border'), $field) ?? $line;
        $fieldBorder = Oklab::lift($fieldBorder, $pole, $grounds, self::FIELD_BORDER_CONTRAST);

        $terminal = [];

        foreach (Palette::TERMINAL as $hue) {
            $key = ucfirst($hue);
            $terminal[$hue] = $flat($pick('terminal.ansi' . $key, 'terminal.ansiBright' . $key));
        }

        $accent = Oklab::lift(self::accent($colours, $terminal, $flat), $pole, $grounds, Palette::UI_CONTRAST);
        $link   = $flat($pick('textLink.foreground')) ?? $accent;
        $washes = array_map(static fn (string $ground): string => ColourHelper::mix($ground, $accent, self::ACCENT_WASH), $grounds);

        $status = [
            'danger'  => $flat($pick('editorError.foreground', 'errorForeground')) ?? $terminal['red'] ?? '#e5484d',
            'warning' => $flat($pick('editorWarning.foreground')) ?? $terminal['yellow'] ?? '#d9a400',
            'success' => $terminal['green'] ?? $flat($pick('gitDecoration.addedResourceForeground')) ?? '#30a46c',
            'info'    => $flat($pick('editorInfo.foreground')) ?? $terminal['blue'] ?? $accent,
        ];

        foreach ($status as $key => $colour) {
            $status[$key] = Oklab::liftLightness($colour, $dark, $grounds, Palette::TEXT_CONTRAST, Palette::STATUS_WASH, self::ROUNDED_STATUS_WASH);
        }

        // A theme that leaves a terminal colour out gets the status colour of
        // the same meaning, then a neighbour, so Tailwind's families still
        // have a hue to take.
        $terminal['red'] ??= $status['danger'];
        $terminal['yellow'] ??= $status['warning'];
        $terminal['green'] ??= $status['success'];
        $terminal['blue'] ??= $status['info'];
        $terminal['cyan'] ??= Oklab::mix($terminal['green'], $terminal['blue'], 0.5);
        $terminal['magenta'] ??= Oklab::mix($terminal['red'], $terminal['blue'], 0.5);

        $palette = new Palette(
            $name,
            $dark,
            [
                'page'         => $page,
                'surface'      => $surface,
                'line'         => $line,
                'raised'       => $raised,
                'sunken'       => $sunken,
                'field'        => $field,
                'field-border' => $fieldBorder,
                'ink'          => $ink,
                'ink-soft'     => $soft,
                'ink-muted'    => $muted,
                'ink-faint'    => $faint,
                'link'         => Oklab::liftLightness($link, $dark, [...$textGrounds, $field, ...$washes], Palette::TEXT_CONTRAST),
                ...$status,
                ...$terminal,
            ],
        );

        return new self($palette, $accent);
    }

    /**
     * The theme's own accent: the first colour among the keys VS Code paints
     * focus and buttons with that is a colour rather than a grey. A
     * translucent one (a focus ring at 60%, say) becomes the terminal colour
     * of the same hue, which is the theme's opaque version of it.
     *
     * @param array<string, string>      $colours
     * @param array<string, string|null> $terminal
     */
    private static function accent(array $colours, array $terminal, Closure $flat): string
    {
        foreach (['focusBorder', 'button.background', 'activityBarBadge.background', 'progressBar.background', 'textLink.foreground', 'terminal.ansiBlue'] as $key) {
            $raw = $colours[$key] ?? null;

            if (null === $raw || Oklab::lch(Oklab::flatten($raw, '#000000'))[1] <= 0.06) {
                continue;
            }

            if (Oklab::alpha($raw) >= 1.0) {
                return $flat($raw);
            }

            $opaque = Oklab::flatten($raw, '#000000');
            $nearest = null;

            foreach (array_filter($terminal) as $candidate) {
                if (null === $nearest || Oklab::hueGap($candidate, $opaque) < Oklab::hueGap($nearest, $opaque)) {
                    $nearest = $candidate;
                }
            }

            return null !== $nearest && Oklab::hueGap($nearest, $opaque) < 30 ? $nearest : $flat($raw);
        }

        return $terminal['blue'] ?? '#3b82f6';
    }

    /**
     * A bright panel in a dark file can leave no common ink for the app's
     * surfaces. Keep it as close to the original as possible while reserving
     * enough contrast for body text where it is read, and for the washes
     * and hover that move a ground towards the text.
     */
    private static function readableGround(string $ground, string $toward, string $pole, float $floor = Palette::TEXT_CONTRAST, bool $quietButton = false): string
    {
        for ($step = 0; $step < 100; ++$step) {
            $candidate = Oklab::mix($ground, $toward, $step / 100);

            if (Oklab::contrast($pole, $candidate) < $floor
                || Oklab::contrast($pole, ColourHelper::mix($candidate, $pole, self::ACCENT_WASH)) < Palette::TEXT_CONTRAST) {
                continue;
            }

            if (false === $quietButton || Oklab::contrast($pole, Palette::quietHover($candidate, $pole)) >= Palette::TEXT_CONTRAST) {
                return $candidate;
            }
        }

        return $toward;
    }

    /**
     * JSONC to JSON: `//` and block comments and trailing commas removed,
     * leaving anything inside a string alone, since a URL in a theme's
     * metadata has `//` in it too.
     */
    private static function stripJsonc(string $text): ?string
    {
        if (true === str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        // Skip quoted strings in both passes. Replacing a comment with a
        // space keeps malformed tokens on either side from joining up.
        $quoted = <<<'REGEX'
            "(?:[^"\\]++|\\.)*"(*SKIP)(*F)
            REGEX;
        $json = preg_replace('~' . $quoted . '|//[^\r\n]*|/\*.*?\*/~s', ' ', $text);

        return null === $json ? null : preg_replace('~' . $quoted . '|,(?=\s*[}\]])~s', '', $json);
    }
}
