<?php

declare(strict_types=1);

namespace App\Domain\Theme;

use App\Domain\Enum\Theme\Theme;
use App\Domain\Helper\ColourHelper;

/**
 * The interface colours from one imported theme.
 *
 * A built-in theme is a block in app.css. An imported one cannot be: it
 * arrives as a file and lives on the account, so it is stored as the colours
 * below and written onto <html> as the same variables a theme block declares.
 * Light or Dark underneath supplies the light reading sheet. A dark palette
 * reads on its own surface instead under the dark reading pane, because
 * app.css builds that sheet from these same variables.
 *
 * The terminal six are the theme's own hues. palette.css takes Tailwind's
 * named colours (the red of a delete button, the amber of a warning chip) from
 * them, and the calendar colour picker offers them as swatches.
 *
 * Stored as an allowlist of opaque hex colours so neither an import nor a
 * backup can put arbitrary CSS onto the page.
 */
final readonly class Palette
{
    public const array SURFACES = ['page', 'surface', 'line', 'raised', 'sunken', 'field', 'field-border'];
    public const array INKS = ['ink', 'ink-soft', 'ink-muted', 'ink-faint', 'link'];
    public const array STATUS = ['danger', 'warning', 'success', 'info'];
    public const array TERMINAL = ['red', 'yellow', 'green', 'cyan', 'blue', 'magenta'];

    // A converted theme and a palette read back from an export must clear
    // the same floors, measured on the hex colours that reach the page.
    public const float INK_CONTRAST = 10.0;
    public const float TEXT_CONTRAST = 4.5;
    public const float UI_CONTRAST = 3.0;
    public const float STATUS_WASH = 0.12;

    // The built-in limits in app.css are the starting point for every palette,
    // and the loosest a stored bound may be.
    private const float ACCENT_TEXT_FLOOR = 0.70;
    private const float ACCENT_TEXT_CEILING = 0.47;

    /** Extra contrast covers the gaps between sampled accents. */
    private const float ACCENT_TEXT_CONTRAST = 4.65;

    /** `bg-accent/15` as the browser keeps it, in 255ths. */
    private const int ACCENT_WASH = 38;

    public Theme $baseTheme;

    /**
     * The lightness accent text is held to: a ceiling on a light palette, a
     * floor on a dark one. Searching for it takes a moment, so it is found
     * when the palette is made and stored with it.
     */
    public float $accentTextBound;

    /** @param array<string, string> $colours every key in keys(), as `#rrggbb` */
    public function __construct(
        public string $name,
        public bool   $dark,
        public array  $colours,
        ?float        $accentTextBound = null,
    ) {
        $this->baseTheme       = true === $dark ? Theme::Dark : Theme::Light;
        $this->accentTextBound = self::allowedAccentTextBound($accentTextBound, $dark) ?? $this->searchAccentTextBound();
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return [...self::SURFACES, ...self::INKS, ...self::STATUS, ...self::TERMINAL];
    }

    /** Whether a ground is dark: the line a VS Code theme without a `type` is sorted by. */
    public static function isDarkGround(string $colour): bool
    {
        return ColourHelper::luminance($colour) < 0.179;
    }

    /**
     * A `palette` that came from outside, through an export, a backup or a
     * request, must be complete and agree with its declared light or dark
     * scheme. Reject edits that lose body contrast on the page or surface,
     * readable inks and links (including quiet button hover), status text
     * on its own wash or a visible field outline.
     *
     * The server starts a dark palette's reading sheet dark, and the message
     * frame measures the surface. A light surface marked dark would show mail
     * as sent with no way to switch.
     *
     * Its accent-text bound is searched for again rather than kept. A bound
     * inside the built-in limits can still be too loose for the colours
     * beside it, and only the column holds one that plMail searched for from
     * those same colours.
     */
    public static function fromImport(mixed $data): ?self
    {
        if (true === is_array($data)) {
            unset($data['accentTextBound']);
        }

        $palette = self::fromArray($data);

        if (null === $palette || $palette->dark !== self::isDarkGround($palette->colours['surface'])) {
            return null;
        }

        return true === $palette->meetsContrastFloors() ? $palette : null;
    }

    /** The hover in palette.css moves with the ink, even as the converter lifts it. */
    public static function quietHover(string $raised, string $ink): string
    {
        return Oklab::mix($raised, $ink, 0.10);
    }

    /** What was stored, if it is a whole palette; null otherwise. */
    public static function fromArray(mixed $data): ?self
    {
        if (false === is_array($data) || false === is_array($data['colours'] ?? null)) {
            return null;
        }

        $colours = [];

        foreach (self::keys() as $key) {
            $colour = $data['colours'][$key] ?? null;

            if (false === is_string($colour) || 1 !== preg_match('/\A#[0-9a-fA-F]{6}\z/', $colour)) {
                return null;
            }

            $colours[$key] = strtolower($colour);
        }

        $name = is_string($data['name'] ?? null) ? mb_substr(trim($data['name']), 0, 80) : '';

        // A palette stored before the bound was kept with it gets one now.
        // json_encode() writes a bound of 1.0 as 1.
        $bound = $data['accentTextBound'] ?? null;
        $bound = is_float($bound) || is_int($bound) ? (float) $bound : null;

        return new self($name, true === ($data['dark'] ?? false), $colours, $bound);
    }

    /** @return array{name: string, dark: bool, colours: array<string, string>, accentTextBound: float} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'dark' => $this->dark, 'colours' => $this->colours, 'accentTextBound' => $this->accentTextBound];
    }

    /**
     * The variables a theme block in app.css declares, from this palette.
     *
     * Every surface is opaque: an editor theme is a set of solid colours, and
     * the white-at-6% a built-in dark theme lays over its gradient would tint
     * them toward a colour the theme never had.
     *
     * @return array<string, string>
     */
    public function cssVariables(): array
    {
        $colours = $this->colours;
        $rgb     = static fn (string $key): string => Oklab::channels($colours[$key]);

        $variables = [
            '--rgb-surface'        => $rgb('surface'),
            '--rgb-border'         => $rgb('line'),
            '--rgb-line'           => $rgb('line'),
            '--rgb-raised'         => $rgb('raised'),
            '--rgb-sunken'         => $rgb('sunken'),
            '--rgb-ink'            => $rgb('ink'),
            '--rgb-ink-soft'       => $rgb('ink-soft'),
            '--rgb-ink-muted'      => $rgb('ink-muted'),
            '--rgb-ink-faint'      => $rgb('ink-faint'),
            '--rgb-field'          => $rgb('field'),
            '--rgb-field-border'   => $rgb('field-border'),
            '--rgb-inverse'        => $rgb('ink'),
            '--rgb-inverse-ink'    => $rgb('surface'),
            '--rgb-link'           => $rgb('link'),
            '--border-alpha'       => '1',
            '--line-alpha'         => '1',
            '--raised-alpha'       => '1',
            '--hover-alpha'        => '0.6',
            '--sunken-alpha'       => '1',
            '--field-alpha'        => '1',
            '--field-border-alpha' => '1',
            '--app-bg'             => sprintf('linear-gradient(%1$s, %1$s)', $colours['page']),
        ];

        $variables['--palette-accent-text-bound'] = sprintf('%.4F', $this->accentTextBound);

        foreach (self::STATUS as $status) {
            $variables['--rgb-' . $status] = $rgb($status);
        }

        foreach (self::TERMINAL as $hue) {
            $variables['--rgb-term-' . $hue] = $rgb($hue);
        }

        return $variables;
    }

    /** @return list<string> The theme's own hues, in calendar swatch order. */
    public function swatches(): array
    {
        return array_values(array_map(fn (string $hue): string => $this->colours[$hue], self::TERMINAL));
    }

    private function meetsContrastFloors(): bool
    {
        $c           = $this->colours;
        $body        = [$c['surface'], $c['page']];
        $panels      = [...$body, $c['sunken'], $c['raised']];
        $grounds     = [...$panels, $c['field']];
        $textGrounds = [...$grounds, self::quietHover($c['raised'], $c['ink'])];

        if (false === Oklab::clears($c['ink'], $body, self::INK_CONTRAST)
            || false === Oklab::clears($c['field-border'], $panels, self::UI_CONTRAST)) {
            return false;
        }

        foreach (self::INKS as $ink) {
            if (false === Oklab::clears($c[$ink], $textGrounds, self::TEXT_CONTRAST)) {
                return false;
            }
        }

        foreach (self::STATUS as $status) {
            if (false === Oklab::clears($c[$status], $grounds, self::TEXT_CONTRAST, self::STATUS_WASH)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A stored bound, if it is a lightness and no looser than the built-in
     * limits. White (dark) and black (light) are allowed: they are what the
     * search gives when no other text clears a ground.
     */
    private static function allowedAccentTextBound(?float $bound, bool $dark): ?float
    {
        if (null === $bound || $bound < 0.0 || $bound > 1.0) {
            return null;
        }

        return (true === $dark ? $bound >= self::ACCENT_TEXT_FLOOR : $bound <= self::ACCENT_TEXT_CEILING) ? $bound : null;
    }

    /**
     * The loosest floor (dark) or ceiling (light) at which accent text clears
     * the palette's grounds and its accent's wash on each of them. The wash
     * uses the picked accent, so the text and its background have to be
     * checked as a pair.
     *
     * The derivation moves every accent past the bound onto it, so the
     * accents sitting on the bound's lightness are the worst. A coarse walk
     * of the cube finds the first bound; then every hue and chroma at that
     * lightness is tried, again each time the bound moves.
     */
    private function searchAccentTextBound(): float
    {
        $dark    = $this->dark;
        $grounds = array_values(array_unique([
            $this->colours['surface'],
            $this->colours['page'],
            $this->colours['raised'],
            $this->colours['sunken'],
        ]));

        $bound = true === $dark ? self::ACCENT_TEXT_FLOOR : self::ACCENT_TEXT_CEILING;

        $channels = [0, 32, 64, 96, 128, 160, 192, 224, 255];
        $accents  = [];

        foreach ($channels as $red) {
            foreach ($channels as $green) {
                foreach ($channels as $blue) {
                    $accents[] = sprintf('#%02x%02x%02x', $red, $green, $blue);
                }
            }
        }

        for ($pass = 0; $pass < 8; ++$pass) {
            $previous = $bound;

            foreach ($accents as $accent) {
                $bound = self::tightenAccentTextBound($accent, $dark, $grounds, $bound);
            }

            if ($pass > 0 && $bound === $previous) {
                break;
            }

            $accents = self::accentsAtLightness($bound);
        }

        // Four places, rounded the safe way, is what the stylesheet is given.
        return true === $dark ? ceil($bound * 10000) / 10000 : floor($bound * 10000) / 10000;
    }

    /** @return list<string> every hue in 2° steps, at chromas out to the edge of sRGB */
    private static function accentsAtLightness(float $lightness): array
    {
        $accents = [];

        for ($hue = 0; $hue < 360; $hue += 2) {
            for ($chroma = 0.0; $chroma <= 0.37; $chroma += 0.02) {
                $accents[] = Oklab::fromLch($lightness, $chroma, $hue);
            }
        }

        return array_values(array_unique($accents));
    }

    /** @param list<string> $grounds */
    private static function tightenAccentTextBound(string $accent, bool $dark, array $grounds, float $loose): float
    {
        $luminances = [];

        foreach ($grounds as $ground) {
            $luminances[] = ColourHelper::luminance($ground);
            $luminances[] = ColourHelper::luminance(self::wash($accent, $ground, $dark));
        }

        $background = true === $dark ? max($luminances) : min($luminances);

        $ratio = static function (float $bound) use ($accent, $dark, $background): float {
            $text = ColourHelper::luminance(Oklab::accentText($accent, $dark, $bound));

            return true === $dark ? ($text + 0.05) / ($background + 0.05) : ($background + 0.05) / ($text + 0.05);
        };

        if ($ratio($loose) >= self::ACCENT_TEXT_CONTRAST) {
            return $loose;
        }

        $tight = true === $dark ? 1.0 : 0.0;

        for ($step = 0; $step < 12; ++$step) {
            $candidate = ($loose + $tight) / 2;

            if ($ratio($candidate) >= self::ACCENT_TEXT_CONTRAST) {
                $tight = $candidate;
            } else {
                $loose = $candidate;
            }
        }

        return $tight;
    }

    /**
     * The accent's wash over a ground as a browser may paint it: each channel
     * rounded toward the text, which is darker than the ground on a light
     * palette and lighter on a dark one.
     */
    private static function wash(string $accent, string $ground, bool $dark): string
    {
        $round = true === $dark ? ceil(...) : floor(...);

        return vsprintf('#%02x%02x%02x', array_map(
            static fn (int $over, int $under): int => (int) $round((($over * self::ACCENT_WASH) + ($under * (255 - self::ACCENT_WASH))) / 255),
            self::channels($accent),
            self::channels($ground),
        ));
    }

    /** @return list<int> */
    private static function channels(string $colour): array
    {
        return array_map(static fn (string $pair): int => (int) hexdec($pair), str_split(substr($colour, 1), 2));
    }
}
