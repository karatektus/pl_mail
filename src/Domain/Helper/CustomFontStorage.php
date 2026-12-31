<?php

declare(strict_types=1);

namespace App\Domain\Helper;

/**
 * A user's own interface font, as the file they uploaded (#1378).
 *
 * One font per user, named by a hash of its contents and its format
 * (`<hash>.<ext>`), which is the whole of Appearance::$fontCustom. The name is
 * in the URL the font is served under, so that URL can be cached for a year:
 * a new upload is a new name. The previous file goes when a new one arrives,
 * because only the current one is ever linked.
 *
 * Under uploads/ for the reason CustomLogoStorage gives: that is the tree
 * every install keeps across an upgrade. Keyed by the user's id and not by
 * AppIconStorage's key, because a font is only ever fetched by a signed-in
 * page and its route checks whose it is; a logo has to be found by a manifest
 * fetched without credentials, and a font never is.
 */
readonly class CustomFontStorage
{
    /**
     * The biggest file taken. A Latin font is well under 1 MB; this leaves
     * room for one that also covers Chinese, Japanese or Korean, which runs to
     * several, without letting the directory become somewhere to keep files.
     */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /** A stored font's name as the URL spells it; the route's requirement. */
    public const string FILE_PATTERN = '[0-9a-f]{16}\.(?:woff2|woff|ttf|otf)';

    public function __construct(
        private string $projectDir,
        private string $storageDir,
    ) {}

    /**
     * Keep $bytes, already inspected as $font, as the user's font, replacing
     * any other.
     *
     * @return string its stored name, for Appearance::$fontCustom
     */
    public function store(string $userId, string $bytes, FontFile $font): string
    {
        $name      = sprintf('%s.%s', substr(hash('sha256', $bytes), 0, 16), $font->format);
        $directory = $this->directory($userId);

        if (false === is_dir($directory) && false === mkdir($directory, 0755, true) && false === is_dir($directory)) {
            throw new \RuntimeException(sprintf('Could not create %s.', $directory));
        }

        // Written beside and renamed, so a request never reads half a file.
        $staging = $directory . '/.incoming-' . bin2hex(random_bytes(6));
        file_put_contents($staging, $bytes);
        rename($staging, $directory . '/' . $name);

        foreach (glob($directory . '/*.*') ?: [] as $other) {
            if ($other !== $directory . '/' . $name) {
                @unlink($other);
            }
        }

        return $name;
    }

    /**
     * The stored file of this name for this user, or null. The name comes
     * from a URL, so it is checked here too and not only by the route.
     */
    public function pathFor(string $userId, string $name): ?string
    {
        if (1 !== preg_match('/^' . self::FILE_PATTERN . '$/', $name)) {
            return null;
        }

        $path = $this->directory($userId) . '/' . $name;

        return true === is_file($path) ? $path : null;
    }

    public function deleteAllFor(string $userId): void
    {
        $directory = $this->directory($userId);

        foreach (glob($directory . '/*.*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($directory);
    }

    private function directory(string $userId): string
    {
        return sprintf('%s/%s/uploads/custom-fonts/%d', $this->projectDir, $this->storageDir, (int) $userId);
    }
}
