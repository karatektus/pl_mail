<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Templating;

use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\UnifiedInboxIcon;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every icon plMail draws is a concept from assets/icons/catalogue.txt (#1344).
 *
 * The report: hovering a row in the list showed Archive, Delete, Delete forever,
 * Snooze, Mark read and Pin as thin outlines, and opening the message showed
 * the same six as solid glyphs, Delete forever as a flame where the row had a
 * crossed-out bin. Nothing had decided that. The row had been redrawn by hand,
 * the toolbar had not, and across the app Delete was a bin in one place and a
 * different bin in another, refreshing took three different arrows and loading
 * two spinners, because every template picked its own glyph by name.
 *
 * Markup now names a concept (`sym sym-archive`) and the catalogue alone says
 * which picture that is. These checks keep it so: no Font Awesome class comes
 * back, no `sym-` class is used that the catalogue does not declare (it would
 * draw nothing at all, silently), the generated stylesheet is the catalogue's,
 * and no template draws an icon of its own in inline SVG.
 */
final class IconsComeFromTheCatalogueTest extends TestCase
{
    /** Classes of the icon font itself rather than concepts. */
    private const array MODIFIERS = ['fill', 'spin'];

    /**
     * Inline SVG that is not an icon, and why. Everything else that wants a
     * picture uses the catalogue.
     */
    private const array SVG_ALLOWED = [
        'templates/branding/logo.svg.twig'         => 'the logo itself, served as a file',
        'templates/branding/icon.svg.twig'         => 'the app icon, served as a file',
        'templates/branding/custom-bleed.svg.twig' => 'an uploaded logo framed for the app icon, served as a file',
        'templates/_partials/_logo_mark.html.twig' => 'the pl mark, drawn in a colourway the theme picks',
        'templates/_partials/_toast.html.twig'     => 'the countdown ring around the toast icon, an animated progress shape',
        'templates/_partials/_topbar.html.twig'    => 'the workspace glow, a decorative trace animation',
    ];

    public function testNoFontAwesomeClassIsLeft(): void
    {
        $offences = $this->scan('/(?<![\w-])fa-[a-z][a-z0-9-]*/');

        self::assertSame([], $offences, "Font Awesome is gone. Name a concept instead: `sym sym-<concept>`, from assets/icons/catalogue.txt.\n");
    }

    public function testEveryIconClassIsInTheCatalogue(): void
    {
        $concepts = $this->catalogue();
        $offences = [];

        foreach ($this->scan('/(?<![\w-])sym-([a-z0-9-]+)/') as $offence) {
            [$where, $class] = explode('  ', $offence, 2);
            $concept         = substr($class, 4);

            if (in_array($concept, self::MODIFIERS, true) || array_key_exists($concept, $concepts)) {
                continue;
            }

            // `sym-chevron-{{ direction }}`: a prefix completed at runtime is
            // fine as long as the catalogue has concepts that start with it.
            if (str_ends_with($concept, '-') && [] !== array_filter(array_keys($concepts), static fn (string $c): bool => str_starts_with($c, $concept))) {
                continue;
            }

            $offences[] = $offence;
        }

        self::assertSame([], $offences, "These icon classes are not in assets/icons/catalogue.txt, so they draw nothing. Add the concept and run bin/build-icons.\n");
    }

    public function testEveryInboxIconAndCategoryHasItsConcept(): void
    {
        $concepts = $this->catalogue();

        foreach (UnifiedInboxIcon::cases() as $icon) {
            self::assertArrayHasKey(substr($icon->cssClass(), 4), $concepts, sprintf('unified inbox icon "%s"', $icon->value));
        }

        foreach (MessageCategory::cases() as $category) {
            self::assertArrayHasKey('category-' . $category->value, $concepts, sprintf('the %s tab', $category->value));
        }

        self::assertArrayHasKey('category-custom', $concepts, 'a tab somebody made');
    }

    public function testTheStylesheetIsTheCatalogues(): void
    {
        $css = (string) file_get_contents(self::projectDir() . '/assets/styles/symbols.css');
        preg_match_all('/^\.sym-([a-z0-9-]+) \{/m', $css, $matches);
        $drawn = array_values(array_diff($matches[1], self::MODIFIERS));

        $declared = array_keys($this->catalogue());
        sort($declared);
        sort($drawn);

        self::assertSame($declared, $drawn, 'assets/styles/symbols.css is out of step with the catalogue: run bin/build-icons');
        self::assertFileExists(self::projectDir() . '/assets/icons/symbols.woff2');

        foreach ($this->catalogue() as $concept => $glyph) {
            if ('brand' === $glyph) {
                self::assertFileExists(self::projectDir() . '/assets/icons/brands/' . $concept . '.svg');
            }
        }
    }

    public function testNoTemplateDrawsAnIconInInlineSvg(): void
    {
        $offences = [];

        foreach ($this->files(['templates']) as $file) {
            $path = $this->relative($file);

            if (array_key_exists($path, self::SVG_ALLOWED)) {
                continue;
            }

            foreach (explode("\n", (string) file_get_contents($file->getPathname())) as $number => $line) {
                if (str_contains($line, '<svg')) {
                    $offences[] = sprintf('%s:%d', $path, $number + 1);
                }
            }
        }

        self::assertSame([], $offences, "Icons come from the catalogue, not from inline SVG. A logo goes in assets/icons/brands/.\n");
    }

    /** @return array<string, string> concept => glyph */
    private function catalogue(): array
    {
        $concepts = [];

        foreach (file(self::projectDir() . '/assets/icons/catalogue.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ('' === trim($line) || str_starts_with(ltrim($line), '#')) {
                continue;
            }

            $fields                = preg_split('/\s+/', trim($line)) ?: [];
            $concepts[$fields[0]]  = $fields[1] ?? '';
        }

        return $concepts;
    }

    /** @return list<string> "path:line  match", one per match */
    private function scan(string $pattern): array
    {
        $found = [];

        foreach ($this->files(['templates', 'assets', 'src']) as $file) {
            foreach (explode("\n", (string) file_get_contents($file->getPathname())) as $number => $line) {
                if (preg_match_all($pattern, $line, $matches) > 0) {
                    foreach ($matches[0] as $match) {
                        $found[] = sprintf('%s:%d  %s', $this->relative($file), $number + 1, $match);
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @param list<string> $roots
     *
     * @return iterable<SplFileInfo>
     */
    private function files(array $roots): iterable
    {
        foreach ($roots as $root) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::projectDir() . '/' . $root, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['twig', 'js', 'php', 'css'], true)) {
                    continue;
                }

                $path = $this->relative($file);

                // Third-party code, and the stylesheet that defines the classes.
                if (str_starts_with($path, 'assets/vendor/') || 'assets/styles/symbols.css' === $path) {
                    continue;
                }

                yield $file;
            }
        }
    }

    private function relative(SplFileInfo $file): string
    {
        return str_replace(self::projectDir() . '/', '', $file->getPathname());
    }

    private static function projectDir(): string
    {
        return dirname(__DIR__, 3);
    }
}
