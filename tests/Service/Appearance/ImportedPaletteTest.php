<?php

declare(strict_types=1);

namespace App\Tests\Service\Appearance;

use App\Domain\Enum\Theme\BackgroundKind;
use App\Domain\Enum\Theme\BackgroundPreset;
use App\Domain\Theme\Palette;
use App\Domain\Theme\VsCodeTheme;
use App\Entity\Embeddable\Appearance;
use App\Service\Appearance\AppearanceRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An imported palette stays through every other change, goes when another
 * theme is picked, and colours the interface. The sheet is left to app.css:
 * the base theme's light one, or under the dark reading pane a dark
 * palette's own surface.
 */
final class ImportedPaletteTest extends KernelTestCase
{
    public function testImportClearsPaletteBoundColourOverrides(): void
    {
        $theme = VsCodeTheme::fromJson('{"colors":{"editor.background":"#1a1b26"}}');
        self::assertNotNull($theme);

        $appearance = new Appearance()->applyArray([
            'inkColor'        => '#d1e2f3',
            'inkMuted'        => '#8192a3',
            'inkFaint'        => '#415263',
            'mainTint'        => '#123456',
            'backgroundKind'  => 'solid',
            'backgroundSolid' => '#765432',
        ]);
        $appearance->importTheme($theme);

        self::assertNull($appearance->inkColor);
        self::assertNull($appearance->inkMuted);
        self::assertNull($appearance->inkFaint);
        self::assertNull($appearance->mainTint);
        self::assertSame(BackgroundKind::Theme, $appearance->backgroundKind);
        self::assertNull($appearance->backgroundSolid);
        self::assertSame($theme->palette->toArray(), $appearance->importedPalette?->toArray());
    }

    /** @return iterable<string, array{BackgroundKind}> */
    public static function pictures(): iterable
    {
        yield 'preset background' => [BackgroundKind::Preset];
        yield 'uploaded background' => [BackgroundKind::Custom];
    }

    #[DataProvider('pictures')]
    public function testImportKeepsTheChosenBackgroundPicture(BackgroundKind $kind): void
    {
        $theme = VsCodeTheme::fromJson('{"colors":{"editor.background":"#1a1b26"}}');
        self::assertNotNull($theme);

        $appearance = new Appearance();
        $appearance->backgroundKind   = $kind;
        $appearance->backgroundPreset = BackgroundPreset::Dunes;
        $appearance->backgroundFile   = 'background.png';
        $appearance->importTheme($theme);

        self::assertSame($kind, $appearance->backgroundKind);
        self::assertSame(BackgroundPreset::Dunes, $appearance->backgroundPreset);
        self::assertSame('background.png', $appearance->backgroundFile);
    }

    public function testItIsKeptWhenTheSettingsPaneSavesAnythingElse(): void
    {
        $appearance = self::imported();

        $appearance->applyArray(['theme' => 'dark', 'radius' => '0.5']);

        self::assertNotNull($appearance->importedPalette);
        self::assertSame(0.5, $appearance->radius);
    }

    public function testPickingTheSameThemeAgainDropsIt(): void
    {
        $appearance = self::imported();

        $appearance->applyArray(['theme' => 'dark', 'palette' => null]);

        self::assertNull($appearance->importedPalette);
    }

    public function testAnotherThemeDropsItWithoutBeingTold(): void
    {
        $appearance = self::imported();

        $appearance->applyArray(['theme' => 'nord']);

        self::assertNull($appearance->importedPalette);
    }

    public function testAnIncompletePaletteIsNotStored(): void
    {
        $appearance = new Appearance();
        $palette = self::palette();
        unset($palette['colours']['magenta']);

        $appearance->applyArray(['theme' => 'dark', 'palette' => $palette]);

        self::assertNull($appearance->importedPalette);
    }

    public function testAnAllWhiteLightPaletteIsRejected(): void
    {
        $palette = self::palette();
        $palette['dark'] = false;
        $palette['colours'] = array_fill_keys(Palette::keys(), '#ffffff');

        self::assertNull(Palette::fromImport($palette));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadableEdits(): iterable
    {
        yield 'body text below 10:1 on the page' => ['page', '#494949'];
        yield 'link only fails on hover' => ['raised', '#5c5c5c'];
        yield 'faint text on the widget' => ['ink-faint', '#aaaaaa'];
        yield 'link on the widget' => ['link', '#aaaaaa'];
        yield 'warning on its wash' => ['warning', '#dedede'];
        yield 'field outline on the widget' => ['field-border', '#999999'];
    }

    #[DataProvider('unreadableEdits')]
    public function testAnEditedExportCannotBypassContrastChecks(string $key, string $colour): void
    {
        $palette = self::palette();
        self::assertNotNull(Palette::fromImport($palette));
        $palette['colours'][$key] = $colour;

        self::assertNull(Palette::fromImport($palette));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function contradictedSchemes(): iterable
    {
        yield 'dark on a mid-grey surface' => [true, '#808080'];
        yield 'light on a near-black surface' => [false, '#1a1b26'];
    }

    /** The message frame measures the surface and would disagree with the flag. */
    #[DataProvider('contradictedSchemes')]
    public function testAPaletteWhoseSurfaceContradictsItsSchemeIsNotStored(bool $dark, string $surface): void
    {
        $palette = self::palette();
        $palette['dark'] = $dark;
        $palette['colours']['surface'] = $surface;

        $appearance = new Appearance()->applyArray(['theme' => $dark ? 'dark' : 'light', 'palette' => $palette]);

        self::assertNull($appearance->importedPalette);
    }

    /** @return iterable<string, array{string}> */
    public static function greyThemes(): iterable
    {
        yield 'dark' => ['dark'];
        yield 'light' => ['light'];
    }

    #[DataProvider('greyThemes')]
    public function testAPaletteImportedFromAGreyThemeStillTravelsInTheExport(string $type): void
    {
        $theme = VsCodeTheme::fromJson(sprintf('{"type":"%s","colors":{"editor.background":"#808080"}}', $type));
        self::assertNotNull($theme);

        $export = json_decode(json_encode(new Appearance()->importTheme($theme)->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $copy   = new Appearance()->applyArray($export);

        self::assertSame($theme->palette->colours, $copy->importedPalette?->colours);
    }

    public function testItTravelsInTheExportAndResetClearsIt(): void
    {
        $appearance = self::imported();

        $json = json_encode($appearance->toArray(), JSON_THROW_ON_ERROR);
        $copy = new Appearance()->applyArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(
            array_replace(self::palette(), ['accentTextBound' => 1.0]),
            $copy->importedPalette?->toArray(),
        );

        $copy->applyArray(new Appearance()->toArray());
        self::assertNull($copy->importedPalette);
    }

    /**
     * 0.8125 is inside the built-in floor, so only a search of the colours
     * shows it is too loose for them. An export is written outside plMail's
     * column, so its bound is not taken on trust.
     */
    public function testATooLooseBoundInAnImportedExportIsReplaced(): void
    {
        $export     = ['version' => 1, 'theme' => 'dark', 'palette' => self::palette()];
        $appearance = new Appearance()->applyArray($export);

        self::assertSame(1.0, $appearance->importedPalette?->accentTextBound);
    }

    public function testTheStoredAccentTextBoundIsUsed(): void
    {
        $css = $this->renderer()->cssVariables(self::imported());

        self::assertStringContainsString('--palette-accent-text-bound:0.8125', $css);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableBounds(): iterable
    {
        yield 'stored before the bound was' => [null];
        yield 'looser than the built-in floor' => [0.5];
        yield 'not a lightness' => [1.5];
        yield 'not a number' => ['0.8125'];
    }

    /** Only white reaches the accent text bound on the lighter widget. */
    #[DataProvider('unusableBounds')]
    public function testAnUnusableBoundIsSearchedForAgain(mixed $bound): void
    {
        $palette = self::palette();
        $palette['accentTextBound'] = $bound;

        self::assertSame(1.0, Palette::fromArray($palette)?->accentTextBound);
    }

    public function testItPaintsTheInterfaceAndLeavesTheSheetToTheTheme(): void
    {
        $appearance = self::imported();
        $renderer = $this->renderer();

        $classes = explode(' ', $renderer->htmlClass($appearance));
        self::assertContains('palette', $classes);
        self::assertContains('dark', $classes);
        self::assertContains('dark-reading', $classes);

        $css = $renderer->cssVariables($appearance);
        self::assertStringContainsString('--rgb-surface:26 27 38', $css);
        self::assertStringNotContainsString('--rgb-sheet', $css);
        self::assertStringContainsString('--rgb-link:196 220 255', $css);
        self::assertStringContainsString('--rgb-term-red:247 118 142', $css);
        self::assertStringContainsString('--app-bg:linear-gradient(#16161e, #16161e)', $css);
    }

    public function testImportKeepsTheDarkReadingPaneSwitch(): void
    {
        $theme = VsCodeTheme::fromJson('{"colors":{"editor.background":"#1a1b26"}}');
        self::assertNotNull($theme);

        $appearance = new Appearance()->applyArray(['darkReading' => '0']);
        $appearance->importTheme($theme);

        self::assertFalse($appearance->darkReading);
        self::assertNotContains('dark-reading', explode(' ', $this->renderer()->htmlClass($appearance)));
    }

    public function testALightPaletteIsNotDark(): void
    {
        $theme = VsCodeTheme::fromJson('{"type":"light","colors":{"editor.background":"#fcfcfc"}}');
        self::assertNotNull($theme);

        $classes = explode(' ', $this->renderer()->htmlClass(new Appearance()->importTheme($theme)));

        self::assertContains('palette', $classes);
        self::assertNotContains('dark', $classes);
    }

    public function testTheUsersOwnInkStillWins(): void
    {
        $appearance = self::imported();
        $appearance->inkColor = '#ffffff';

        $css = $this->renderer()->cssVariables($appearance);

        self::assertStringNotContainsString('--rgb-ink:243 244 255', $css);
        self::assertStringContainsString('--rgb-ink:255 255 255', $css);
    }

    public function testNothingChangesWithoutOne(): void
    {
        $appearance = new Appearance();
        $renderer = $this->renderer();

        self::assertNotContains('palette', explode(' ', $renderer->htmlClass($appearance)));
        self::assertStringNotContainsString('--rgb-surface', $renderer->cssVariables($appearance));
    }

    /** The palette as Doctrine hydrates it from the column, past every hook. */
    private static function imported(): Appearance
    {
        $appearance = new Appearance()->applyArray(['theme' => 'dark']);
        new ReflectionProperty(Appearance::class, 'palette')->setValue($appearance, self::palette());

        return $appearance;
    }

    /**
     * The bound is not what a search of these colours gives, so a palette
     * that keeps it shows it was carried rather than searched for again.
     *
     * @return array{name: string, dark: bool, colours: array<string, string>, accentTextBound: float}
     */
    private static function palette(): array
    {
        $colours = array_fill_keys(Palette::keys(), '#ffffff');

        return ['name' => 'Tokyo Night', 'dark' => true, 'colours' => [
            ...$colours,
            'page'    => '#16161e',
            'surface' => '#1a1b26',
            'sunken'  => '#5c5c5c',
            'raised'  => '#1c1d29',
            'field'   => '#14141b',
            'ink'     => '#f3f4ff',
            'link'    => '#c4dcff',
            'red'     => '#f7768e',
        ], 'accentTextBound' => 0.8125];
    }

    private function renderer(): AppearanceRenderer
    {
        return self::getContainer()->get(AppearanceRenderer::class);
    }
}
