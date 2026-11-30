<?php

declare(strict_types=1);

namespace App\Tests\Service\Appearance;

use App\Domain\Theme\VsCodeTheme;
use App\Tests\Domain\Theme\VsCodeThemeTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Accent text reads on an imported palette, whatever accent the user picks.
 *
 * The colour arithmetic is written out here for the same reason it is in
 * AccentTextContrastTest. This checks what the CSS paints independently of
 * the arithmetic that chose the bound, at a finer spacing than the search.
 */
final class ImportedAccentTextContrastTest extends TestCase
{
    private const float AA_BODY_TEXT = 4.5;
    private const float HEAVIEST_WASH = 0.15;

    /** @return iterable<string, array{string}> */
    public static function themes(): iterable
    {
        yield from VsCodeThemeTest::themes();
        yield 'mid-grey dark' => ['{"type":"dark","colors":{"editor.background":"#363636","editorWidget.background":"#626262","list.inactiveSelectionBackground":"#575757"}}'];
        // A dark green at the ceiling, #0c4806, sits right on its own wash of
        // the cyan selection, and the coarse cube missed every accent near it.
        yield 'cyan selection light' => ['{"type":"light","colors":{"editor.background":"#fcfcfc","sideBar.background":"#f5f5f5","editorWidget.background":"#f1f1f1","list.inactiveSelectionBackground":"#6ec7d5"}}'];
        yield 'one ground' => ['{"type":"dark","colors":{"editor.background":"#1e1e1e","sideBar.background":"#1e1e1e","editorWidget.background":"#1e1e1e","list.inactiveSelectionBackground":"#1e1e1e"}}'];
    }

    #[DataProvider('themes')]
    public function testEveryAccentInTheCubeReadsAsText(string $json): void
    {
        $theme = VsCodeTheme::fromJson($json);
        self::assertNotNull($theme);
        $palette = $theme->palette;
        $bound = (float) $palette->cssVariables()['--palette-accent-text-bound'];
        $grounds = [];

        foreach (['surface', 'page', 'raised', 'sunken'] as $key) {
            $grounds[$key] = self::channels($palette->colours[$key]);
        }

        $worst = [21.0, '', ''];
        for ($r = 0; $r <= 255; $r += 15) {
            for ($g = 0; $g <= 255; $g += 15) {
                for ($b = 0; $b <= 255; $b += 15) {
                    $accent = [$r, $g, $b];
                    $text = self::derive($accent, $palette->dark, $bound);

                    foreach ($grounds as $key => $ground) {
                        $wash = self::wash($accent, self::HEAVIEST_WASH, $ground, $text);

                        foreach ([$key => $ground, $key . ' wash' => $wash] as $where => $background) {
                            $ratio = self::ratio($text, $background);

                            if ($ratio < $worst[0]) {
                                $worst = [$ratio, vsprintf('#%02X%02X%02X', $accent), $where];
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(
            self::AA_BODY_TEXT,
            $worst[0],
            sprintf('The worst accent was %s at %.2f:1 on %s (bound %.4f)', $worst[1], $worst[0], $worst[2], $bound),
        );
    }

    /**
     * The stylesheet's derivation: the accent mixed toward black (light) or
     * white (dark) in oklab, just far enough to put its lightness past the
     * bound, then painted — clipped to sRGB and rounded to a whole step.
     *
     * @param array{0:int,1:int,2:int} $accent
     *
     * @return array{0:int,1:int,2:int}
     */
    private static function derive(array $accent, bool $dark, float $bound): array
    {
        [$l, $a, $b] = self::oklab($accent);

        if (true === $dark) {
            // Already past the bound, including white where 1 - l is zero.
            if ($l >= $bound) {
                return $accent;
            }

            $t = ($bound - $l) / (1 - $l);

            return self::paint($l + $t * (1 - $l), $a * (1 - $t), $b * (1 - $t));
        }

        if ($l <= $bound) {
            return $accent;
        }

        $k = $bound / $l;

        return self::paint($l * $k, $a * $k, $b * $k);
    }

    /**
     * $colour washed over $backdrop as a browser may paint it: eight-bit alpha,
     * and every channel rounded the way that brings it nearer $text — the
     * reason is in ThemeInkContrastTest::wash().
     *
     * @param array{0:int,1:int,2:int} $colour
     * @param array{0:int,1:int,2:int} $backdrop
     * @param array{0:int,1:int,2:int} $text
     *
     * @return array{0:int,1:int,2:int}
     */
    private static function wash(array $colour, float $alpha, array $backdrop, array $text): array
    {
        $alpha8  = (int) round($alpha * 255);
        $darker  = self::luminance($text) < self::luminance($backdrop);
        $channel = static function (int $over, int $under) use ($alpha8, $darker): int {
            $exact = ($over * $alpha8 + $under * (255 - $alpha8)) / 255;

            return (int) (true === $darker ? floor($exact) : ceil($exact));
        };

        return [
            $channel($colour[0], $backdrop[0]),
            $channel($colour[1], $backdrop[1]),
            $channel($colour[2], $backdrop[2]),
        ];
    }

    /* ── Colour ───────────────────────────────────────────────────────────── */

    /**
     * sRGB to oklab, Björn Ottosson's matrices.
     *
     * @param array{0:int,1:int,2:int} $rgb
     *
     * @return array{0:float,1:float,2:float}
     */
    private static function oklab(array $rgb): array
    {
        [$r, $g, $b] = array_map(self::linear(...), $rgb);

        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);

        return [
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
            0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
        ];
    }

    /**
     * oklab back to an sRGB colour as painted: out-of-gamut channels clipped,
     * each rounded to a whole step.
     *
     * @return array{0:int,1:int,2:int}
     */
    private static function paint(float $l, float $a, float $b): array
    {
        $lc = ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $mc = ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $sc = ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        $encode = static function (float $linear): int {
            $c = max(0.0, min(1.0, $linear));

            return (int) round(255 * ($c <= 0.0031308 ? 12.92 * $c : 1.055 * $c ** (1 / 2.4) - 0.055));
        };

        return [
            $encode(4.0767416621 * $lc - 3.3077115913 * $mc + 0.2309699292 * $sc),
            $encode(-1.2684380046 * $lc + 2.6097574011 * $mc - 0.3413193965 * $sc),
            $encode(-0.0041960863 * $lc - 0.7034186147 * $mc + 1.7076147010 * $sc),
        ];
    }

    private static function linear(int $channel): float
    {
        $c = $channel / 255;

        return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private static function luminance(array $rgb): float
    {
        return 0.2126 * self::linear($rgb[0]) + 0.7152 * self::linear($rgb[1]) + 0.0722 * self::linear($rgb[2]);
    }

    /**
     * @param array{0:int,1:int,2:int} $a
     * @param array{0:int,1:int,2:int} $b
     */
    private static function ratio(array $a, array $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** @return array{0:int,1:int,2:int} */
    private static function channels(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }
}
